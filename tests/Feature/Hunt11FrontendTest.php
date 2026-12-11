<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hunt putaran 11 — KELOMPOK D (frontend + aset).
 *
 * Yang dites server-side: R11-01 (4 hash CSP baru), R11-03 (file yatim
 * sudah tidak ada), R11-05 (favicon asli + <link rel="icon">), R11-11
 * (login admin dialihkan bila sudah login), R11-21 (tombol "Masuk Admin"
 * di halaman 419). Perubahan CSS murni (R11-04, R11-06, R11-22)
 * diverifikasi lewat grep/bundle rebuild, bukan test — lihat laporan.
 */
class Hunt11FrontendTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|null> */
    private array $envAsli = [];

    protected function setUp(): void
    {
        parent::setUp();

        // AdminSeeder butuh ADMIN_PASSWORD (kata sandi kuat) — pakai
        // dummy yang hanya berlaku di database tes ini.
        $this->envAsli = [
            'env' => $_ENV['ADMIN_PASSWORD'] ?? null,
            'server' => $_SERVER['ADMIN_PASSWORD'] ?? null,
            'getenv' => getenv('ADMIN_PASSWORD'),
        ];
        $_ENV['ADMIN_PASSWORD'] = 'Dummy-Test-1234!';
        $_SERVER['ADMIN_PASSWORD'] = 'Dummy-Test-1234!';
        putenv('ADMIN_PASSWORD=Dummy-Test-1234!');
    }

    protected function tearDown(): void
    {
        if ($this->envAsli !== []) {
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
        }

        parent::tearDown();
    }

    public function test_r11_01_csp_memuat_4_hash_tab_tersembunyi(): void
    {
        $response = $this->get('/masuk');
        $response->assertOk();

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp, 'Header Content-Security-Policy tidak ada.');

        // Hash SHA-256 (base64) dari nilai style persis di Blade —
        // dihitung ulang dari stringnya, bukan disalin dari middleware.
        $nilai = [
            'margin:14px 0 0', // admin/reports/index.blade.php:30
            'display:inline', // admin/reports/index.blade.php:53
            'margin-bottom:18px', // admin/reports/show.blade.php:19
            'display:inline;margin-left:8px', // admin/reports/show.blade.php:21
        ];
        foreach ($nilai as $style) {
            $hash = 'sha256-'.base64_encode(hash('sha256', $style, true));
            $this->assertStringContainsString(
                $hash,
                $csp,
                "Hash CSP untuk style \"{$style}\" tidak ada di header."
            );
        }
    }

    public function test_r11_03_file_yatim_sudah_tidak_ada(): void
    {
        $publik = public_path();

        $this->assertFileDoesNotExist($publik.'/images/media-generation-avatar-gajah-profil-1796523536.json');
        $this->assertFileDoesNotExist($publik.'/images/media-generation-hero-menara-siger-baru-1796429974.json');
        $this->assertFileDoesNotExist($publik.'/css/home.css');
        $this->assertFileDoesNotExist($publik.'/css/pantau.css');
        $this->assertFileDoesNotExist($publik.'/js/pantau.js');
        $this->assertFileDoesNotExist($publik.'/data/lampung-timur-boundary.geojson');
        $this->assertDirectoryDoesNotExist($publik.'/vendor/leaflet');
        $this->assertFileDoesNotExist($publik.'/css/__pycache__/prune-css.cpython-312.pyc');
    }

    public function test_r11_05_favicon_asli_dan_link_icon(): void
    {
        $favicon = public_path('favicon.ico');
        $this->assertFileExists($favicon);
        $this->assertGreaterThan(0, filesize($favicon), 'favicon.ico masih 0 byte.');

        // Layout publik + halaman login admin (standalone) memuat link icon.
        $this->get('/masuk')->assertOk()->assertSee('rel="icon"', false);
        $this->get('/admin/login')->assertOk()->assertSee('rel="icon"', false);
    }

    public function test_r11_11_admin_sudah_login_dialihkan_dari_form_login(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->assertNotNull($admin);

        $this->actingAs($admin, 'admin')
            ->get('/admin/login')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_r11_11_tamu_tetap_melihat_form_login(): void
    {
        // Tamu (belum login) tetap melihat form login seperti biasa.
        $this->get('/admin/login')->assertOk()->assertSee('Masuk Admin');
    }

    public function test_r11_21_halaman_419_punya_tombol_masuk_admin(): void
    {
        // Hunt 23 r05: tombol 419 mengikuti asal form. Render
        // langsung (CSRF mati saat testing) dengan request asal
        // admin vs warga.
        $asalAdmin = \Illuminate\Http\Request::create('/admin/login', 'POST');
        app()->instance('request', $asalAdmin);
        $htmlAdmin = view('errors.419')->render();
        $this->assertStringContainsString('Masuk Admin', $htmlAdmin);
        $this->assertStringContainsString(route('admin.login'), $htmlAdmin);

        $asalWarga = \Illuminate\Http\Request::create('/masuk', 'POST');
        app()->instance('request', $asalWarga);
        $htmlWarga = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Masuk', $htmlWarga);
        $this->assertStringNotContainsString('Masuk Admin', $htmlWarga);
        $this->assertStringNotContainsString('>Laporkan Masalah</a>', $htmlWarga);
        $this->assertStringContainsString('Kembali ke Beranda', $htmlWarga);
    }
}
