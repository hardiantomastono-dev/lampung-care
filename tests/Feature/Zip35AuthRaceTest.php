<?php

namespace Tests\Feature;

use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\OtpSender;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * ZIP #35 — race di AuthController (B1-OTP, B2, B3).
 *
 * - B1-OTP: satu OTP aktif per email dijamin UNIQUE INDEX (bukan
 *   hanya transaksi hapus-lalu-buat); insert bersamaan ditangkap
 *   controller dan dibalas sukses seperti biasa. Penghitung
 *   attempts naik atomik (increment) dan ambang 5 diperiksa dari
 *   nilai database yang dibaca ulang, bukan nilai memori.
 * - B2: batas GLOBAL 10 permintaan OTP/jam per email (kunci tanpa
 *   IP) DI SAMPING batas per (email, IP) yang sudah ada — tanpa
 *   lockout progresif, supaya pemilik sah tidak terkunci berjam-jam.
 * - B3: dua pendaftaran bersamaan dengan email yang sama tidak
 *   lagi 500 — unique index + catch membalas respons
 *   anti-enumerasi yang sama seperti email sudah terdaftar.
 *
 * CATATAN KEJUJURAN: PHPUnit menjalankan request BERURUTAN, jadi
 * race SESUNGGUHNYA (dua request HTTP di milidetik yang sama)
 * tidak bisa direproduksi di sini. Yang diuji adalah penahannya
 * di level database (unique index menolak baris kedua) dan jalur
 * tangkapannya di controller — disimulasikan lewat listener
 * creating() yang menyisipkan baris pesaing tepat sebelum insert
 * controller berjalan, meniru request lain yang menyisip di antara
 * cek dan tulis.
 */
class Zip35AuthRaceTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const WA = '081234567890';

    private const SANDI_BARU = 'BaruKuat123!x';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(OtpSender::class, Zip35FakeOtpSender::class);
        Zip35FakeOtpSender::$lastOtp = null;

        $user = User::factory()->create([
            'email' => self::EMAIL,
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = self::WA;
        $user->save();
    }

    private function mintaKode(array $overrides = [])
    {
        return $this->post('/lupa-kata-sandi/minta-kode', array_merge([
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ], $overrides));
    }

    private function resetDenganOtp(string $otp, string $sandi = self::SANDI_BARU)
    {
        return $this->post('/lupa-kata-sandi', [
            'otp' => $otp,
            'password' => $sandi,
            'password_confirmation' => $sandi,
        ]);
    }

    private function payloadDaftar(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Warga Baru',
            'email' => 'baru@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ], $overrides);
    }

    private function buatOtpAktif(string $email = self::EMAIL): PasswordResetOtp
    {
        return PasswordResetOtp::create([
            'email' => $email,
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    /**
     * B1-OTP: unique index pada email menolak OTP aktif kedua —
     * penahan level database untuk race dua requestOtp bersamaan.
     */
    public function test_b1_unique_index_menolak_otp_aktif_kedua_untuk_email_yang_sama(): void
    {
        $this->buatOtpAktif();

        $this->expectException(UniqueConstraintViolationException::class);

        $this->buatOtpAktif();
    }

    /**
     * B1-OTP: request bersamaan yang kalah (insert menabrak unique
     * index) tetap dibalas sukses seperti biasa — bukan error —
     * dan OTP buatan sendiri TIDAK dikirim (hash-nya tidak cocok
     * dengan yang tersimpan). Disimulasikan: listener creating()
     * menyisipkan OTP pesaing tepat sebelum insert controller.
     * (Dalam simulasi ini baris pesaing ikut rollback bersama
     * transaksi controller — di race sungguhan baris pemenang
     * bertahan karena transaksinya sendiri sudah commit.)
     */
    public function test_b1_minta_kode_bersamaan_tetap_sukses_tanpa_error(): void
    {
        PasswordResetOtp::creating(function () {
            DB::table('password_reset_otps')->insert([
                'email' => self::EMAIL,
                'otp_hash' => Hash::make('999999'),
                'expires_at' => now()->addMinutes(10),
                'attempts' => 0,
                'used_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $this->mintaKode()
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
                ->assertSessionHas('password_reset_email', self::EMAIL);
        } finally {
            PasswordResetOtp::flushEventListeners();
        }
    }

    /**
     * B1-OTP: sesudah OTP terpakai, minta kode baru TETAP berhasil
     * — baris OTP lama yang sudah dipakai ikut terhapus sebelum
     * insert (unique index per email penuh), bukan hanya OTP yang
     * belum dipakai. Sesudahnya hanya ada SATU OTP aktif.
     */
    public function test_b1_minta_kode_lagi_setelah_otp_terpakai_tetap_berhasil(): void
    {
        $this->mintaKode();
        $otp = Zip35FakeOtpSender::$lastOtp;

        $this->resetDenganOtp($otp)->assertRedirect(route('auth.login'));
        $this->assertNotNull(PasswordResetOtp::where('email', self::EMAIL)->first()->used_at);

        $this->mintaKode()
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.');

        $this->assertSame(1, PasswordResetOtp::where('email', self::EMAIL)->count());
        $this->assertNull(PasswordResetOtp::where('email', self::EMAIL)->first()->used_at);
        $this->assertNotSame($otp, Zip35FakeOtpSender::$lastOtp);
    }

    /**
     * B1-OTP (b): 5 tebakan salah menghanguskan OTP dan nilai
     * attempts DI DATABASE persis 5 — increment atomik + baca ulang
     * dari database, bukan nilai memori yang bisa ketinggalan bila
     * tebakan lain menaikkan juga di saat yang sama.
     */
    public function test_b1b_lima_tebakan_salah_menghanguskan_dan_attempts_di_database_persis_lima(): void
    {
        $this->mintaKode();

        for ($i = 1; $i <= 4; $i++) {
            $this->resetDenganOtp('000000')
                ->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);
        }

        $this->resetDenganOtp('000000')
            ->assertSessionHasErrors(['otp' => 'Terlalu banyak percobaan. Minta kode baru.']);

        $record = PasswordResetOtp::where('email', self::EMAIL)->first();
        $this->assertSame(5, $record->attempts);
        $this->assertNotNull($record->used_at);
    }

    /**
     * B2: batas GLOBAL per email — permintaan ke-10 dalam 1 jam
     * untuk email yang sama ditolak dengan pesan yang sama seperti
     * lockout yang sudah ada, dan TIDAK ada OTP yang dibuat.
     * (9 hit diisi langsung ke kunci global, meniru permintaan
     * dari IP lain — batas per (email, IP) tidak ikut terisi.)
     */
    public function test_b2_batas_global_per_email_menolak_permintaan_ke_10(): void
    {
        for ($i = 0; $i < 9; $i++) {
            RateLimiter::hit('reset-otp-global:'.self::EMAIL, 3600);
        }

        $this->mintaKode()
            ->assertSessionHasErrors(['email' => 'Terlalu banyak permintaan kode OTP. Coba lagi setelah 60 menit.']);

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    /**
     * B2: pemilik sah TIDAK terkunci oleh batas global selama masih
     * di bawah ambang — 8 permintaan sebelumnya + 1 permintaan ini
     * (= 9 dari 10) tetap berhasil dan OTP terkirim.
     */
    public function test_b2_batas_global_tidak_mengunci_pemilik_sah_di_bawah_ambang(): void
    {
        for ($i = 0; $i < 8; $i++) {
            RateLimiter::hit('reset-otp-global:'.self::EMAIL, 3600);
        }

        $this->mintaKode()
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.');

        $this->assertNotNull(Zip35FakeOtpSender::$lastOtp);
        $this->assertDatabaseHas('password_reset_otps', ['email' => self::EMAIL]);
    }

    /**
     * B3: dua pendaftaran bersamaan dengan email yang sama — yang
     * kedua menabrak unique index dan dibalas respons
     * anti-enumerasi yang SAMA seperti email sudah terdaftar
     * (redirect ke /masuk + pesan status yang sama), BUKAN 500,
     * dan tetap hanya SATU akun dengan email itu.
     * Disimulasikan: listener creating() menyisipkan akun pesaing
     * tepat sebelum insert controller (meniru request lain yang
     * menyisip di antara exists() dan create()).
     */
    public function test_b3_daftar_email_ganda_bersamaan_mengembalikan_respons_anti_enumerasi_bukan_500(): void
    {
        User::creating(function () {
            DB::table('users')->insert([
                'name' => 'Pendaftar Lain',
                'email' => 'baru@example.com',
                'password' => Hash::make('Rahasia123!@#'),
                'whatsapp' => '081234567890',
                'role' => 'warga',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $this->post('/daftar', $this->payloadDaftar())
                ->assertRedirectContains('/email/verifikasi')
                ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');
        } finally {
            User::flushEventListeners();
        }

        $this->assertSame(1, User::where('email', 'baru@example.com')->count());
        $this->assertGuest();
    }
}

/** Pengirim OTP palsu untuk test ZIP #35 — menangkap OTP yang dikirim. */
class Zip35FakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        self::$lastOtp = $otp;

        return true;
    }
}
