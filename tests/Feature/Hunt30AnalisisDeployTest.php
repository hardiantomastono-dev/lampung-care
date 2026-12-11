<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Http\Controllers\MapController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\GeminiClient;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 30 gelombang 2 — analisis-kuota + deploy:check:
 * A-r03 refund sesudah Gemini, B-r03 refund jendela baru, B-r04
 * inferensi tombol analisis ulang, C-r13 klaim keberhasilan admin
 * lain, C-r07 hardcode kuota, A-r07=B-r11 deploy:check driver
 * efektif/rantai tak terdefinisi. */
class Hunt30AnalisisDeployTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
        config(['otp.timing_delay_ms' => 0]);
    }

    protected function tearDown(): void
    {
        TrustProxies::at(['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
        parent::tearDown();
    }

    private function loginAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin30-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    private function panggilAdmin(string $metode, array $argumen = []): mixed
    {
        $ref = new ReflectionMethod(AdminController::class, $metode);
        $ref->setAccessible(true);

        return $ref->invokeArgs(app(AdminController::class), $argumen);
    }

    private function pasangLayananPalsu(callable $perilaku): void
    {
        $layanan = new class($perilaku) extends AiAgentService
        {
            public function __construct(private $perilaku) {}

            public function analyzeDenganHasil(Report $report): string
            {
                return ($this->perilaku)($report);
            }
        };
        $this->app->instance(AiAgentService::class, $layanan);
    }

    // --- A-r03: status berubah sesudah hitungan/Gemini != cek awal ---

    public function test_service_status_berubah_di_transaksi_tulis_adalah_dibuang_bukan_status_berubah(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Gemini "dipanggil" (refine jalan) dan di jeda itu admin lain
        // meneruskan laporan — baru ketahuan di transaksi tulis.
        $gemini = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

                return null;
            }
        };
        $this->app->instance(GeminiClient::class, $gemini);

        $this->assertSame(
            AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH,
            app(AiAgentService::class)->analyzeDenganHasil($report)
        );

        // Kontras: status sudah lewat tahap SEBELUM hitungan tetap
        // HASIL_STATUS_BERUBAH (refund sah).
        $this->assertSame(
            AiAgentService::HASIL_STATUS_BERUBAH,
            app(AiAgentService::class)->analyzeDenganHasil($report->fresh())
        );
    }

    public function test_analisis_sesudah_aksi_dibuang_slot_tetap_terbakar_dan_teraudit(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);

        $this->pasangLayananPalsu(fn () => AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH);

        $sisa = null;
        $ref = new ReflectionMethod(AdminController::class, 'jalankanAnalisisSesudahAksi');
        $ref->setAccessible(true);
        $argumen = [$report, 'setujui laporan', &$sisa];
        $hasil = $ref->invokeArgs(app(AdminController::class), $argumen);

        $this->assertSame('keputusan_admin', $hasil);
        // Reservasi (1->2) TIDAK dikembalikan: analisis sudah jalan.
        $this->assertSame(2, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('hasilnya dibuang karena status laporan berubah', $audit->detail);
        $this->assertStringContainsString('slot kuota tetap terhitung', $audit->detail);
    }

    // --- B-r03: refund tidak memotong jendela baru ---

    public function test_refund_dengan_cap_jendela_lama_tidak_memotong_jendela_baru(): void
    {
        $kunci = 'uji-refund-jendela-baru';
        RateLimiter::hit($kunci, 600);
        $kedaluwarsaJendelaHidup = time() + RateLimiter::availableIn($kunci);

        // Refund reservasi jendela SEBELUMNYA (kedaluwarsa 600 detik
        // lebih awal) mendarat di jendela baru: tidak boleh decrement.
        $this->panggilAdmin('kembalikanSlotRateLimiter', [
            $kunci, 600, $kunci.'-kunci', $kedaluwarsaJendelaHidup - 600,
        ]);
        $this->assertSame(1, RateLimiter::attempts($kunci));

        // Refund jendela yang sama tetap bekerja tepat satu slot.
        RateLimiter::hit($kunci, 600);
        $this->panggilAdmin('kembalikanSlotRateLimiter', [
            $kunci, 600, $kunci.'-kunci', $kedaluwarsaJendelaHidup,
        ]);
        $this->assertSame(1, RateLimiter::attempts($kunci));
    }

    public function test_reservasi_kuota_analisis_membawa_cap_kedaluwarsa_jendela(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $reservasi = $this->panggilAdmin('reservasiKuotaAnalisis', [$report]);

        $this->assertSame('tereservasi', $reservasi['jenis']);
        $this->assertGreaterThan(time(), $reservasi['kedaluwarsa_jendela']);
        $this->assertLessThanOrEqual(time() + 600, $reservasi['kedaluwarsa_jendela']);
    }

    // --- B-r04 + C-r13: tombol analisis ulang dari kode hasil ---

    public function test_reanalyze_gagal_sungguhan_lalu_status_final_tidak_refund_dan_teraudit(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);

        // Analisis BENAR-BENAR jalan lalu gagal; sesudahnya admin lain
        // meneruskan laporan. Inferensi lama membaca ini sebagai
        // "tidak pernah jalan" (refund + tanpa audit).
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

            return AiAgentService::HASIL_GAGAL;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('error');
        // Reservasi (1->2) tidak kembali.
        $this->assertSame(2, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('tidak menghasilkan analisis baru dari permintaan ini', $audit->detail);
    }

    public function test_reanalyze_tidak_mengklaim_keberhasilan_analisis_admin_lain(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Permintaan ini gagal, tetapi analisis admin lain menghasilkan
        // versi baru di jeda yang sama: flash/audit tidak boleh
        // mengklaim keberhasilan permintaan ini.
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill([
                'ai_version' => (int) ($r->ai_version ?? 0) + 1,
                'ai_analyzed_at' => now(),
                'ai_mode' => 'aturan',
            ])->save();

            return AiAgentService::HASIL_GAGAL;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('error')
            ->assertSessionMissing('success');
        $this->assertStringContainsString('dari proses lain', (string) session('error'));
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('tidak menghasilkan analisis baru dari permintaan ini', $audit->detail);
        $this->assertStringContainsString('berasal dari proses lain', $audit->detail);
        $this->assertStringNotContainsString('— berhasil', $audit->detail);
    }

    public function test_reanalyze_dibuang_slot_terbakar_audit_dan_flash_jujur(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);

        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

            return AiAgentService::HASIL_DIBUANG_STATUS_BERUBAH;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('error');
        $this->assertStringContainsString('hasilnya dibuang karena status laporan berubah', (string) session('error'));
        $this->assertSame(2, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('hasilnya dibuang', $audit->detail);
    }

    // --- C-r07: konstanta sumber tunggal kuota ---

    public function test_frasa_jendela_kuota_diturunkan_dari_detik_konstanta(): void
    {
        $this->assertSame('10 menit', $this->panggilAdmin('frasaJendelaKuota', [600]));
        $this->assertSame('90 detik', $this->panggilAdmin('frasaJendelaKuota', [90]));
    }

    public function test_blade_dan_flash_kuota_tanpa_hardcode_angka(): void
    {
        foreach ([
            'views/admin/reports/show.blade.php',
            'views/admin/reports/edit.blade.php',
            'views/admin/reports/index.blade.php',
            'views/admin/settings.blade.php',
        ] as $blade) {
            $isi = file_get_contents(resource_path($blade));
            $this->assertStringNotContainsString('5 kali per 10 menit', $isi, $blade);
            $this->assertStringNotContainsString('?? 5000', $isi, $blade);
            $this->assertStringNotContainsString('?? 20', $isi, $blade);
            $this->assertStringNotContainsString('?? 3', $isi, $blade);
            $this->assertStringNotContainsString('?? 60', $isi, $blade);
        }

        $controller = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        // Frasa jendela flash/audit semua dari frasaJendelaKuota().
        $this->assertSame(0, preg_match_all("/' kali per 10 menit|' permintaan per 10 menit/", $controller));
    }

    public function test_render_hint_kuota_analisis_dari_konstanta(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->assertSee('maksimal 5 kali per 10 menit per akun untuk laporan ini');
        $this->get('/admin/laporan/'.$report->id.'/ubah')
            ->assertOk()
            ->assertSee('maksimal 5 kali per 10 menit per akun untuk laporan ini');
        $this->get('/admin/laporan')
            ->assertOk()
            ->assertSee('kuota 20 kali per 10 menit per akun');
        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('maksimal 3 permintaan per 10 menit per akun');
    }

    // --- A-r07 = B-r11: deploy:check driver efektif + rantai ---

    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            'session.connection' => null,
            'cache.default' => 'database',
            'session.block' => 10,
            'queue.default' => 'sync',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    private function jalankanDeployCheck(): array
    {
        $kode = Artisan::call('deploy:check');

        return [$kode, Artisan::output()];
    }

    public function test_deploy_check_persistensi_cache_dari_driver_efektif_bukan_nama_store(): void
    {
        // Store bernama 'database' tetapi berdriver array: dulu hijau.
        $this->setProduksiValid();
        config(['cache.stores.database.driver' => 'array']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("driver efektif: 'array'", $keluaran);

        // Store kustom bernama lain berdriver database: dulu gagal palsu.
        $this->setProduksiValid();
        config([
            'cache.default' => 'persisten',
            'cache.stores.persisten' => ['driver' => 'database', 'connection' => null, 'table' => 'cache'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }

    public function test_deploy_check_rantai_cache_queue_tak_terdefinisi_gagal(): void
    {
        // Anak failover cache salah ketik.
        $this->setProduksiValid();
        config([
            'cache.default' => 'failover',
            'cache.stores.failover' => ['driver' => 'failover', 'stores' => ['database', 'salahketik']],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("store cache 'salahketik' tidak terdefinisi", $keluaran);

        // Failover cache tanpa anak.
        $this->setProduksiValid();
        config([
            'cache.default' => 'failover',
            'cache.stores.failover' => ['driver' => 'failover', 'stores' => []],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('tidak punya anak', $keluaran);

        // Anak failover queue tak terdefinisi.
        $this->setProduksiValid();
        config([
            'queue.default' => 'failover',
            'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['sync', 'salahketik']],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("koneksi queue 'salahketik' tidak terdefinisi", $keluaran);

        // Koneksi queue teratas tak terdefinisi / driver asing.
        $this->setProduksiValid();
        config(['queue.default' => 'tidakada']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("koneksi queue 'tidakada' tidak terdefinisi", $keluaran);
    }

    public function test_deploy_check_rantai_mailer_tak_terdefinisi_dan_transport_asing_gagal(): void
    {
        // Anak failover mailer salah ketik.
        $this->setProduksiValid();
        config([
            'mail.default' => 'failover',
            'mail.mailers.failover.mailers' => ['smtp', 'salahketik'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("anak rantai mailer 'salahketik' tidak terdefinisi", $keluaran);

        // Failover tanpa anak.
        $this->setProduksiValid();
        config([
            'mail.default' => 'failover',
            'mail.mailers.failover.mailers' => [],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('tidak punya mailer anak', $keluaran);

        // Transport asing.
        $this->setProduksiValid();
        config([
            'mail.default' => 'asing',
            'mail.mailers.asing' => ['transport' => 'merpati'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("transport 'merpati' yang tidak dikenal", $keluaran);
    }

    public function test_deploy_check_username_host_smtp_per_definisi_yang_dipakai(): void
    {
        // Username kosong pada definisi kustom yang dipakai, walau
        // mail.mailers.smtp.username terisi: dulu lolos.
        $this->setProduksiValid();
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => 'smtp.gmail.com', 'username' => '', 'password' => 'sandi'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        // Hunt 31 C-r07: pesan menyebut kunci config definisi kustom,
        // bukan mengklaim MAIL_USERNAME untuk definisi selain smtp bawaan.
        $this->assertStringContainsString("Mailer 'gmail' bertransport smtp tapi username-nya kosong (mail.mailers.gmail.username kosong", $keluaran);
        $this->assertStringNotContainsString('MAIL_USERNAME kosong', $keluaran);

        // Host kosong pada definisi yang dipakai.
        $this->setProduksiValid();
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => '', 'username' => 'lampungcare@gmail.com', 'password' => 'sandi'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Mailer 'gmail' bertransport smtp tapi host-nya kosong", $keluaran);

        // Mailer non-SMTP tidak dituntut username SMTP.
        $this->setProduksiValid();
        config([
            'mail.default' => 'sendmail',
            'mail.mailers.smtp.username' => '',
            'mail.mailers.smtp.password' => '',
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }

    public function test_deploy_check_transport_api_tanpa_kredensial_gagal(): void
    {
        // Roundrobin bawaan (ses + postmark) tanpa kredensial.
        $this->setProduksiValid();
        config([
            'mail.default' => 'roundrobin',
            'services.ses.key' => null,
            'services.ses.secret' => null,
            'services.postmark.key' => null,
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bertransport ses tapi kredensialnya kosong', $keluaran);
        $this->assertStringContainsString('bertransport postmark tapi kredensialnya kosong', $keluaran);
    }

    /** Hunt 30 C-r07 (sisa): batas penanda peta + daftar dashboard satu
     * konstanta — API meneruskan batasPenanda, Blade/JS tanpa hardcode. */
    public function test_batas_penanda_peta_dan_dashboard_satu_konstanta(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/peta/markers')
            ->assertOk()
            ->assertJsonPath('batasPenanda', MapController::BATAS_PENANDA_PETA);

        $home = file_get_contents(resource_path('views/home.blade.php'));
        $this->assertStringContainsString('MapController::BATAS_PENANDA_PETA', $home);
        $this->assertStringNotContainsString('500 penanda', $home);

        $js = file_get_contents(public_path('js/preview-map.js'));
        $this->assertStringContainsString('batasPenanda', $js);
        $this->assertStringNotContainsString('dibatasi 500 penanda', $js);
        $this->assertStringNotContainsString('paling banyak 500 penanda', $js);

        $dashboard = file_get_contents(resource_path('views/admin/dashboard.blade.php'));
        $this->assertStringContainsString('$batasDaftarDashboard', $dashboard);
        $this->assertStringNotContainsString('maksimal 10', $dashboard);
        $this->assertSame(10, AdminController::BATAS_DAFTAR_DASHBOARD);
    }
}
