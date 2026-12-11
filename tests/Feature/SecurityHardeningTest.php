<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupportService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Hardening Tahap 2 — test pengunci untuk celah yang ditemukan pada audit
 * keamanan 2026-12-05 dan diperbaiki sesudahnya. Setiap test di sini
 * GAGAL sebelum perbaikannya dan LOLOS sesudahnya:
 * - lockout login admin per (email, IP) + backoff progresif
 *   (AdminAuthController, OWASP #6 ZIP #34),
 * - cookie sesi Secure mengikuti APP_URL https (config/session.php),
 * - enkripsi isi sesi default aktif (config/session.php),
 * - cookie dukungan mewarisi Secure dari sesi (SupportService + CookieJar),
 * - throttle endpoint API publik (routes/web.php).
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    // ------------------------------------------------------------------
    // Lockout login admin per (email, IP) + backoff progresif
    // (OWASP #6, ZIP #34): 15 gagal -> kunci 15 menit, penguncian
    // ulang -> 30 menit, lalu 60 menit. Dulu lockout datar 10 gagal /
    // 15 menit PER EMAIL SAJA — penyerang dari satu IP bisa mengunci
    // pemilik sah dari IP lain. Kunci baru: 'admin-login:{email}:{ip}'.
    // ------------------------------------------------------------------

    /**
     * Throttle middleware (5/menit per IP) memblokir IP yang sama lebih
     * dulu, jadi bucket lockout diisi langsung lewat RateLimiter (pola
     * yang sama dengan test lockout OTP) — HTTP hanya untuk percobaan
     * yang memicu lockout dan percobaan yang membuktikan lockout-nya.
     */
    private function isiBucketLockoutAdmin(string $email, string $ip, int $jumlah): void
    {
        for ($i = 0; $i < $jumlah; $i++) {
            RateLimiter::hit('admin-login:'.$email.':'.$ip, 3600);
        }
    }

    /**
     * Satu percobaan login admin dari IP tertentu (dipakai juga untuk
     * membuktikan lockout TIDAK mengunci IP lain).
     */
    private function loginDariIp(string $ip, string $email, string $password)
    {
        // CAPTCHA admin (kunci 'admin-masuk', 2026-12-06): tiap POST
        // butuh jawaban soal baru (sekali pakai) — GET /admin/login
        // menyiapkan soalnya. Tanpa captcha, yang gagal adalah captcha
        // dan penghitung lockout tidak bertambah.
        \Illuminate\Support\Facades\Mail::fake();

        return $this->selesaikanBilaKodeMasuk($this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/admin/login', ['email' => $email, 'password' => $password, 'captcha' => $this->captchaJawaban('/admin/login')]));
    }

    public function test_lockout_login_admin_setelah_15_gagal_dari_ip_yang_sama(): void
    {
        // 14 kegagalan sudah tercatat untuk pasangan ini; percobaan
        // gagal ke-15 mengenakan lockout (responsnya masih pesan
        // kredensial generik — lockout terlihat di percobaan berikut).
        $this->isiBucketLockoutAdmin('admin@lampungcare.local', '127.0.0.1', 14);
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'salah-salah')
            ->assertSessionHasErrors('email');

        $this->assertTrue(RateLimiter::tooManyAttempts('admin-login:admin@lampungcare.local:127.0.0.1:kunci', 1));
        // Penguncian pertama: 15 menit.
        $this->assertEqualsWithDelta(900, RateLimiter::availableIn('admin-login:admin@lampungcare.local:127.0.0.1:kunci'), 5);

        // Percobaan berikutnya — bahkan dengan kata sandi BENAR — tetap
        // ditolak dengan pesan lockout, bukan masuk dasbor.
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'admin123')
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertGuest();
    }

    public function test_lockout_login_admin_tidak_mengunci_ip_lain(): void
    {
        // Kunci pasangan (email, IP 127.0.0.1) sampai lockout.
        $this->isiBucketLockoutAdmin('admin@lampungcare.local', '127.0.0.1', 14);
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'salah-salah')
            ->assertSessionHasErrors('email');

        // Pemilik sah dari IP lain tetap bisa masuk (OWASP #6).
        $this->loginDariIp('203.0.113.99', 'admin@lampungcare.local', 'admin123')
            ->assertRedirect('/admin');
        $this->assertAuthenticated('admin');
    }

    public function test_lockout_login_admin_hanya_mengunci_email_itu(): void
    {
        // Admin kedua HARUS ber-role admin: login admin menolak akun
        // warga (cek role A18) — tanpa role, loginnya gagal dengan pesan
        // "Email atau kata sandi salah" dan test ini menguji hal yang
        // salah. Role sengaja tidak ada di $fillable, jadi ditulis
        // lewat assignment langsung (jalur tepercaya).
        $admin2 = User::factory()->create([
            'email' => 'admin2@lampungcare.local',
            'password' => Hash::make('rahasia456'),
        ]);
        $admin2->role = 'admin';
        $admin2->save();

        $this->isiBucketLockoutAdmin('admin@lampungcare.local', '127.0.0.1', 14);
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'salah-salah');

        // Email lain tidak ikut terkunci: login normal tetap bisa.
        $this->loginDariIp('203.0.113.99', 'admin2@lampungcare.local', 'rahasia456')
            ->assertRedirect('/admin');
        // Login admin memakai guard 'admin' — assertAuthenticatedAs
        // tanpa guard memeriksa guard 'web'.
        $this->assertAuthenticatedAs(User::where('email', 'admin2@lampungcare.local')->first(), 'admin');
    }

    public function test_lockout_login_admin_kedaluwarsa_setelah_15_menit(): void
    {
        $this->isiBucketLockoutAdmin('admin@lampungcare.local', '127.0.0.1', 14);
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'salah-salah');

        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'admin123')
            ->assertSessionHasErrors('email');

        $this->travel(16)->minutes();

        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'admin123')
            ->assertRedirect('/admin');
        $this->assertAuthenticated('admin');
    }

    public function test_lockout_juga_menghitung_email_tidak_terdaftar_tanpa_membedakan_pesan(): void
    {
        // Lockout berlaku juga untuk email yang tidak terdaftar, supaya
        // pesan lockout tidak bisa dipakai membedakan email ada/tidak.
        $this->isiBucketLockoutAdmin('tidakada@lampungcare.local', '127.0.0.1', 14);
        $this->loginDariIp('127.0.0.1', 'tidakada@lampungcare.local', 'salah-salah')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);

        $this->loginDariIp('127.0.0.1', 'tidakada@lampungcare.local', 'salah-salah')
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
    }

    public function test_login_benar_membersihkan_penghitung_lockout(): void
    {
        $this->isiBucketLockoutAdmin('admin@lampungcare.local', '127.0.0.1', 14);

        // Login benar pada percobaan ke-15 (masih di bawah ambang
        // lockout) berhasil dan membersihkan penghitung.
        $this->loginDariIp('127.0.0.1', 'admin@lampungcare.local', 'admin123')
            ->assertRedirect('/admin');
        $this->assertAuthenticated('admin');

        $this->assertFalse(
            RateLimiter::tooManyAttempts('admin-login:admin@lampungcare.local:127.0.0.1', 15)
        );
    }

    // ------------------------------------------------------------------
    // Cookie sesi: Secure + enkripsi (config/session.php)
    // ------------------------------------------------------------------

    /**
     * Evaluasi ulang file config/session.php dengan variabel env yang
     * diubah — membuktikan logika default-nya, bukan nilai config yang
     * sudah ter-resolve saat boot. Nilai env dikembalikan sesudahnya
     * supaya tidak bocor ke test lain.
     */
    private function evaluasiSessionConfig(array $set, array $unset): array
    {
        $asli = [];

        foreach (array_merge(array_keys($set), $unset) as $key) {
            $asli[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }

        try {
            foreach ($unset as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            }

            foreach ($set as $key => $value) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv($key.'='.$value);
            }

            return require config_path('session.php');
        } finally {
            foreach ($asli as $key => $nilai) {
                if ($nilai['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $nilai['env'];
                }

                if ($nilai['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $nilai['server'];
                }

                if ($nilai['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$nilai['getenv']);
                }
            }
        }
    }

    public function test_session_cookie_secure_mengikuti_app_url_https(): void
    {
        // Deploy https tanpa SESSION_SECURE_COOKIE eksplisit: Secure aktif.
        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'https://lampungcare.example'],
            ['SESSION_SECURE_COOKIE']
        );
        $this->assertTrue($config['secure']);

        // Dev lokal http: Secure mati (login tetap jalan di http lokal).
        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'http://127.0.0.1:8000'],
            ['SESSION_SECURE_COOKIE']
        );
        $this->assertFalse($config['secure']);

        // Nilai eksplisit selalu menang atas default APP_URL.
        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'http://127.0.0.1:8000', 'SESSION_SECURE_COOKIE' => 'true'],
            []
        );
        $this->assertTrue($config['secure']);

        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'https://lampungcare.example', 'SESSION_SECURE_COOKIE' => 'false'],
            []
        );
        $this->assertFalse($config['secure']);
    }

    public function test_session_encrypt_default_aktif_bila_env_tidak_disetel(): void
    {
        $config = $this->evaluasiSessionConfig([], ['SESSION_ENCRYPT']);
        $this->assertTrue($config['encrypt']);

        $config = $this->evaluasiSessionConfig(['SESSION_ENCRYPT' => 'false'], []);
        $this->assertFalse($config['encrypt']);
    }

    public function test_session_cookie_http_only_dan_same_site_lax(): void
    {
        $config = $this->evaluasiSessionConfig([], []);
        $this->assertTrue($config['http_only']);
        $this->assertSame('lax', $config['same_site']);
    }

    // ------------------------------------------------------------------
    // Cookie dukungan mewarisi Secure dari sesi
    // ------------------------------------------------------------------

    public function test_support_cookie_secure_mengikuti_config_session_secure(): void
    {
        $service = new SupportService();

        config()->set('session.secure', true);
        // CookieJar adalah singleton + facade menyimpan instance yang
        // sudah di-resolve: keduanya harus dibersihkan supaya CookieJar
        // dibangun ulang dengan config yang baru.
        app()->forgetInstance('cookie');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('cookie');
        $this->assertTrue($service->supportCookie(str_repeat('a', 64))->isSecure());

        config()->set('session.secure', false);
        app()->forgetInstance('cookie');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('cookie');
        $this->assertFalse($service->supportCookie(str_repeat('a', 64))->isSecure());
    }

    // ------------------------------------------------------------------
    // Throttle endpoint API publik
    // ------------------------------------------------------------------

    public function test_api_publik_punya_throttle_terpasang(): void
    {
        // H11-07: throttle kini memakai prefix unik per route
        // (mis. throttle:120,1,api-peta) — cek awalan saja.
        $markers = Route::getRoutes()->getByName('api.map.markers');
        $this->assertNotNull($markers);
        $this->assertTrue(
            collect($markers->gatherMiddleware())->contains(fn ($m) => str_starts_with((string) $m, 'throttle:120,1'))
        );

        $desa = Route::getRoutes()->getByName('api.villages');
        $this->assertNotNull($desa);
        $this->assertTrue(
            collect($desa->gatherMiddleware())->contains(fn ($m) => str_starts_with((string) $m, 'throttle:60,1'))
        );
    }

    public function test_api_desa_dibatasi_60_per_menit_lalu_429(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->seed([\Database\Seeders\WilayahSeeder::class]);

        for ($i = 0; $i < 60; $i++) {
            $this->get('/api/desa/1')->assertOk();
        }

        $this->get('/api/desa/1')->assertStatus(429);
    }

    /** CSP — setiap respons membawa header Content-Security-Policy (XSS). */
    public function test_setiap_respons_membawa_header_csp(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->get('/');

        $response->assertOk();
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        // Font SELF-HOSTED (temuan keamanan 2026-12-07): font-src
        // hanya 'self' — Google Fonts DIHAPUS dari CSP dan dari
        // markup (tidak ada lagi ketergantungan pihak ketiga).
        $this->assertStringContainsString("font-src 'self'", $csp);
        $this->assertStringNotContainsString('fonts.googleapis.com', $csp);
        $this->assertStringNotContainsString('fonts.gstatic.com', $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
    }

    /** Font self-hosted: halaman publik tidak lagi memuat Google Fonts. */
    public function test_halaman_publik_tanpa_google_fonts(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);
        $this->assertStringNotContainsString('fonts.gstatic.com', $html);

        // File woff2 self-hosted ada + @font-face di bundle publik.
        foreach (['playfair-display.woff2', 'playfair-display-600-italic.woff2', 'poppins-400.woff2', 'poppins-800.woff2'] as $font) {
            $this->assertFileExists(public_path('fonts/'.$font));
        }

        $css = file_get_contents(public_path('css/public.css'));
        $this->assertStringContainsString("font-family: 'Playfair Display'", $css);
        $this->assertStringContainsString("font-family: 'Poppins'", $css);
        $this->assertStringContainsString('url("../fonts/playfair-display.woff2")', $css);
    }
}
