<?php

namespace Tests\Feature;

use App\Http\Controllers\MapController;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoReportSeeder;
use Database\Seeders\DemoStorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 12 — INFRASTRUKTUR + PERMUKAAN PUBLIK (ZIP #67).
 * Mencakup H12-M13, H12-r35, H12-r16, H12-r10 (dokumen), H12-r11,
 * H12-r13, H12-r14 (peringatan), H12-r18, H12-r21 (dokumen),
 * H12-r22, H12-r24 (perilaku — tes kunci di Zip34KelompokCTest),
 * H12-r25, H12-r26, H12-r29 (komentar — dicek manual), H12-r31,
 * H12-r34, H12-M17 (bagian seeder), H12-M2/M3 (bagian tombol),
 * H12-M6 pilihan C-a (SESSION_DRIVER), H12-M8 pilihan A+B
 * (fingerprint APP_KEY + app-key:rotate).
 */
class Hunt12InfraPublikTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        Storage::fake('public');
        Setting::flushCache();
    }

    /** Setel SEMUA config produksi ke nilai yang lolos deploy:check. */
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
            // H13-M20: smtp tanpa MAIL_PASSWORD ditolak di produksi.
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        // H16-r08: daftar bawaan bootstrap/app.php memakai rentang
        // privat PENUH — sejak H16-r08 itu menggagalkan deploy
        // produksi, jadi konfigurasi "valid" memakai daftar yang
        // sudah dipersempit (IP proxy contoh).
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        // H12-M6 (b, agen lain): EnsureAdmin menolak sesi admin tanpa
        // stempel login bila password_changed_at terisi — sesi
        // actingAs tidak punya stempel itu, jadi setel eksplisit
        // (login "sekarang", sesudah password_changed_at dari seed).
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // ------------------------------------------------------------------
    // H12-r13 — normalisasiWa menolak nomor degeneratif 62 + nol semua
    // ------------------------------------------------------------------

    public function test_normalisasi_wa_menolak_62_nol_semua(): void
    {
        $this->assertSame('', Report::normalisasiWa('6200000000000'));
        $this->assertSame('', Report::normalisasiWa('620000000001'));
        $this->assertSame('', Report::normalisasiWa('62'));
    }

    public function test_normalisasi_wa_nomor_sah_tidak_berubah(): void
    {
        $this->assertSame('081234567890', Report::normalisasiWa('081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('6281234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('+6281234567890'));
        // H11-02 tetap berlaku: 62 + 00... → buang semua nol depan.
        $this->assertSame('081234567890', Report::normalisasiWa('620081234567890'));
    }

    // ------------------------------------------------------------------
    // H12-r11 — throttle di GET publik + admin (diperiksa via route)
    // ------------------------------------------------------------------

    #[DataProvider('penyediaRouteBerThrottle')]
    public function test_route_get_punya_throttle_sendiri(string $namaRoute, string $throttle): void
    {
        $middleware = Route::getRoutes()->getByName($namaRoute)->gatherMiddleware();

        $this->assertContains($throttle, $middleware, "Route {$namaRoute} tidak punya {$throttle}.");
    }

    public static function penyediaRouteBerThrottle(): array
    {
        return [
            'cerita detail' => ['stories.show', 'throttle:60,1,cerita-detail'],
            'tentang' => ['about.index', 'throttle:60,1,tentang'],
            'darurat' => ['darurat.index', 'throttle:60,1,darurat'],
            'bantuan' => ['bantuan.index', 'throttle:60,1,bantuan'],
            'lacak index' => ['track.index', 'throttle:60,1,lacak-index'],
            'lacak POST' => ['track.submit', 'throttle:60,1,lacak-post'],
            'verifikasi notice' => ['verification.notice', 'throttle:60,1,verifikasi-notice'],
            // ZIP #84: route tautan 'verification.verify' DIHAPUS —
            // diganti submit kode 'verification.code.submit'.
            'verifikasi kode' => ['verification.code.submit', 'throttle:10,1,verifikasi-kode'],
            'admin dashboard' => ['admin.dashboard', 'throttle:60,1,admin-dashboard'],
            'admin laporan' => ['admin.reports.index', 'throttle:60,1,admin-laporan'],
            'admin laporan hari ini' => ['admin.reports.today', 'throttle:60,1,admin-laporan-hari-ini'],
            'admin detail laporan' => ['admin.reports.show', 'throttle:60,1,admin-laporan-detail'],
            'admin aspirasi' => ['admin.aspirations.index', 'throttle:60,1,admin-aspirasi'],
            'admin peta' => ['admin.map.index', 'throttle:60,1,admin-peta'],
            'admin pengaturan' => ['admin.settings', 'throttle:60,1,admin-pengaturan'],
            'admin audit log' => ['admin.audit-log', 'throttle:60,1,admin-audit-log'],
            'admin ubah laporan' => ['admin.reports.edit', 'throttle:60,1,admin-laporan-ubah-form'],
            'admin cerita' => ['admin.stories.index', 'throttle:60,1,admin-cerita'],
            'admin buat cerita' => ['admin.stories.create', 'throttle:60,1,admin-cerita-buat'],
            'admin ubah cerita' => ['admin.stories.edit', 'throttle:60,1,admin-cerita-ubah-form'],
        ];
    }

    // ------------------------------------------------------------------
    // H12-r18 — fallback no-JS /lacak memakai POST (perilaku di TrackTest)
    // ------------------------------------------------------------------

    public function test_form_lacak_metode_post_bukan_get(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $html = $this->get('/lacak')->assertOk()->getContent();

        $this->assertStringContainsString('method="POST"', $html);
        $this->assertStringContainsString(route('track.submit'), $html);
        $this->assertStringNotContainsString('?kode=', $html);
    }

    // ------------------------------------------------------------------
    // H12-r22 — markup foto kartu memakai public_id, bukan id numerik
    // (ZIP #98: foto kartu kini <img src=fotoUrl()> di atas placeholder
    // inisial, menggantikan background-image .lc-ph-* — aturan yang
    // sama: tidak ada id numerik berurutan di markup foto publik)
    // ------------------------------------------------------------------

    public function test_kartu_pakai_class_public_id_bukan_id_numerik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $html = $this->get('/permasalahan')->assertOk()->getContent();

        $this->assertStringContainsString(
            '<img src="'.'/foto-laporan/'.$report->public_id.'"',
            $html
        );
        $this->assertStringNotContainsString('lc-ph-'.$report->id, $html);
    }

    // ------------------------------------------------------------------
    // H12-r25 — catatan lompat tahap disembunyikan dari /lacak
    // ------------------------------------------------------------------

    public function test_catatan_lompat_tahap_tidak_tampil_di_lacak_tapi_tampil_di_riwayat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Riwayat dibuat berurutan baru_masuk → diteruskan (lompat
        // 3 tahap): entri pertama dari createReport() berstatus
        // baru_masuk + note 'Laporan diterima'.
        $report = $this->createReport();
        $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        // H16-r17: entri lompat yang ditulis ADMIN wajib membawa
        // admin_id (baris riwayat tulisan admin selalu begitu;
        // admin_id null berarti ditulis SISTEM — mis. 'Diverifikasi
        // awal' dari analyze() — dan note-nya TIDAK disembunyikan).
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_TERUSKAN,
            'note' => 'ALASAN LOMPAT RAHASIA XYZ',
            'admin_id' => $admin->id,
        ]);

        // /lacak: catatan lompat tahap hilang, catatan biasa tetap ada.
        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('ALASAN LOMPAT RAHASIA XYZ')
            ->assertSee('Laporan diterima');

        // Riwayat (pemilik terverifikasi kode+WA): catatan tampil.
        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$report->tracking_code);

        $this->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('ALASAN LOMPAT RAHASIA XYZ');
    }

    public function test_alasan_penolakan_tetap_tampil_di_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => Report::STATUS_TOLAK]);
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_TOLAK,
            'note' => 'ALASAN TOLAK ABC',
        ]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('ALASAN TOLAK ABC');
    }

    // ------------------------------------------------------------------
    // H12-r26 — mini-map detail memakai jangkar, bukan lat/lng mentah
    // ------------------------------------------------------------------

    public function test_mini_map_detail_memakai_jangkar_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Pilih kecamatan yang punya jangkar di config.
        $peta = config('district-coordinates');
        $district = \App\Models\District::all()->first(fn ($d) => isset($peta[$d->name]));
        $this->assertNotNull($district, 'Tidak ada kecamatan berjangkar di config district-coordinates.');

        $village = $district->villages()->orderBy('name')->first();
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'district_id' => $district->id,
            'village_id' => $village->id,
            // lat/lng mentah SENGAJA meleset jauh dari jangkar.
            'latitude' => -5.5000,
            'longitude' => 106.2000,
        ]);

        [$latJangkar, $lngJangkar] = MapController::anchorCoordinates($report);
        $pxJangkar = number_format(min(96, max(4, ((($lngJangkar - 105.05) / 1.1 * 100 - 49) * 1.25 + 49))), 1);
        $pxMentah = number_format(min(96, max(4, (((106.2000 - 105.05) / 1.1 * 100 - 49) * 1.25 + 49))), 1);
        $this->assertNotSame($pxMentah, $pxJangkar, 'Koordinat mentah dan jangkar kebetulan sama — tes tidak membedakan.');

        $this->get(route('reports.show', ['public_id' => $report->public_id]))
            ->assertOk()
            ->assertSee('Lokasi pada Peta')
            ->assertSee('left:'.$pxJangkar.'%')
            ->assertDontSee('left:'.$pxMentah.'%');
    }

    // ------------------------------------------------------------------
    // H12-r31 — sentinel placeholder.jpg tidak merender gambar rusak
    // ------------------------------------------------------------------

    public function test_file_placeholder_nyata_dan_tidak_dirender_rusak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->assertFileExists(storage_path('app/public/placeholder.jpg'));

        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $report->forceFill(['photo_path' => 'placeholder.jpg'])->save();

        $this->get(route('reports.show', ['public_id' => $report->public_id]))
            ->assertOk()
            ->assertDontSee('storage/placeholder.jpg');

        $this->get('/permasalahan')->assertOk()->assertDontSee('storage/placeholder.jpg');

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('storage/placeholder.jpg');

        $this->assertFalse($report->fresh()->hasRealPhoto());
        $this->assertTrue($this->createReport(['status' => Report::STATUS_TERUSKAN])->hasRealPhoto());
    }

    // ------------------------------------------------------------------
    // H12-r34 + H12-M17 — seeder demo transaksional + tanpa ai_* fiktif
    // ------------------------------------------------------------------

    public function test_seeder_demo_melengkapi_yang_kurang_dan_tanpa_ai_recommendation(): void
    {
        $this->seed(DemoReportSeeder::class);
        $this->seed(DemoReportSeeder::class);
        $this->assertSame(8, Report::where('is_demo', true)->count());

        // Hapus satu demo → re-run melengkapi kembali ke 8 (guard per-kode).
        Report::where('tracking_code', 'LC-DEMO0003')->delete();
        $this->assertSame(7, Report::where('is_demo', true)->count());
        $this->seed(DemoReportSeeder::class);
        $this->assertSame(8, Report::where('is_demo', true)->count());

        // H12-M17: tidak ada laporan demo dengan ai_recommendation
        // mentah (fiksi analisis) — semua ai_* kosong.
        $this->assertSame(0, Report::where('is_demo', true)->whereNotNull('ai_recommendation')->count());
        $this->assertSame(0, Report::where('is_demo', true)->whereNotNull('ai_analyzed_at')->count());
        $this->assertSame(0, Report::where('is_demo', true)->whereNotNull('ai_mode')->count());
    }

    public function test_seeder_cerita_melengkapi_yang_kurang(): void
    {
        $this->seed(DemoStorySeeder::class);
        $this->seed(DemoStorySeeder::class);
        $this->assertSame(3, \App\Models\Story::where('is_demo', true)->count());

        \App\Models\Story::where('is_demo', true)->first()->delete();
        $this->seed(DemoStorySeeder::class);
        $this->assertSame(3, \App\Models\Story::where('is_demo', true)->count());
    }

    // ------------------------------------------------------------------
    // H12-M2/M3 — tombol Jalankan Ulang Analisis (data-confirm + diperiksa_ai)
    // ------------------------------------------------------------------

    public function test_tombol_analisis_ulang_tampil_untuk_diperiksa_ai_dengan_confirm(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => Report::STATUS_AI]);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Jalankan Ulang Analisis')
            ->assertSee('data-confirm');
    }

    public function test_tombol_analisis_ulang_tidak_tampil_untuk_diteruskan(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertDontSee('Jalankan Ulang Analisis');
    }

    // ------------------------------------------------------------------
    // H12-r17 — AdminSeeder menyetel flag wajib-ganti hanya saat akun baru
    // ------------------------------------------------------------------

    public function test_admin_seeder_menyetel_flag_wajib_ganti_saat_akun_baru_dibuat(): void
    {
        // TestCase::seed() membersihkan flag r17 sesudah seed (supaya
        // suite lain langsung bisa memakai admin hasil seed) — jadi
        // untuk menguji seeder itu SENDIRI, hapus akun + flag lalu
        // jalankan seeder LANGSUNG (artisan, bukan $this->seed()).
        $this->hapusAkunDanFlagAdmin();
        $this->seedAdminLangsung();

        // H20-r03: flag per-user pada akun seed baru, bukan Setting global.
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $this->assertTrue((bool) $admin->must_change_password);
        $this->assertNull(Setting::get('admin_must_change_password'));
    }

    public function test_admin_seeder_tidak_menyetel_ulang_flag_saat_re_seed(): void
    {
        $this->hapusAkunDanFlagAdmin();
        $this->seedAdminLangsung();
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $this->assertTrue((bool) $admin->must_change_password);

        // Simulasikan flag sudah dibersihkan sesudah admin
        // mengganti kata sandinya.
        $admin->must_change_password = false;
        $admin->save();
        $this->assertFalse((bool) $admin->fresh()->must_change_password);

        // Re-seed LANGSUNG (akun sudah ada) → flag TIDAK boleh
        // menyala lagi.
        $this->seedAdminLangsung();
        $this->assertFalse((bool) $admin->fresh()->must_change_password);
    }

    /**
     * Hapus akun + flag supaya seed berikutnya adalah "akun baru".
     * Dipakai tes seeder r17 di atas (lihat komentar di sana).
     */
    private function hapusAkunDanFlagAdmin(): void
    {
        User::where('email', 'admin@lampungcare.local')->delete();
        Setting::where('key', 'admin_must_change_password')->delete();
        Setting::flushCache();
    }

    /**
     * Jalankan AdminSeeder LANGSUNG lewat artisan (bukan
     * $this->seed()): TestCase::seed() membersihkan flag r17 sesudah
     * seed, jadi pengujian seeder itu sendiri harus lewat sini.
     */
    private function seedAdminLangsung(): void
    {
        $this->artisan('db:seed', ['--class' => AdminSeeder::class, '--no-interaction' => true]);
    }

    // ------------------------------------------------------------------
    // DeployCheck: H12-M13 / H12-r35 / H12-r16 / H12-M6 / H12-M8
    // ------------------------------------------------------------------

    public function test_deploy_check_gagal_bila_mailer_log_di_production(): void
    {
        $this->setProduksiValid();
        config(['mail.default' => 'log']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('MAIL_MAILER=log')
            ->assertExitCode(1);
    }

    public function test_deploy_check_gagal_bila_app_key_kosong(): void
    {
        $this->setProduksiValid();
        config(['app.key' => '']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_KEY kosong')
            ->assertExitCode(1);
    }

    public function test_deploy_check_gagal_bila_session_driver_bukan_database(): void
    {
        // H12-M6 pilihan C-a: SESSION_DRIVER=database syarat deploy.
        $this->setProduksiValid();
        config(['session.driver' => 'array']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('SESSION_DRIVER harus database')
            ->assertExitCode(1);
    }

    public function test_deploy_check_lolos_bila_semua_baru_valid(): void
    {
        $this->setProduksiValid();

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    public function test_deploy_check_peringatan_bila_audit_lebih_tua_dari_90_hari(): void
    {
        // H12-r16: bukti prune tidak jalan — hanya peringatan, exit 0.
        DB::table('admin_audit_logs')->insert([
            'admin_id' => null,
            'aksi' => 'masuk_admin',
            'detail' => 'entri tua untuk tes prune',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subDays(100),
        ]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('lebih tua dari 90 hari')
            ->assertExitCode(0);
    }

    public function test_deploy_check_gagal_bila_app_key_berubah_sesudah_ada_data(): void
    {
        // H12-M8 pilihan A: baseline disimpan saat jalan pertama;
        // kunci berubah + ada data → gagal.
        $this->createReport();
        $this->setProduksiValid();
        $this->artisan('deploy:check')->assertExitCode(0);

        $this->assertSame(
            hash('sha256', (string) config('app.key')),
            Setting::get('app_key_fingerprint')
        );

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_KEY BERUBAH')
            ->assertExitCode(1);
    }

    public function test_deploy_check_tidak_gagal_bila_app_key_berubah_tanpa_data(): void
    {
        // H12-M8 pilihan A: instalasi kosong — kunci berubah sebelum
        // ada data → baseline diperbarui, tidak digagalkan.
        $this->setProduksiValid();
        $this->artisan('deploy:check')->assertExitCode(0);

        User::query()->delete();
        $this->assertSame(0, Report::query()->count());
        $this->assertSame(0, User::query()->count());

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
        $this->assertSame(
            hash('sha256', (string) config('app.key')),
            Setting::get('app_key_fingerprint')
        );
    }

    // ------------------------------------------------------------------
    // H12-M8 pilihan B — app-key:rotate mengenkripsi ulang dengan benar
    // ------------------------------------------------------------------

    public function test_rotate_mengenkripsi_ulang_dan_hash_wa_dengan_kunci_baru(): void
    {
        $report = $this->createReport();
        $user = User::factory()->create(['whatsapp' => '081234567891']);
        $kunciLama = (string) config('app.key');
        $kunciBaru = 'base64:'.base64_encode(random_bytes(32));
        $this->assertNotSame($kunciLama, $kunciBaru);

        $mentahLama = DB::table('reports')->where('id', $report->id)->first();
        $waLama = DB::table('users')->where('id', $user->id)->value('whatsapp');

        $this->artisan('app-key:rotate', ['--new-key' => $kunciBaru, '--force' => true])
            ->expectsOutputToContain('Rotasi selesai')
            ->assertExitCode(0);

        // Ciphertext berubah, tapi dekripsi dengan kunci BARU
        // menghasilkan nilai asal.
        $enkripterBaru = new Encrypter(base64_decode(substr($kunciBaru, 7)), 'AES-256-CBC');
        $mentahBaru = DB::table('reports')->where('id', $report->id)->first();
        $this->assertNotSame($mentahLama->reporter_name, $mentahBaru->reporter_name);
        $this->assertNotSame($mentahLama->reporter_wa, $mentahBaru->reporter_wa);
        $this->assertSame('Budi Santoso', $enkripterBaru->decryptString($mentahBaru->reporter_name));
        $this->assertSame('081234567890', $enkripterBaru->decryptString($mentahBaru->reporter_wa));

        // Hash WA dihitung ulang dengan kunci baru.
        $this->assertSame(
            hash_hmac('sha256', Report::normalisasiWa('081234567890'), $kunciBaru),
            $mentahBaru->reporter_wa_hash
        );

        // WhatsApp user ikut dienkripsi ulang.
        $waBaru = DB::table('users')->where('id', $user->id)->value('whatsapp');
        $this->assertNotSame($waLama, $waBaru);
        $this->assertSame('081234567891', $enkripterBaru->decryptString($waBaru));

        // Fingerprint diperbarui ke kunci baru.
        $this->assertSame(hash('sha256', $kunciBaru), Setting::get('app_key_fingerprint'));
    }

    public function test_rotate_menolak_tanpa_maintenance_dan_tanpa_force(): void
    {
        $this->artisan('app-key:rotate', ['--new-key' => 'base64:'.base64_encode(random_bytes(32))])
            ->expectsOutputToContain('maintenance mode')
            ->assertExitCode(1);
    }

    public function test_rotate_menolak_kunci_baru_sama_dan_tidak_valid(): void
    {
        $this->artisan('app-key:rotate', ['--new-key' => (string) config('app.key'), '--force' => true])
            ->expectsOutputToContain('SAMA dengan kunci lama')
            ->assertExitCode(1);

        $this->artisan('app-key:rotate', ['--new-key' => 'bukan-kunci', '--force' => true])
            ->expectsOutputToContain('tidak valid')
            ->assertExitCode(1);
    }
}
