<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Test pengunci ZIP #34 — KELOMPOK E: konfigurasi, deploy, dan
 * permukaan eksternal (B2, OWASP #12/#15/#16/#18/#24/#25/#27/#28,
 * .env.example, composer.json).
 *
 * Catatan: ADMIN_PASSWORD tidak ada di .env workspace VM ini, jadi
 * test yang men-seed AdminSeeder menyetel env itu di dalam test
 * (putenv + $_ENV) dan mengembalikannya sesudahnya — deterministik
 * di mesin mana pun.
 */
class DeploySecurityTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private string $adminPasswordKuat = 'Kuat-Sekali-99!';

    private array $envAsli = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([\Database\Seeders\WilayahSeeder::class, \Database\Seeders\CategorySeeder::class, \Database\Seeders\InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    protected function tearDown(): void
    {
        $this->kembalikanAdminPasswordEnv();

        // H16-r08: pulihkan daftar trusted proxy bawaan bila ada tes
        // yang mempersempitnya (pola DeployCheckTest).
        TrustProxies::at([
            '127.0.0.1',
            '::1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);

        parent::tearDown();
    }

    /** Setel ADMIN_PASSWORD untuk seeder, simpan nilai lama. */
    private function setAdminPasswordEnv(?string $password): void
    {
        $this->envAsli = [
            'env' => $_ENV['ADMIN_PASSWORD'] ?? null,
            'server' => $_SERVER['ADMIN_PASSWORD'] ?? null,
            'getenv' => getenv('ADMIN_PASSWORD'),
        ];

        if ($password === null) {
            unset($_ENV['ADMIN_PASSWORD'], $_SERVER['ADMIN_PASSWORD']);
            putenv('ADMIN_PASSWORD');
        } else {
            $_ENV['ADMIN_PASSWORD'] = $password;
            $_SERVER['ADMIN_PASSWORD'] = $password;
            putenv('ADMIN_PASSWORD='.$password);
        }
    }

    private function kembalikanAdminPasswordEnv(): void
    {
        if ($this->envAsli === []) {
            return;
        }

        if ($this->envAsli['env'] === null) {
            unset($_ENV['ADMIN_PASSWORD']);
        } else {
            $_ENV['ADMIN_PASSWORD'] = $this->envAsli['env'];
        }

        if ($this->envAsli['server'] === null) {
            unset($_SERVER['ADMIN_PASSWORD']);
        } else {
            $_SERVER['ADMIN_PASSWORD'] = $this->envAsli['server'];
        }

        if ($this->envAsli['getenv'] === false) {
            putenv('ADMIN_PASSWORD');
        } else {
            putenv('ADMIN_PASSWORD='.$this->envAsli['getenv']);
        }

        $this->envAsli = [];
    }

    /** Simulasikan APP_ENV=production di dalam test. */
    private function setEnvProduction(): void
    {
        config(['app.env' => 'production']);
        app()->detectEnvironment(fn () => 'production');
    }

    // ------------------------------------------------------------------
    // B2 — trusted proxies: XFF palsu dari IP publik diabaikan
    // ------------------------------------------------------------------

    public function test_xff_palsu_dari_ip_publik_tidak_mereset_throttle(): void
    {
        // Penyerang terhubung langsung (REMOTE_ADDR publik) dan
        // memalsukan XFF tiap request — semua harus masuk SATU bucket
        // (bucket IP publiknya), jadi kiriman ke-6 ke /masuk (throttle
        // 5/menit) kena 429, bukan 302.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
                ->withHeaders(['X-Forwarded-For' => '198.51.100.'.$i])
                ->post('/masuk', ['email' => 'coba@contoh.id', 'password' => 'salah-salah'])
                ->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.6'])
            ->post('/masuk', ['email' => 'coba@contoh.id', 'password' => 'salah-salah'])
            ->assertStatus(429);
    }

    public function test_xff_tetap_dihormati_dari_proxy_lokal(): void
    {
        // Sisi lain B2: request yang datang lewat proxy LOKAL
        // (REMOTE_ADDR 127.0.0.1 — masuk daftar trusted proxies)
        // MEMANG memakai XFF, jadi bucket mengikuti IP di XFF.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
                ->withHeaders(['X-Forwarded-For' => '198.51.100.7'])
                ->post('/masuk', ['email' => 'coba@contoh.id', 'password' => 'salah-salah'])
                ->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.7'])
            ->post('/masuk', ['email' => 'coba@contoh.id', 'password' => 'salah-salah'])
            ->assertStatus(429);

        // IP lain di XFF = bucket lain — tidak ikut kena 429.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.8'])
            ->post('/masuk', ['email' => 'coba@contoh.id', 'password' => 'salah-salah'])
            ->assertStatus(302);
    }

    // ------------------------------------------------------------------
    // #16 — deploy:check menolak APP_DEBUG=true di production
    // ------------------------------------------------------------------

    public function test_deploy_check_gagal_bila_debug_true_di_production(): void
    {
        config(['app.env' => 'production', 'app.debug' => true]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check GAGAL')
            ->assertExitCode(1);
    }

    public function test_deploy_check_lolos_bila_debug_false_di_production(): void
    {
        // Sejak S-20 deploy:check memeriksa lebih dari APP_DEBUG —
        // setel SEMUA pemeriksaan produksi ke nilai yang lolos.
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            // H12-M6 (pilihan C-a): SESSION_DRIVER=database syarat deploy.
            'session.driver' => 'database',
            // H16-M5: CACHE_STORE harus persisten antar-request +
            // SESSION_BLOCK tidak boleh 0 di produksi.
            'cache.default' => 'database',
            'session.block' => 10,
            // H13-M20: mailer harus smtp + MAIL_PASSWORD terisi.
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        // H16-r08: daftar bawaan bootstrap/app.php memakai rentang
        // privat PENUH — sejak H16-r08 itu MENGGAGALKAN deploy
        // produksi, jadi konfigurasi "valid" di sini memakai daftar
        // yang sudah dipersempit (IP proxy contoh, pola
        // DeployCheckTest::setProduksiValid).
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    public function test_deploy_check_lolos_debug_true_di_luar_production(): void
    {
        config(['app.env' => 'local', 'app.debug' => true]);

        $this->artisan('deploy:check')->assertExitCode(0);
    }

    // ------------------------------------------------------------------
    // #18 — paksa HTTPS hanya di production
    // ------------------------------------------------------------------

    public function test_http_dialihkan_ke_https_di_production(): void
    {
        $this->setEnvProduction();

        $response = $this->get('/');

        $response->assertStatus(301);
        // Host dipertahankan dari request (127.0.0.1:8000 di test,
        // domain produksi di server) — yang dikunci di sini adalah
        // skemanya berubah ke https.
        $this->assertStringStartsWith('https://', $response->headers->get('Location'));
        $this->assertStringNotContainsString('http://', $response->headers->get('Location'));
    }

    public function test_http_tidak_dialihkan_di_testing(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')->assertOk();
    }

    // ------------------------------------------------------------------
    // #28 — CSP global: 404 dan /up ikut membawa header CSP
    // ------------------------------------------------------------------

    public function test_header_csp_ada_di_halaman_404(): void
    {
        $response = $this->get('/route-yang-tidak-ada-xyz');

        $response->assertNotFound();
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
    }

    public function test_header_csp_ada_di_up(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
    }

    // ------------------------------------------------------------------
    // #12 — AdminSeeder menolak kata sandi lemah
    // ------------------------------------------------------------------

    public function test_admin_seeder_menolak_kata_sandi_lemah(): void
    {
        $this->setAdminPasswordEnv('123');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/terlalu lemah/');

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_menerima_kata_sandi_kuat(): void
    {
        $this->setAdminPasswordEnv($this->adminPasswordKuat);

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->assertNotNull($admin);
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
        $this->assertTrue($admin->isAdmin());
    }

    public function test_admin_seeder_tetap_gagal_bila_password_kosong(): void
    {
        $this->setAdminPasswordEnv('');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/ADMIN_PASSWORD kosong/');

        $this->seed(AdminSeeder::class);
    }

    // ------------------------------------------------------------------
    // #15 — DatabaseSeeder tidak lagi membawa data demo
    // ------------------------------------------------------------------

    public function test_database_seeder_tidak_membuat_data_demo(): void
    {
        $this->setAdminPasswordEnv($this->adminPasswordKuat);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Report::where('is_demo', true)->count());
        $this->assertSame(0, Story::where('is_demo', true)->count());
        // Seeder non-demo tetap jalan (admin ikut ter-seed).
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    // ------------------------------------------------------------------
    // #24 — tautan wa.me memakai rel noreferrer
    // ------------------------------------------------------------------

    public function test_tautan_wa_me_admin_memakai_rel_noreferrer(): void
    {
        $this->setAdminPasswordEnv($this->adminPasswordKuat);
        $this->seed(AdminSeeder::class);
        $admin = User::where('email', 'admin@lampungcare.local')->first();

        $report = $this->createReport(['reporter_wa' => '081234567890']);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('rel="noopener noreferrer"', false);
    }

    // ------------------------------------------------------------------
    // #25 — kode lacak tidak ada di judul halaman lacak
    // ------------------------------------------------------------------

    public function test_judul_halaman_lacak_tanpa_kode(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        $response = $this->get('/lacak/'.$report->tracking_code);

        $response->assertOk();
        $response->assertSee('<title>Status Laporan — Lampung Care</title>', false);
        $response->assertDontSee('<title>Laporan '.$report->tracking_code, false);
        // Kode tetap tampil di ISI halaman (by design — warga butuh
        // melihat kode yang sedang dilacaknya).
        $response->assertSee($report->tracking_code);
    }

    // ------------------------------------------------------------------
    // #27 — security.txt tersedia
    // ------------------------------------------------------------------

    public function test_security_txt_ada_dan_memuat_kontak(): void
    {
        $path = public_path('.well-known/security.txt');

        $this->assertFileExists($path);
        $isi = file_get_contents($path);
        // H16-r10: baris Contact DIHAPUS — admin@lampungcare.local
        // bukan mailbox yang termonitor; peneliti keamanan tidak
        // boleh diarahkan ke alamat yang tidak pernah dibaca.
        $this->assertStringNotContainsString('Contact: mailto:admin@lampungcare.local', $isi);
        $this->assertStringContainsString('Expires:', $isi);
        // Tanpa data pribadi user — hanya alamat peran proyek.
        $this->assertStringNotContainsString('ihsan', strtolower($isi));
    }

    // ------------------------------------------------------------------
    // #16/#15 — .env.example mencerminkan produksi
    // ------------------------------------------------------------------

    public function test_env_example_mencerminkan_produksi(): void
    {
        $isi = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('APP_ENV=production', $isi);
        $this->assertStringContainsString('APP_DEBUG=false', $isi);
        $this->assertStringContainsString('LOG_CHANNEL=daily', $isi);
        $this->assertStringContainsString('LOG_LEVEL=warning', $isi);
        $this->assertStringNotContainsString('APP_ENV=local', $isi);
    }

    // ------------------------------------------------------------------
    // #23/#14/#7 — composer.json: tinker di require-dev, ext-exif,
    // skrip release-audit
    // ------------------------------------------------------------------

    public function test_composer_json_tinker_dev_exif_dan_audit(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);

        $this->assertArrayNotHasKey('laravel/tinker', $composer['require']);
        $this->assertArrayHasKey('laravel/tinker', $composer['require-dev']);
        $this->assertArrayHasKey('ext-exif', $composer['require']);
        $this->assertArrayHasKey('release-audit', $composer['scripts']);
    }
}
