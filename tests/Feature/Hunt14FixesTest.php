<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes perbaikan temuan Hunt Putaran 14 (ZIP #70).
 *
 *  - H14-M1: optimistic concurrency analyze() tahan sedetik yang
 *    sama (penghitung versi ai_version).
 *  - H14-M3: app-key:rotate atomis menyeluruh (satu transaksi).
 *  - H14-r01: hasRealPhoto() memeriksa file benar-benar ada.
 *  - H14-r02: foto:bersihkan-yatim punya jeda tenggang 1 jam.
 *  - H14-r06: tiga command terjadwal (foto/db-checkpoint/ai-mingguan).
 *
 * H14-r05 (resetPassword: pencabutan sesi sesudah commit) TIDAK
 * punya tes baru di sini — perilakunya sudah dikunci tes yang ada
 * (SesiAdminTamuTerpisahTest: reset mencabut sesi admin milik warga
 * itu sendiri, dan TIDAK menghapus sesi admin lain / sesi tamu).
 * H14-r07 (bukti generik BEGIN IMMEDIATE per situs) ada di file
 * sendiri: Hunt14ImmediateTransactionTest.php (pola file-DB).
 * H14-r03 (residu reanalyze) hanya dokumentasi di komentar kode.
 * H14-r04 (model memori GD) hanya dokumentasi di PhotoStorage.
 */
class Hunt14FixesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function responsGeminiJson(array $isi, int $status = 200)
    {
        return Http::response([
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($isi)]]]],
            ],
        ], $status);
    }

    /** AiAgentService dengan GeminiClient pengganti (stub). */
    private function layananDenganGemini(GeminiClient $gemini): AiAgentService
    {
        return new AiAgentService(
            new ReportClassifier,
            new CompletenessChecker,
            new UrgencyAssessor,
            new RecommendationComposer,
            $gemini,
        );
    }

    private function kunciBaruValid(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    // ------------------------------------------------------------------
    // H14-M1 — optimistic concurrency tahan sedetik yang sama
    // ------------------------------------------------------------------

    public function test_m1_duplikat_ditolak_walau_pemenang_menulis_dalam_detik_yang_sama(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ])]);

        // Bekukan jam: SEMUA stempel (pre-check, pemenang, tulis)
        // jatuh dalam detik yang sama — perbandingan stempel buta
        // total di sini, hanya versi yang bisa menangkapnya. Tanpa
        // perbaikan H14-M1, tes ini GAGAL (duplikat menang).
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 12, 0, 0));

        try {
            // Laporan SUDAH pernah dianalisis sebelumnya (ai_* terisi
            // + ai_version 1) — ini kuncinya: pre-check analyze()
            // menangkap ai_analyzed_at NON-NULL, jadi pemenang yang
            // menulis dalam detik yang sama menghasilkan stempel
            // yang IDENTIK dengan pre-check. (Bila laporan belum
            // pernah dianalisis, pre-check null vs stempel pemenang
            // non-null tetap berbeda — perbandingan stempel masih
            // menangkapnya, dan tes ini tidak membuktikan apa-apa.
            // Inilah skenario probe Hunt 14: analisis pemicu dulu,
            // baru dua analyze() bersamaan.)
            $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
            $report->forceFill([
                'ai_category_id' => $report->category_id,
                'ai_urgency' => 'tinggi',
                'ai_mode' => 'aturan',
                'ai_analyzed_at' => now(),
                'ai_recommendation' => 'Saran analisis pertama.',
                'ai_version' => 1,
            ])->save();

            // Stub: di tengah refine(), "analisis lain" menang duluan
            // — menulis ai_* + status menunggu_admin DALAM DETIK YANG
            // SAMA (ai_analyzed_at = now(), TANPA addSecond) dan
            // menaikkan ai_version seperti pemenang sungguhan.
            $geminiPemenang = new class extends GeminiClient
            {
                public function refine(Report $report, array $hasilAturan): ?array
                {
                    Report::whereKey($report->getKey())->first()->tulisKolomInternal([
                        'ai_category_id' => $report->category_id,
                        'ai_urgency' => 'tinggi',
                        'ai_mode' => 'gemini',
                        'ai_analyzed_at' => now(),
                        'ai_recommendation' => 'Saran pemenang — jangan ditimpa.',
                        'ai_version' => 2,
                    ]);
                    Report::whereKey($report->getKey())->update(['status' => Report::STATUS_ADMIN]);

                    return parent::refine($report, $hasilAturan);
                }
            };

            $this->assertFalse($this->layananDenganGemini($geminiPemenang)->analyze($report));

            // Hasil pemenang UTUH — tidak ditimpa duplikat basi.
            $segar = $report->fresh();
            $this->assertSame(Report::STATUS_ADMIN, $segar->status);
            $this->assertSame('Saran pemenang — jangan ditimpa.', $segar->ai_recommendation);
            $this->assertSame(2, $segar->ai_version);
            // Tidak ada riwayat "Diverifikasi awal" kedua dari duplikat.
            $this->assertSame(0, ReportStatusHistory::where('report_id', $report->id)
                ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_m1_analyze_menaikkan_ai_version_tiap_tulis(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ])]);

        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->assertSame(0, (int) $report->fresh()->ai_version);

        $this->assertTrue($this->layananDenganGemini(new GeminiClient)->analyze($report));
        $this->assertSame(1, (int) $report->fresh()->ai_version);

        // Analisis ulang dari menunggu_admin (reanalyze sah, dari
        // snapshot segar) tetap lolos dan menaikkan versi lagi.
        $this->assertTrue($this->layananDenganGemini(new GeminiClient)->analyze($report));
        $this->assertSame(2, (int) $report->fresh()->ai_version);
    }

    // ------------------------------------------------------------------
    // H14-M3 — app-key:rotate atomis menyeluruh
    // ------------------------------------------------------------------

    public function test_m3_rotate_atomik_baris_rusak_membatalkan_seluruh_rotasi(): void
    {
        $baik = $this->createReport();
        $rusak = $this->createReport();
        DB::table('reports')->where('id', $rusak->id)->update(['reporter_name' => 'bukan-ciphertext-valid']);

        $cipherBaikSebelum = DB::table('reports')->where('id', $baik->id)->value('reporter_name');
        $sidikAwal = hash('sha256', (string) config('app.key'));
        Setting::set('app_key_fingerprint', $sidikAwal);

        $this->artisan('app-key:rotate', [
            '--new-key' => $this->kunciBaruValid(),
            '--force' => true,
        ])->assertExitCode(1);

        // ATOMISITAS (H14-M3): laporan BAIK tidak ikut terotasi —
        // satu baris rusak membatalkan SELURUH rotasi (rollback),
        // bukan hanya fase user. Sebelum perbaikan, laporan baik
        // sudah berkunci baru di titik ini (setengah-terotasi).
        $this->assertSame($cipherBaikSebelum, DB::table('reports')->where('id', $baik->id)->value('reporter_name'));
        $this->assertSame($sidikAwal, Setting::get('app_key_fingerprint'));
        // Ciphertext baik masih terbaca dengan kunci LAMA.
        $this->assertSame('Budi Santoso', \Illuminate\Support\Facades\Crypt::decryptString($cipherBaikSebelum));
        // Baris rusak tidak diubah.
        $this->assertSame('bukan-ciphertext-valid', DB::table('reports')->where('id', $rusak->id)->value('reporter_name'));
    }

    public function test_m3_rotate_sukses_memperbarui_fingerprint_dan_data_terbaca_kunci_baru(): void
    {
        $report = $this->createReport();
        $kunciBaru = $this->kunciBaruValid();

        $this->artisan('app-key:rotate', [
            '--new-key' => $kunciBaru,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertSame(hash('sha256', $kunciBaru), Setting::get('app_key_fingerprint'));

        $enkripterBaru = new Encrypter(base64_decode(substr($kunciBaru, 7)), (string) config('app.cipher'));
        $this->assertSame(
            'Budi Santoso',
            $enkripterBaru->decryptString((string) DB::table('reports')->where('id', $report->id)->value('reporter_name'))
        );
    }

    // ------------------------------------------------------------------
    // H14-r01 — hasRealPhoto() memeriksa file benar-benar ada
    // ------------------------------------------------------------------

    public function test_r01_has_real_photo_false_bila_file_tidak_ada_di_disk(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Storage::fake('public');

        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/file-yang-tidak-ada.jpg',
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $this->assertFalse($report->fresh()->hasRealPhoto());

        // MapController::markerPublik tidak lagi mengembalikan URL 404.
        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $marker = $markers->firstWhere('public_id', $report->public_id);
        $this->assertNotNull($marker);
        $this->assertNull($marker['foto']);
    }

    public function test_r01_has_real_photo_true_bila_file_benar_ada(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Storage::fake('public');
        Storage::disk('public')->put('reports/ada.jpg', 'foto');

        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/ada.jpg',
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $this->assertTrue($report->fresh()->hasRealPhoto());

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $marker = $markers->firstWhere('public_id', $report->public_id);
        $this->assertNotNull($marker);
        // H20-r06: URL foto peta = route bergerbang status, bukan file publik.
        $this->assertStringContainsString('/foto-laporan/'.$report->public_id, (string) $marker['foto']);
    }

    // ------------------------------------------------------------------
    // H14-r02 — foto:bersihkan-yatim: jeda tenggang 1 jam
    // ------------------------------------------------------------------

    public function test_r02_file_muda_tidak_dihapus_file_lama_dihapus(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('reports/muda.jpg', 'foto');
        Storage::disk('public')->put('reports/tua.jpg', 'foto');
        // File "tua" berumur 2 jam; file "muda" baru saja ditulis.
        touch(Storage::disk('public')->path('reports/tua.jpg'), time() - 7200);

        $this->artisan('foto:bersihkan-yatim')->assertExitCode(0);

        $this->assertTrue(Storage::disk('public')->exists('reports/muda.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('reports/tua.jpg'));
    }

    public function test_r02_dry_run_melaporkan_hanya_file_tua(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('reports/muda.jpg', 'foto');
        Storage::disk('public')->put('reports/tua.jpg', 'foto');
        touch(Storage::disk('public')->path('reports/tua.jpg'), time() - 7200);

        $this->artisan('foto:bersihkan-yatim', ['--dry-run' => true])
            ->expectsOutputToContain('YATIM (dry-run): reports/tua.jpg')
            ->assertExitCode(0);

        // Dry-run tidak menghapus apa pun — dan tidak melaporkan
        // file muda sebagai yatim.
        $this->assertTrue(Storage::disk('public')->exists('reports/muda.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('reports/tua.jpg'));
    }

    // ------------------------------------------------------------------
    // H14-r06 — tiga command terjadwal
    // ------------------------------------------------------------------

    public function test_r06_tiga_command_terjadwal(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('foto:bersihkan-yatim')
            ->expectsOutputToContain('db:checkpoint')
            ->expectsOutputToContain('ai:analisis-tertunda')
            ->expectsOutputToContain('audit-log:prune')
            ->assertExitCode(0);
    }
}
