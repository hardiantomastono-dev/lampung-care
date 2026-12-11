<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes command backfill H12-M17: php artisan ai:analisis-tertunda.
 *
 * Menganalisis semua laporan baru_masuk/diperiksa_ai TANPA
 * ai_analyzed_at, satu per satu. Laporan yang sudah dianalisis
 * atau sudah melewati tahap analisis dilewati.
 */
class AiAnalisisTertundaCommandTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    public function test_menganalisis_laporan_tertunda_dan_melewati_yang_lain(): void
    {
        $baru1 = $this->createReport(['status' => Report::STATUS_BARU]);
        $baru2 = $this->createReport(['status' => Report::STATUS_BARU]);
        $diperiksa = $this->createReport(['status' => Report::STATUS_AI]);

        // Sudah dianalisis sebelumnya → dilewati (ai_* tidak berubah).
        $sudah = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $sudah->tulisKolomInternal([
            'ai_category_id' => $this->category->id,
            'ai_urgency' => 'sedang',
            'ai_completeness' => ['lengkap' => true, 'items' => [], 'kurang' => []],
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now()->subDay(),
            'ai_recommendation' => 'Rekomendasi lama — jangan ditimpa.',
        ]);
        $analyzedAtLama = $sudah->fresh()->ai_analyzed_at;

        // Sudah diteruskan → dilewati.
        $teruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $exit = Artisan::call('ai:analisis-tertunda', ['--jeda' => 0]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('3 berhasil, 0 gagal', Artisan::output());

        foreach ([$baru1, $baru2, $diperiksa] as $report) {
            $segar = $report->fresh();
            $this->assertSame(Report::STATUS_ADMIN, $segar->status);
            $this->assertNotNull($segar->ai_analyzed_at);
            $this->assertSame('aturan', $segar->ai_mode);
        }

        $segarSudah = $sudah->fresh();
        $this->assertSame('Rekomendasi lama — jangan ditimpa.', $segarSudah->ai_recommendation);
        $this->assertEquals($analyzedAtLama, $segarSudah->ai_analyzed_at);

        $this->assertSame(Report::STATUS_TERUSKAN, $teruskan->fresh()->status);
        $this->assertNull($teruskan->fresh()->ai_analyzed_at);
    }

    public function test_tidak_ada_laporan_tertunda_keluar_sukses(): void
    {
        $exit = Artisan::call('ai:analisis-tertunda', ['--jeda' => 0]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Tidak ada laporan tertunda', Artisan::output());
    }

    public function test_opsi_limit_membatasi_jumlah(): void
    {
        $satu = $this->createReport(['status' => Report::STATUS_BARU]);
        $dua = $this->createReport(['status' => Report::STATUS_BARU]);

        $exit = Artisan::call('ai:analisis-tertunda', ['--limit' => 1, '--jeda' => 0]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1 berhasil, 0 gagal', Artisan::output());

        $this->assertSame(Report::STATUS_ADMIN, $satu->fresh()->status);
        $this->assertSame(Report::STATUS_BARU, $dua->fresh()->status);
    }
}
