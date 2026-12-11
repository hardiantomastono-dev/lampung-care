<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\AdminAuditLog;
use App\Models\Category;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes fitur temuan Hunt Putaran 13 (ZIP #69).
 *
 *  - H13-M1: optimistic concurrency analyze() (duplikat basi ditolak).
 *  - H13-M2: pad kedua cabang OTP ke total yang sama.
 *  - H13-M3: block_lock_seconds/block_wait_seconds + LockTimeoutException → 429.
 *  - H13-M6: reanalyze gagal memberi alasan sesuai status segar.
 *  - H13-M7: app-key:rotate (FAILURE bila ada baris dilewati, fingerprint
 *    tidak diperbarui bila 0 berhasil, --dry-run).
 *  - H13-M10: ganti kata sandi berhasil tanpa flash error sesi.
 *  - H13-M13: deploy:check memakai nilai non-null + fail-closed bila
 *    tabel settings hilang.
 *  - H13-M15: foto:bersihkan-yatim.
 *  - H13-r01: approve tanpa dinas ditolak rapi.
 *  - H13-r02: institution_id dijaga di guard laporan final.
 *  - H13-r04: updateStory tanpa perubahan tidak menulis audit.
 *  - H13-r12: ganti sandi/email no-op tidak mencabut sesi.
 *  - H13-r14: regresi dari diperiksa_ai mempertahankan ai_* lama.
 *  - H13-r20: db:checkpoint.
 *  - H13-r24: flag wajib-ganti kata sandi mengarahkan /admin ke pengaturan.
 *  - Fitur C: hapus laporan permanen (admin bisa, warga tidak bisa).
 */
class Hunt13FixesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const WA = '081234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();

        $user = User::factory()->create([
            'email' => self::EMAIL,
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = self::WA;
        $user->save();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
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

    // ------------------------------------------------------------------
    // H13-M1 — optimistic concurrency
    // ------------------------------------------------------------------

    public function test_m1_analyze_menolak_duplikat_basi_bila_pemenang_sudah_menulis(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ])]);

        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        // Stub: di tengah refine() (meniru jeda Gemini 8 detik),
        // "analisis lain" menang duluan — menulis ai_* + status
        // menunggu_admin langsung ke DB.
        $geminiPemenang = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                Report::whereKey($report->getKey())->first()->tulisKolomInternal([
                    'ai_category_id' => $report->category_id,
                    'ai_urgency' => 'tinggi',
                    'ai_mode' => 'gemini',
                    'ai_analyzed_at' => now()->addSecond(),
                    'ai_recommendation' => 'Saran pemenang — jangan ditimpa.',
                    // H14-M1: pemenang sungguhan menaikkan ai_version
                    // (lihat AiAgentService) — stub menirunya supaya
                    // tes menguji mekanisme versi, bukan hanya stempel.
                    'ai_version' => 1,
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
        $this->assertSame('gemini', $segar->ai_mode);
        // Tidak ada riwayat "Diverifikasi awal" kedua dari duplikat.
        $this->assertSame(0, ReportStatusHistory::where('report_id', $report->id)
            ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')->count());
    }

    public function test_m1_analyze_menolak_bila_admin_mengedit_saat_gemini_berjalan(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'infrastruktur',
            'urgency' => 'sedang',
            'recommendation' => 'Teruskan ke Dinas PUPR untuk perbaikan jalan.',
        ])]);

        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        // Stub: di tengah refine(), admin mengedit judul (varian
        // A3-r5) — updated_at berubah jelas (stempel +5 detik,
        // supaya tidak sama dengan stempel pre-check sedetik yang
        // sama di SQLite).
        $geminiEdit = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                Report::whereKey($report->getKey())->update([
                    'title' => 'Jalan rusak — sudah diperbaiki warga sebagian',
                    'updated_at' => now()->addSeconds(5),
                ]);

                return parent::refine($report, $hasilAturan);
            }
        };

        $this->assertFalse($this->layananDenganGemini($geminiEdit)->analyze($report));

        // Edit admin dipertahankan; analisis basi tidak menulis ai_*.
        $segar = $report->fresh();
        $this->assertSame('Jalan rusak — sudah diperbaiki warga sebagian', $segar->title);
        $this->assertNull($segar->ai_analyzed_at);
        $this->assertSame(Report::STATUS_BARU, $segar->status);
    }

    public function test_m1_analyze_normal_tetap_berhasil(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ])]);

        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->assertTrue($this->layananDenganGemini(new GeminiClient)->analyze($report));
        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
    }

    // ------------------------------------------------------------------
    // H13-M2 — pad kedua cabang OTP
    // ------------------------------------------------------------------

    public function test_m2_kedua_cabang_request_otp_dipad_ke_total_yang_sama(): void
    {
        config(['otp.timing_delay_ms' => 400]);

        // Cabang tidak-cocok (WA salah).
        $mulaiTidakCocok = microtime(true);
        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => '089999999999',
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'));
        $waktuTidakCocok = microtime(true) - $mulaiTidakCocok;

        // Cabang cocok (WA benar) — mail difake (array), jadi tanpa
        // pad cabang ini akan jauh lebih cepat dari cabang SMTP asli.
        $mulaiCocok = microtime(true);
        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'));
        $waktuCocok = microtime(true) - $mulaiCocok;

        // Kedua cabang mencapai lantai yang sama (toleransi timer).
        $this->assertGreaterThanOrEqual(0.35, $waktuTidakCocok, 'Cabang tidak-cocok tidak dipad.');
        $this->assertGreaterThanOrEqual(0.35, $waktuCocok, 'Cabang cocok tidak dipad.');
        $this->assertLessThan(0.5, abs($waktuCocok - $waktuTidakCocok), 'Selisih kedua cabang terlalu besar — oracle timing masih terbuka.');
    }

    public function test_m2_nilai_bawaan_delay_2500_ms(): void
    {
        // H13-M2: lantai naik 2000 → 2500 ms (di tengah kisaran
        // round-trip SMTP Gmail 1–3 detik).
        $this->assertSame(2500, config('otp.timing_delay_ms'));
    }

    // ------------------------------------------------------------------
    // H13-M3 — session block config + LockTimeoutException → 429
    // ------------------------------------------------------------------

    public function test_m3_konfigurasi_block_lock_dan_wait_terdefinisi(): void
    {
        $this->assertSame(30, config('session.block_lock_seconds'));
        $this->assertSame(15, config('session.block_wait_seconds'));
    }

    public function test_m3_lock_timeout_exception_dirender_429_ramah(): void
    {
        Route::get('/tes-kunci-sesi', function () {
            throw new \Illuminate\Contracts\Cache\LockTimeoutException;
        });

        $this->get('/tes-kunci-sesi')->assertStatus(429);
        $this->get('/tes-kunci-sesi', ['Accept' => 'application/json'])
            ->assertStatus(429)
            ->assertJsonFragment(['message' => 'Permintaan lain dari sesi ini masih berjalan — coba lagi sebentar lagi.']);
    }

    // ------------------------------------------------------------------
    // H13-M6 — reanalyze memberi alasan sesuai status segar
    // ------------------------------------------------------------------

    public function test_m6_reanalyze_laporan_diteruskan_gagal_dengan_alasan_status(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginAdmin();

        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // H13-M10 — ganti kata sandi berhasil tanpa flash error sesi
    // ------------------------------------------------------------------

    public function test_m10_ganti_kata_sandi_berhasil_tanpa_flash_error(): void
    {
        $this->loginAdmin();

        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'KataSandiBaru123!@#',
            'password_confirmation' => 'KataSandiBaru123!@#',
        ])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $this->assertTrue(Hash::check('KataSandiBaru123!@#', User::where('email', 'admin@lampungcare.local')->first()->password));
    }

    // ------------------------------------------------------------------
    // H13-M7 — app-key:rotate
    // ------------------------------------------------------------------

    private function kunciBaruValid(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    public function test_m7_rotate_dry_run_tidak_menulis_apa_pun(): void
    {
        $sidikAwal = Setting::get('app_key_fingerprint');
        $report = $this->createReport();

        $this->artisan('app-key:rotate', [
            '--new-key' => $this->kunciBaruValid(),
            '--dry-run' => true,
            '--force' => true,
        ])->assertExitCode(0);

        // Tidak ada yang berubah: fingerprint sama, ciphertext sama.
        $this->assertSame($sidikAwal, Setting::get('app_key_fingerprint'));
        $this->assertSame($report->fresh()->reporter_name, $report->reporter_name);
    }

    public function test_m7_rotate_gagal_bila_ada_baris_tidak_bisa_didekripsi_dan_fingerprint_tidak_berubah(): void
    {
        // Rusak ciphertext satu laporan (bukan ciphertext valid).
        $report = $this->createReport();
        DB::table('reports')->where('id', $report->id)->update(['reporter_name' => 'bukan-ciphertext-valid']);

        $sidikAwal = hash('sha256', (string) config('app.key'));
        Setting::set('app_key_fingerprint', $sidikAwal);

        $this->artisan('app-key:rotate', [
            '--new-key' => $this->kunciBaruValid(),
            '--force' => true,
        ])->assertExitCode(1);

        // Fingerprint TIDAK diperbarui (rotasi sebagian tidak boleh
        // dianggap sukses).
        $this->assertSame($sidikAwal, Setting::get('app_key_fingerprint'));
        // Baris yang dilewati tidak diubah.
        $this->assertSame('bukan-ciphertext-valid', DB::table('reports')->where('id', $report->id)->value('reporter_name'));
    }

    // ------------------------------------------------------------------
    // H13-M11 — penjaga memori foto
    // ------------------------------------------------------------------

    /** Bangun JPEG solid dari GD; kembalikan path file sementara. */
    private function bangunJpeg(int $lebar, int $tinggi): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('lc-m11-', true).'.jpg';
        $img = imagecreatetruecolor($lebar, $tinggi);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 120, 200));
        imagejpeg($img, $path, 85);
        imagedestroy($img);

        return $path;
    }

    public function test_m11_foto_24mp_ditolak_pada_memory_limit_rendah_foto_kecil_lolos(): void
    {
        // Bangun file 24 MP dulu dengan limit DINAIIKAN (membuat
        // gambar 6000x4000 butuh ~96 MB sendiri); baru turunkan
        // limit ke 64M dan uji penjaga — tanpa urutan ini
        // imagecreatetruecolor() sendiri yang kehabisan memori.
        $limitAwal = ini_get('memory_limit');
        ini_set('memory_limit', '512M');
        $besar = $this->bangunJpeg(6000, 4000); // 24 MP, tanpa rotasi.
        $kecil = $this->bangunJpeg(200, 200);

        try {
            // Limit dihitung dari pemakaian SAAT INI (+16 MB): nilai
            // tetap 64M akan gagal di-set bila pemakaian proses sudah
            // di atas itu ("Failed to set memory limit...") — dan
            // pemakaian tumbuh antar-tes dalam satu proses phpunit.
            // Tersedia = limit − cadangan 32 MB ≈ 16 MB − (pemakaian
            // di atas perkiraan) — foto 24 MP (butuh ~96 MB MENURUT
            // AKUNTANSI PENJAGA, bukan pemakaian Zend yang sebenarnya
            // — lihat H14-r04: buffer GD tidak dihitung memory_limit
            // di build ini) tetap jelas ditolak, foto kecil tetap lolos.
            $limitRendah = (int) (memory_get_usage() / 1048576) + 16;
            ini_set('memory_limit', $limitRendah.'M');

            $layanan = new \App\Services\PhotoStorage;
            // 24 MP butuh ~96 MB > tersedia → ditolak.
            $this->assertNull($layanan->storeCleanPhoto(
                new \Illuminate\Http\UploadedFile($besar, 'besar.jpg', 'image/jpeg', null, true)
            ));
            // Foto kecil tetap lolos pada limit yang sama.
            $this->assertNotNull($layanan->storeCleanPhoto(
                new \Illuminate\Http\UploadedFile($kecil, 'kecil.jpg', 'image/jpeg', null, true)
            ));
        } finally {
            ini_set('memory_limit', $limitAwal);
            @unlink($besar);
            @unlink($kecil);
        }
    }

    public function test_m11_foto_12mp_diterima_pada_memory_limit_128m(): void
    {
        // Regresi SecurityHuntTest 12 MP: foto HP 4000x3000 tanpa
        // rotasi hanya butuh ~48 MB (pengali 1) — harus lolos di
        // 128M. Rumus blanket ×4×2 (96 MB) menolaknya secara salah.
        $path = $this->bangunJpeg(4000, 3000);

        try {
            $this->assertNotNull((new \App\Services\PhotoStorage)->storeCleanPhoto(
                new \Illuminate\Http\UploadedFile($path, 'foto-hp.jpg', 'image/jpeg', null, true)
            ));
        } finally {
            @unlink($path);
        }
    }

    // ------------------------------------------------------------------
    // H13-M13 — deploy:check nilai non-null + fail-closed settings
    // ------------------------------------------------------------------

    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            // H16-M5: CACHE_STORE harus persisten + SESSION_BLOCK != 0.
            'cache.default' => 'database',
            'session.block' => 10,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        // H16-r08: daftar bawaan bootstrap/app.php memakai rentang
        // privat PENUH — sejak H16-r08 itu menggagalkan deploy
        // produksi, jadi konfigurasi "valid" memakai daftar yang
        // sudah dipersempit (IP proxy contoh).
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    public function test_m13_fingerprint_tidak_gagal_bila_hanya_baris_kosong(): void
    {
        // Instalasi segar: admin seed ada (whatsapp null), tidak ada
        // laporan — kunci "berubah" sebelum ada data terproteksi
        // HARUS lolos (pemeriksaan lama: users->exists() menganggap
        // admin seed sebagai data terproteksi dan menggagalkan).
        // Catatan: setUp membuat satu user warga dengan whatsapp
        // terisi — whatsapp-nya dikosongkan dulu supaya skenario
        // "belum ada data terproteksi" benar-benar terpenuhi.
        $this->setProduksiValid();
        DB::table('users')->update(['whatsapp' => null]);
        Setting::set('app_key_fingerprint', hash('sha256', 'kunci-lama-yang-berbeda'));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertSame(0, Report::count());
        $this->assertSame(0, DB::table('users')->whereNotNull('whatsapp')->count());

        $this->artisan('deploy:check')->assertExitCode(0);
        $this->assertSame(hash('sha256', (string) config('app.key')), Setting::get('app_key_fingerprint'));
    }

    public function test_m13_settings_hilang_padahal_data_terproteksi_gagal_fail_closed(): void
    {
        $this->setProduksiValid();
        $this->createReport(); // reporter_name terenkripsi (non-null).
        Schema::dropIfExists('settings');

        $this->artisan('deploy:check')
            ->expectsOutputToContain('Tabel settings TIDAK ADA')
            ->assertExitCode(1);
    }

    public function test_m20_mailer_array_ditolak_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['mail.default' => 'array']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('MAIL_MAILER=array')
            ->assertExitCode(1);
    }

    public function test_m20_smtp_tanpa_password_ditolak_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['mail.mailers.smtp.password' => '']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('kata sandinya kosong (mail.mailers.smtp.password kosong') // Hunt 31 C-r07: kunci config disebut
            ->assertExitCode(1);
    }

    // ------------------------------------------------------------------
    // H13-M15 — foto:bersihkan-yatim
    // ------------------------------------------------------------------

    public function test_m15_foto_yatim_dihapus_yang_dirujuk_dan_sentinel_aman(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('reports/dirujuk.jpg', 'foto');
        Storage::disk('public')->put('reports/yatim.jpg', 'foto');
        Storage::disk('public')->put('reports/placeholder.jpg', 'sentinel');
        Storage::disk('public')->put('stories/yatim-cerita.jpg', 'foto');

        // H14-r02: file yatim di sini harus berumur > 1 jam, kalau
        // tidak jeda tenggang akan melewatinya (lihat tes H14-r02
        // di Hunt14FixesTest). Storage::fake memakai disk lokal,
        // jadi umur file diatur lewat touch() pada path nyatanya.
        foreach (['reports/yatim.jpg', 'stories/yatim-cerita.jpg'] as $lama) {
            touch(Storage::disk('public')->path($lama), time() - 7200);
        }

        $this->createReport(['photo_path' => 'reports/dirujuk.jpg']);

        // Dry-run: tidak ada yang dihapus.
        $this->artisan('foto:bersihkan-yatim', ['--dry-run' => true])
            ->expectsOutputToContain('YATIM (dry-run): reports/yatim.jpg')
            ->expectsOutputToContain('YATIM (dry-run): stories/yatim-cerita.jpg')
            ->assertExitCode(0);
        $this->assertTrue(Storage::disk('public')->exists('reports/yatim.jpg'));

        // Jalankan sungguhan.
        $this->artisan('foto:bersihkan-yatim')->assertExitCode(0);
        $this->assertFalse(Storage::disk('public')->exists('reports/yatim.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('stories/yatim-cerita.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('reports/dirujuk.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('reports/placeholder.jpg'));
    }

    // ------------------------------------------------------------------
    // H13-r01 / r02 / r04 / r12 / r14 / r20 / r24
    // ------------------------------------------------------------------

    public function test_r01_approve_tanpa_dinas_ditolak_laporan_tetap_menunggu(): void
    {
        // Kategori "Lainnya" tanpa instansi otomatis + tanpa saran AI
        // + tanpa dinas yang ditetapkan → S-08 / sentinel r01 menolak.
        $lainnya = Category::where('slug', 'lainnya')->firstOrFail();
        $this->assertNull($lainnya->institution);
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $lainnya->id,
        ]);
        $report->forceFill(['ai_category_id' => null, 'institution_id' => null])->save();

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect();

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNull($report->fresh()->institution_id);
    }

    public function test_r02_ubah_dinas_laporan_final_ditolak_tanpa_perubahan_lolos(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $dinasLain = \App\Models\Institution::orderBy('id')->get()->last();
        $this->assertNotSame((int) $report->institution_id, (int) $dinasLain->id);
        $this->loginAdmin();

        $payload = [
            'status' => Report::STATUS_SELESAI,
            'urgency' => $report->urgencyOrDefault(),
            'is_darurat' => '0',
            'institution_id' => $dinasLain->id,
            'kronologi' => $report->kronologi,
            'dampak' => $report->dampak,
            'aspirasi' => $report->aspirasi,
        ];

        // Ubah dinas laporan final → ditolak validasi.
        $this->put(route('admin.reports.update', ['report' => $report->id]), array_merge($payload, ['versi_laporan' => AdminController::versiLaporan($report->fresh())]))
            ->assertSessionHasErrors('status');
        $this->assertNotSame((int) $dinasLain->id, (int) $report->fresh()->institution_id);

        // Submit ulang tanpa perubahan dinas → lolos.
        $payload['institution_id'] = $report->institution_id;
        $this->put(route('admin.reports.update', ['report' => $report->id]), array_merge($payload, ['versi_laporan' => AdminController::versiLaporan($report->fresh())]))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_r04_update_story_tanpa_perubahan_tidak_menulis_audit(): void
    {
        $story = Story::create([
            'title' => 'Cerita warga',
            'body' => 'Isi cerita warga yang cukup panjang untuk lolos validasi minimal 50 karakter.',
            'author_name' => 'Warga',
            'published_at' => now()->subDay(),
        ]);
        $this->loginAdmin();

        $auditAwal = AdminAuditLog::where('aksi', 'ubah_cerita')->count();

        $this->put(route('admin.stories.update', ['story' => $story->id]), [
            'versi_cerita' => AdminController::versiCerita($story->fresh()),
            'title' => 'Cerita warga',
            'body' => 'Isi cerita warga yang cukup panjang untuk lolos validasi minimal 50 karakter.',
            'author_name' => 'Warga',
            'published' => '1',
        ])
            ->assertRedirect(route('admin.stories.index'))
            ->assertSessionHas('success', 'Tidak ada perubahan pada cerita "Cerita warga".');

        $this->assertSame($auditAwal, AdminAuditLog::where('aksi', 'ubah_cerita')->count());
    }

    public function test_r12_ganti_sandi_noop_tidak_mencabut_sesi(): void
    {
        // Kata sandi saat ini harus KUAT (Password::defaults:
        // min 12 + besar-kecil + angka + simbol) supaya lolos
        // validasi dan mencapai cabang no-op — 'admin123' lemah
        // dan ditolak validasi sebelum cabang itu.
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('KuatLama123!@#')]);
        $this->loginAdmin();

        $this->post(route('admin.settings.password'), [
            'current_password' => 'KuatLama123!@#',
            'password' => 'KuatLama123!@#',
            'password_confirmation' => 'KuatLama123!@#',
        ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Tidak ada perubahan: kata sandi baru sama dengan kata sandi saat ini.');

        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'ganti_kata_sandi']);
    }

    public function test_r12_ganti_email_noop_tidak_meregenerasi(): void
    {
        // Email sama dengan sekarang ditolak VALIDASI (aturan closure
        // lama, dikunci AdminEmailChangeTest) — tidak ada perubahan,
        // tidak ada pencabutan sesi, tidak ada audit. Cabang no-op
        // di transaksi ("Tidak ada perubahan") tetap ada sebagai
        // jaring pengaman race; lewat HTTP biasa validasi ini yang
        // menolak duluan.
        $this->loginAdmin();

        $this->post(route('admin.settings.email'), [
            'email' => 'admin@lampungcare.local',
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'ganti_email']);
        $this->assertSame('admin@lampungcare.local', User::where('email', 'admin@lampungcare.local')->first()->email);
    }

    public function test_r14_regresi_dari_diperiksa_ai_mempertahankan_ai_lama(): void
    {
        // r14: bila analisis-ulang GAGAL pada laporan diperiksa_ai
        // yang SUDAH punya analisis lama, ai_* lama dipertahankan
        // (tidak dihapus, tidak diregresi ke baru_masuk). Kegagalan
        // dipaksa lewat stub Gemini yang mengedit laporan di tengah
        // hitungan (varian A3-r5, H13-M1) — tulis basi ditolak,
        // pulihkanStatusBaru() membiarkan saran lama utuh.
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'infrastruktur',
            'urgency' => 'sedang',
            'recommendation' => 'Teruskan ke Dinas PUPR untuk perbaikan jalan.',
        ])]);

        $geminiEdit = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                Report::whereKey($report->getKey())->update([
                    'title' => 'Jalan rusak — sudah diperbaiki warga sebagian',
                    'updated_at' => now()->addSeconds(5),
                ]);

                return parent::refine($report, $hasilAturan);
            }
        };
        $this->app->instance(AiAgentService::class, $this->layananDenganGemini($geminiEdit));

        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $waktuAnalisisLama = now()->subHour()->toDateTimeString();
        $report->forceFill([
            'ai_category_id' => $report->category_id,
            'ai_urgency' => 'tinggi',
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => $waktuAnalisisLama,
            'ai_recommendation' => 'Saran lama yang sudah diverifikasi.',
        ])->save();

        $this->loginAdmin();
        $this->post(route('admin.reports.return', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
            'note' => 'Perlu dicek lagi.',
        ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Status tetap diperiksa_ai (TIDAK diregresi ke baru_masuk)
        // dan saran lama UTUH.
        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_AI, $segar->status);
        $this->assertSame('Saran lama yang sudah diverifikasi.', $segar->ai_recommendation);
        $this->assertSame($waktuAnalisisLama, $segar->ai_analyzed_at->toDateTimeString());
        $this->assertSame('tinggi', $segar->ai_urgency);
    }

    public function test_r24_flag_wajib_ganti_mengarahkan_dasbor_ke_pengaturan(): void
    {
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->must_change_password = true;
        $admin->save();
        $this->loginAdmin();

        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error', 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');
    }

    // ------------------------------------------------------------------
    // Fitur C — hapus laporan permanen
    // ------------------------------------------------------------------

    public function test_hapus_laporan_admin_menghapus_baris_foto_dukungan_riwayat_dan_mencatat_audit(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('reports/hapus-saya.jpg', 'foto');
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'photo_path' => 'reports/hapus-saya.jpg',
        ]);
        $report->supports()->create([
            'token_hash' => hash('sha256', 'token-dukungan-tes'),
            'ip_hash' => hash('sha256', '127.0.0.1'),
        ]);

        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)->count());
        $this->assertSame(1, $report->supports()->count());

        $this->loginAdmin();
        $this->delete(route('admin.reports.destroy', ['report' => $report->id]), [
            'current_password' => 'admin123',
        ])
            ->assertRedirect(route('admin.reports.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('reports', ['id' => $report->id]);
        $this->assertDatabaseMissing('report_status_histories', ['report_id' => $report->id]);
        $this->assertDatabaseMissing('report_supports', ['report_id' => $report->id]);
        $this->assertFalse(Storage::disk('public')->exists('reports/hapus-saya.jpg'));
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'hapus_laporan',
        ]);
        $audit = AdminAuditLog::where('aksi', 'hapus_laporan')->firstOrFail();
        $this->assertStringContainsString($report->tracking_code, $audit->detail);
        $this->assertStringContainsString($report->title, $audit->detail);
    }

    public function test_hapus_laporan_warga_dan_tamu_tidak_bisa(): void
    {
                $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Tamu (belum login admin) → dialihkan ke login admin.
        $this->delete(route('admin.reports.destroy', ['report' => $report->id]))
            ->assertRedirect();

        $this->assertDatabaseHas('reports', ['id' => $report->id]);

        // Warga biasa (login user, bukan admin) → ditolak.
        $this->actingAs(User::where('email', self::EMAIL)->first());
        $this->delete(route('admin.reports.destroy', ['report' => $report->id]))
            ->assertRedirect('/admin/login');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
    }

    public function test_tombol_x_sembunyikan_bukan_hapus_dan_halaman_detail_memuat_tombol_hapus(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $this->loginAdmin();

        // Halaman detail memuat tombol hapus permanen.
        $htmlDetail = $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Hapus Laporan Permanen', $htmlDetail);

        // Tombol X (di daftar admin) memperjelas dirinya BUKAN hapus:
        // label/tooltip menyebut laporan tetap tampil publik.
        $htmlDaftar = $this->get(route('admin.reports.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Sembunyikan dari daftar admin — tampilan publiknya tidak berubah', $htmlDaftar);
    }
}
