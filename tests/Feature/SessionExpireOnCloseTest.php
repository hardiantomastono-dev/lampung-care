<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * S-09 (2026-12-07): sesi berakhir saat browser ditutup.
 *
 * Keputusan implementasi: opsi A — 'expire_on_close' di-hardcode
 * true di config/session.php untuk SEMUA guard, karena Laravel
 * hanya punya satu konfigurasi + satu cookie sesi yang dipakai
 * bersama guard 'web' (warga) dan 'admin'. Opsi B (hanya admin)
 * butuh cookie/penanganan sesi terpisah per guard — ditolak.
 * Login admin memang sudah tanpa remember (OWASP #26) dan login
 * warga juga tanpa remember, jadi tidak ada alur "ingat saya"
 * yang dirusak perubahan ini.
 */
class SessionExpireOnCloseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        // Seeder tidak memberi kata sandi default — setel di sini,
        // khusus tes (pola yang sama dengan AdminAuthTest).
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    public function test_config_expire_on_close_true(): void
    {
        $this->assertTrue(
            config('session.expire_on_close'),
            "config('session.expire_on_close') harus true (S-09) — sesi berakhir saat browser ditutup."
        );
    }

    public function test_login_admin_cookie_sesi_tanpa_expires(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $response = $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => 'admin@lampungcare.local',
            'password' => 'admin123',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]))->assertRedirect('/admin');
        $this->assertAuthenticated('admin');

        // Cookie sesi HARUS cookie sesi browser: tanpa Expires /
        // Max-Age (getExpiresTime() === 0). Bila cookie membawa
        // tanggal kedaluwarsa, browser mempertahankannya sesudah
        // ditutup dan S-09 gagal.
        $namaCookie = config('session.cookie');
        $cookieSesi = null;
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $namaCookie) {
                $cookieSesi = $cookie;
            }
        }
        $this->assertNotNull(
            $cookieSesi,
            "Cookie sesi '{$namaCookie}' tidak ada di respons login admin."
        );
        $this->assertSame(
            0,
            $cookieSesi->getExpiresTime(),
            'Cookie sesi admin harus cookie sesi browser (tanpa Expires) — sesi harus habis saat browser ditutup (S-09).'
        );
    }

    public function test_login_warga_tetap_berfungsi(): void
    {
        // expire_on_close berlaku juga untuk guard warga (opsi A):
        // login warga harus tetap jalan normal selama browser terbuka.
        User::factory()->create([
            'email' => 'warga@example.com',
            'password' => Hash::make('Rahasia123!@#'),
        ]);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect('/');
        $this->assertAuthenticated();
    }
}
