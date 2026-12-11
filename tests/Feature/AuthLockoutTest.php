<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Lockout login warga progresif per (email, IP) (OWASP #6, ZIP #34)
 * + pencatatan login gagal (OWASP #10).
 *
 * - 15 gagal untuk satu pasangan (email, IP) dalam 1 jam mengunci
 *   pasangan itu 15 menit; penguncian ulang dalam 24 jam menaikkan
 *   durasinya jadi 30 menit, lalu 60 menit;
 * - lockout penyerang dari satu IP TIDAK mengunci pemilik sah yang
 *   masuk dari IP lain;
 * - gagal CAPTCHA tidak mengisi penghitung lockout (CAPTCHA diperiksa
 *   SEBELUM lockout dihitung);
 * - login gagal + lockout tercapai dicatat di log TANPA kata sandi.
 */
class AuthLockoutTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const SANDI = 'Rahasia123!@#';

    private const IP = '127.0.0.1';

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create([
            'email' => self::EMAIL,
            'password' => Hash::make(self::SANDI),
        ]);
    }

    private function kunciPercobaan(): string
    {
        return 'masuk:'.self::EMAIL.':'.self::IP;
    }

    private function kunciTerkunci(): string
    {
        return $this->kunciPercobaan().':kunci';
    }

    /** Isi bucket lockout langsung lewat RateLimiter (pola yang sama dengan test lockout OTP). */
    private function isiBucket(int $jumlah): void
    {
        for ($i = 0; $i < $jumlah; $i++) {
            RateLimiter::hit($this->kunciPercobaan(), 3600);
        }
    }

    private function loginGagal(string $ip = self::IP, string $password = 'salah-salah')
    {
        \Illuminate\Support\Facades\Mail::fake();

        return $this->selesaikanBilaKodeMasuk($this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/masuk', [
                'email' => self::EMAIL,
                'password' => $password,
                'captcha' => $this->captchaJawaban('/masuk'),
            ]));
    }

    public function test_lockout_setelah_15_gagal_dari_ip_yang_sama(): void
    {
        $this->isiBucket(14);

        // Percobaan gagal ke-15 mengenakan lockout — responsnya masih
        // pesan kredensial generik; lockout terlihat di percobaan
        // berikutnya.
        $this->loginGagal()->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertTrue(RateLimiter::tooManyAttempts($this->kunciTerkunci(), 1));
        $this->assertEqualsWithDelta(900, RateLimiter::availableIn($this->kunciTerkunci()), 5);

        // Bahkan kata sandi BENAR ditolak dengan pesan lockout.
        $this->loginGagal(password: self::SANDI)
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertGuest();
    }

    public function test_lockout_progresif_menaik_15_lalu_30_lalu_60_menit(): void
    {
        // Penguncian ke-1: 15 menit.
        $this->isiBucket(14);
        $this->loginGagal()->assertSessionHasErrors('email');
        $this->assertEqualsWithDelta(900, RateLimiter::availableIn($this->kunciTerkunci()), 5);

        // Lewati 16 menit → kunci kedaluwarsa; isi lagi, kunci ke-2: 30 menit.
        $this->travel(16)->minutes();
        $this->isiBucket(14);
        $this->loginGagal()->assertSessionHasErrors('email');
        $this->assertEqualsWithDelta(1800, RateLimiter::availableIn($this->kunciTerkunci()), 5);

        // Lewati 31 menit → kunci ke-3: 60 menit.
        $this->travel(31)->minutes();
        $this->isiBucket(14);
        $this->loginGagal()->assertSessionHasErrors('email');
        $this->assertEqualsWithDelta(3600, RateLimiter::availableIn($this->kunciTerkunci()), 5);
    }

    public function test_lockout_tidak_mengunci_pemilik_dari_ip_lain(): void
    {
        $this->isiBucket(14);
        $this->loginGagal()->assertSessionHasErrors('email');

        // Pemilik sah dari IP lain tetap bisa masuk dengan kata sandi benar.
        $this->loginGagal('203.0.113.55', self::SANDI)->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_gagal_captcha_tidak_mengisi_penghitung_lockout(): void
    {
        // 15 kali captcha-salah — tiap percobaan dari IP berbeda
        // supaya throttle route per IP (5/menit) tidak ikut campur.
        for ($i = 1; $i <= 15; $i++) {
            $jawabanBenar = (int) $this->captchaJawaban('/masuk');
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])
                ->post('/masuk', [
                    'email' => self::EMAIL,
                    'password' => 'salah-salah',
                    'captcha' => (string) ($jawabanBenar + 1),
                ])->assertSessionHasErrors('captcha');
        }

        // Sesudah 15 kali captcha-salah, login benar tetap bisa.
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => self::EMAIL,
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_login_gagal_dicatat_di_log_tanpa_kata_sandi(): void
    {
        Log::spy();

        $this->loginGagal()->assertSessionHasErrors('email');

        Log::shouldHaveReceived('warning')->with(
            'Login warga gagal',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['guard'] === 'web' && $ctx['ip'] === self::IP && ! array_key_exists('password', $ctx))
        );
    }

    public function test_lockout_tercapai_dicatat_di_log(): void
    {
        Log::spy();

        $this->isiBucket(14);
        $this->loginGagal();

        Log::shouldHaveReceived('warning')->with(
            'Login warga ditolak: lockout tercapai',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['guard'] === 'web')
        );
    }
}
