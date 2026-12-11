<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Mail\ResetPasswordOtp;
use App\Models\EmailVerificationCode;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\OtpSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Verifikasi email registrasi dengan KODE 6 DIGIT (ZIP #84,
 * keputusan user 8 Des 2026 — menggantikan tautan verifikasi
 * bertanda-tangan).
 *
 * - Daftar mengirim kode 6 digit (bukan tautan); kode benar
 *   mengaktifkan akun (email_verified_at terisi) dan login bisa;
 * - kode salah gagal, kode kedaluwarsa ditolak, 5 tebakan salah
 *   membuat kode hangus (minta kode baru);
 * - kirim-ulang kena throttle 6/menit;
 * - SINGLE-PURPOSE: kode verifikasi (tabel
 *   email_verification_codes) TIDAK BISA dipakai untuk reset kata
 *   sandi (tabel password_reset_otps), dan sebaliknya.
 */
class Hunt17VerifikasiKode6DigitTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'baru@example.com';

    private const WA = '081234567890';

    private const SANDI = 'Rahasia123!@#';

    protected function setUp(): void
    {
        parent::setUp();

        // Pad kecil supaya tes cepat (lantai pad-nya sendiri sudah
        // dikunci Hunt17VerifikasiEmailDecoyTest).
        config(['otp.timing_delay_ms' => 100]);
    }

    private function daftarPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Warga Baru',
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ], $overrides);
    }

    private function masukPayload(string $email = self::EMAIL, string $sandi = self::SANDI): array
    {
        return [
            'email' => $email,
            'password' => $sandi,
            'captcha' => $this->captchaJawaban('/masuk'),
        ];
    }

    /** Buat kode verifikasi langsung di DB dengan nilai yang diketahui. */
    private function buatKodeVerifikasi(string $email, string $kode = '123456', ?\DateTimeInterface $kedaluwarsa = null): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make($kode),
            'expires_at' => $kedaluwarsa ?? now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    /** Daftar lewat form lalu ambil kode polos dari mail yang terkirim. */
    private function daftarDanAmbilKode(): string
    {
        Mail::fake();

        $this->post('/daftar', $this->daftarPayload())->assertRedirectContains('/email/verifikasi');

        $kode = null;
        Mail::assertSent(EmailVerificationCodeMail::class, function ($mail) use (&$kode) {
            $kode = $mail->kode;

            return $mail->hasTo(self::EMAIL);
        });

        $this->assertNotNull($kode, 'Mail kode verifikasi tidak terkirim saat daftar.');

        return $kode;
    }

    public function test_daftar_mengirim_kode_6_digit_bukan_tautan(): void
    {
        $kode = $this->daftarDanAmbilKode();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $kode);

        $user = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertGuest();

        // Hanya HASH yang tersimpan — kode polos cocok dengan hash-nya.
        $baris = EmailVerificationCode::where('email', self::EMAIL)->firstOrFail();
        $this->assertTrue(Hash::check($kode, $baris->code_hash));
        $this->assertSame(0, $baris->attempts);
        $this->assertNull($baris->used_at);
        $this->assertTrue($baris->expires_at->isFuture());

        // Tidak ada baris di tabel OTP reset — kode verifikasi tidak
        // pernah masuk tabel reset kata sandi.
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);

        // Tautan verifikasi lama sudah tidak ada lagi.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('verification.verify'));
    }

    public function test_kode_salah_gagal_dan_menambah_percobaan(): void
    {
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '654321'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNull(User::where('email', self::EMAIL)->firstOrFail()->email_verified_at);
        $this->assertSame(1, EmailVerificationCode::where('email', self::EMAIL)->firstOrFail()->attempts);
    }

    public function test_kode_benar_mengaktifkan_akun(): void
    {
        $user = User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertRedirect('/masuk')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi. Silakan masuk.');

        $this->assertNotNull($user->fresh()->email_verified_at);
        // Kode sekali pakai: tidak ada lagi kode untuk email ini.
        $this->assertDatabaseMissing('email_verification_codes', ['email' => self::EMAIL]);
    }

    public function test_kode_benar_saat_login_mendarat_di_riwayat(): void
    {
        $user = User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        $this->actingAs($user)->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertRedirect('/')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi.');

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_daftar_lalu_verifikasi_lalu_login_berhasil(): void
    {
        $kode = $this->daftarDanAmbilKode();

        // Sebelum verifikasi, login diblokir.
        $this->post('/masuk', $this->masukPayload())
            ->assertSessionHasErrors(['email' => 'Akun Anda belum aktif — silakan verifikasi alamat email Anda terlebih dahulu. Buka halaman verifikasi email (/email/verifikasi), masukkan kode 6 digit dari inbox Anda, atau minta kode baru lewat formulir kirim ulang di halaman itu.']);
        $this->assertGuest();

        // Sesudah kode benar, login berhasil.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => $kode])
            ->assertRedirect('/masuk');

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', $this->masukPayload()))
            ->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_kode_kedaluwarsa_ditolak(): void
    {
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456', now()->subMinute());

        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNull(User::where('email', self::EMAIL)->firstOrFail()->email_verified_at);
    }

    public function test_kirim_ulang_tamu_di_throttle_6_per_menit(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tidak-ada@example.com'])
                ->assertRedirectContains('/email/verifikasi');
        }

        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tidak-ada@example.com'])
            ->assertStatus(429);
    }

    public function test_kirim_ulang_tamu_mengirim_kode_baru(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '111111');

        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        // Kode lama diganti kode baru (satu kode aktif per email).
        $this->assertSame(1, EmailVerificationCode::where('email', self::EMAIL)->count());
        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo(self::EMAIL));

        // Kode lama tidak lagi berlaku.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '111111'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_lima_kode_salah_membuat_kode_hangus(): void
    {
        User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        for ($i = 0; $i < 4; $i++) {
            $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '654321'])
                ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
        }

        // Tebakan salah ke-5: kode hangus. H18-r07: pesannya
        // DISAMAKAN dengan pesan generik (bedakan hanya di log) —
        // pesan berbeda tepat di tebakan ke-5 membocorkan keberadaan
        // kode aktif.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '654321'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNotNull(EmailVerificationCode::where('email', self::EMAIL)->firstOrFail()->used_at);

        // Kode benar pun kini ditolak — warga harus minta kode baru.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
    }

    public function test_kode_verifikasi_tidak_bisa_dipakai_untuk_reset_kata_sandi(): void
    {
        $this->app->bind(OtpSender::class, Kode6DigitFakeOtpSender::class);

        $user = User::factory()->create(['email' => self::EMAIL, 'password' => Hash::make(self::SANDI)]);
        $user->whatsapp = self::WA;
        $user->save();

        // Kode verifikasi registrasi yang sah untuk email ini.
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        // Minta OTP reset (kode reset yang asli, berbeda).
        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'));

        $this->assertNotSame('123456', Kode6DigitFakeOtpSender::$lastOtp);

        // Masukkan KODE VERIFIKASI sebagai OTP reset → ditolak.
        $this->post('/lupa-kata-sandi', [
            'otp' => '123456',
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);

        // Kata sandi tidak berubah.
        $this->assertTrue(Hash::check(self::SANDI, $user->fresh()->password));
    }

    public function test_kode_reset_tidak_bisa_dipakai_untuk_verifikasi_email(): void
    {
        $this->app->bind(OtpSender::class, Kode6DigitFakeOtpSender::class);

        $user = User::factory()->unverified()->create(['email' => self::EMAIL, 'password' => Hash::make(self::SANDI)]);
        $user->whatsapp = self::WA;
        $user->save();

        // Minta OTP reset (kode reset yang asli).
        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'));

        $kodeReset = Kode6DigitFakeOtpSender::$lastOtp;
        $this->assertNotNull($kodeReset);
        $this->assertDatabaseHas('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('email_verification_codes', ['email' => self::EMAIL]);

        // Masukkan KODE RESET sebagai kode verifikasi → ditolak.
        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => $kodeReset])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_halaman_verifikasi_bisa_dibuka_tamu_dan_menampilkan_form_kode(): void
    {
        $this->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Verifikasi Email')
            ->assertSee('Kode Verifikasi')
            ->assertSee(route('verification.code.submit'), false);

        // Yang sudah terverifikasi diarahkan ke Riwayat Saya.
        $verified = User::factory()->create(['email' => 'sudah@example.com']);
        $this->actingAs($verified)->get('/email/verifikasi')->assertRedirect('/');
    }
}

/** Pengirim OTP palsu untuk tes ini (selalu berhasil, OTP bisa dibaca). */
class Kode6DigitFakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        self::$lastOtp = $otp;

        return true;
    }
}
