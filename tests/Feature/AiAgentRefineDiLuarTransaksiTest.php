<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Services\AiAgent\AiAgentService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Regresi H12-C1 — panggilan HTTP Gemini (s.d. 8 detik) terjadi
 * DI DALAM DB::transaction sambil memegang kunci tulis SQLite.
 *
 * Tes ini mereproduksi kondisi PRODUKSI: DatabaseMigrations (tanpa
 * transaksi luar RefreshDatabase) + kunci Gemini terisi + HTTP
 * difake. Closure Http::fake menegaskan refine() berjalan dengan
 * transactionLevel() === 0 dan PDO tidak di dalam transaksi. Pada
 * kode lama (refine di dalam DB::transaction) levelnya 1 dan tes
 * ini GAGAL; sesudah perbaikan (hitung dulu, tulis belakangan)
 * levelnya 0 dan tes LOLOS.
 *
 * Satu metode tes saja — DatabaseMigrations tidak mengisolasi data
 * antar-tes (tidak ada rollback per tes seperti RefreshDatabase).
 */
class AiAgentRefineDiLuarTransaksiTest extends TestCase
{
    use DatabaseMigrations, MakesReports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();

        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
    }

    public function test_refine_gemini_berjalan_di_luar_transaksi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $levelSaatRefine = null;
        $pdoDalamTransaksiSaatRefine = null;

        Http::fake(function () use (&$levelSaatRefine, &$pdoDalamTransaksiSaatRefine) {
            // Dicatat DI DALAM pemanggilan HTTP Gemini — inilah
            // jendela yang dulu menahan kunci tulis sampai 8 detik.
            $levelSaatRefine = DB::transactionLevel();
            $pdoDalamTransaksiSaatRefine = DB::connection()->getPdo()->inTransaction();

            return Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode([
                        'category_slug' => 'kesehatan',
                        'urgency' => 'tinggi',
                        'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
                    ])]]]],
                ],
            ], 200);
        });

        $hasil = app(AiAgentService::class)->analyze($report);

        $this->assertTrue($hasil, 'Analisis seharusnya berhasil.');
        $this->assertSame(0, $levelSaatRefine, 'refine() Gemini TIDAK BOLEH berjalan di dalam transaksi DB.');
        $this->assertFalse($pdoDalamTransaksiSaatRefine, 'PDO TIDAK BOLEH di dalam transaksi saat refine() berjalan.');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertSame('gemini', $segar->ai_mode);
    }
}
