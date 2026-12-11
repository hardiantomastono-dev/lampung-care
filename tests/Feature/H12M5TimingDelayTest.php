<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Penundaan tetap anti-oracle-timing (H12-M5, keputusan user 7 Des
 * 2026 pilihan A): jalur cepat (OTP tidak-cocok, daftar email sudah
 * terdaftar) diberi jeda tetap supaya waktu responsnya sama dengan
 * jalur SMTP — penyerang tidak bisa menebak email terdaftar dari
 * cepat/lambatnya.
 *
 * Tes ini SENGAJA tidak meng-assert angka milidetik yang ketat:
 * hanya batas BAWAH longgar (elapsed >= delay − toleransi) —
 * usleep() menjamin jeda minimal, jadi batas bawah deterministik;
 * batas atas TIDAK di-assert karena runner yang lambat bisa
 * melampauinya.
 */
class H12M5TimingDelayTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const WA = '081234567890';

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create([
            'email' => self::EMAIL,
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = self::WA;
        $user->save();
    }

    public function test_jalur_otp_tidak_cocok_menunggu_jeda_tetap(): void
    {
        // Delay kecil supaya tes cepat, tapi cukup besar untuk diukur.
        config(['otp.timing_delay_ms' => 400]);

        $mulai = microtime(true);

        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => self::EMAIL,
            'whatsapp' => '089999999999',
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        // Batas bawah longgar: 400 ms diminta, toleransi 50 ms untuk
        // granularitas timer — usleep tidak pernah lebih cepat.
        $this->assertGreaterThanOrEqual(0.35, microtime(true) - $mulai);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    public function test_jalur_daftar_email_sudah_terdaftar_menunggu_jeda_tetap(): void
    {
        config(['otp.timing_delay_ms' => 400]);

        $mulai = microtime(true);

        $this->post('/daftar', [
            'name' => 'Warga Lama',
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');

        $this->assertGreaterThanOrEqual(0.35, microtime(true) - $mulai);
        $this->assertSame(1, User::where('email', self::EMAIL)->count());
    }

    public function test_nilai_bawaan_delay_2500_ms(): void
    {
        // Konfigurasi bawaan (tanpa env) = 2500 ms — tengah kisaran
        // round-trip SMTP Gmail (1–3 detik). Naik dari 2000 ms di
        // H13-M2 (lantai pad kedua cabang).
        $this->assertSame(2500, config('otp.timing_delay_ms'));
    }
}
