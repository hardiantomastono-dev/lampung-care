<?php

namespace Tests\Feature;

use App\Mail\DecoyOtpMail;
use App\Mail\EmailVerificationCodeMail;
use App\Mail\ResetPasswordOtp;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Services\OtpSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Verifikasi email saat registrasi (H16-M14, keputusan user 8 Des
 * 2026) + email decoy anti-timing OTP (H15-r04) + R-1/R-2/R-3.
 *
 * H16-M14 — akun baru WAJIB membuktikan email milik sendiri sebelum
 * aktif. ZIP #84: pembuktian memakai KODE VERIFIKASI 6 DIGIT
 * (menggantikan tautan verifikasi bertanda-tangan):
 * - login warga DIBLOKIR bila email belum terverifikasi;
 * - kode verifikasi bisa dimasukkan saat LOGOUT (tanpa auth);
 * - kirim-ulang kode bisa diakses TAMU (tanpa login), throttle
 *   6/menit, pesan generik yang sama untuk semua kasus;
 * - login admin (guard admin) TIDAK terpengaruh;
 * - WA degeneratif ditolak saat register (S-3 bagian register).
 *
 * H15-r04 — cabang requestOtp() tidak-cocok mengirim SATU email
 * decoy lewat mailer yang sama ke alamat pengirim aplikasi sendiri
 * (bukan ke peminta), subjek bertanda "[DECOY]"; kedua cabang
 * membalas respons yang sama.
 *
 * R-1/R-2 — cabang gagal-kirim dan cabang lockout dipad ke lantai
 * yang sama dan (gagal-kirim) membalas pesan generik yang sama.
 * R-3 — cabutSesiAdminMilikUser fail-closed: baris sesi yang
 * payload-nya tidak bisa di-decode DIHAPUS (diuji di sini lewat
 * reset kata sandi; perilaku admin sudah dikunci
 * SesiAdminTamuTerpisahTest).
 */
class Hunt17VerifikasiEmailDecoyTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'baru@example.com';

    private const WA = '081234567890';

    private const SANDI = 'Rahasia123!@#';

    protected function setUp(): void
    {
        parent::setUp();

        // Pad kecil supaya tes cepat — lantai pad-nya sendiri diuji
        // satu tes khusus dengan 400 ms di bawah.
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

    private function mintaKodePayload(array $overrides = []): array
    {
        return array_merge([
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ], $overrides);
    }

    /** Buat kode verifikasi langsung di DB dengan nilai yang diketahui. */
    private function buatKodeVerifikasi(string $email, string $kode = '123456'): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make($kode),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    // ---------- H16-M14: login diblokir sebelum verifikasi ----------

    public function test_register_lalu_login_diblokir_sebelum_verifikasi(): void
    {
        $this->post('/daftar', $this->daftarPayload())
            ->assertRedirectContains('/email/verifikasi');

        $user = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertNull($user->email_verified_at);

        $this->post('/masuk', $this->masukPayload())
            ->assertSessionHasErrors(['email' => 'Akun Anda belum aktif — silakan verifikasi alamat email Anda terlebih dahulu. Buka halaman verifikasi email (/email/verifikasi), masukkan kode 6 digit dari inbox Anda, atau minta kode baru lewat formulir kirim ulang di halaman itu.']);

        $this->assertGuest();
    }

    public function test_kode_verifikasi_saat_logout_lalu_login_berhasil(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => self::EMAIL,
            'password' => Hash::make(self::SANDI),
        ]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '123456'])
            ->assertRedirect('/masuk')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi. Silakan masuk.');

        $this->assertNotNull($user->fresh()->email_verified_at);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', $this->masukPayload()))
            ->assertRedirect('/');

        $this->assertAuthenticated();
    }

    public function test_kode_verifikasi_salah_ditolak_saat_logout(): void
    {
        $user = User::factory()->unverified()->create(['email' => self::EMAIL]);
        $this->buatKodeVerifikasi(self::EMAIL, '123456');

        $this->post('/email/verifikasi', ['email' => self::EMAIL, 'kode' => '654321'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_login_warga_yang_sudah_terverifikasi_tidak_berubah(): void
    {
        User::factory()->create([
            'email' => self::EMAIL,
            'password' => Hash::make(self::SANDI),
        ]);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', $this->masukPayload()))
            ->assertRedirect('/');

        $this->assertAuthenticated();
    }

    // ---------- H16-M14: kirim-ulang tamu ----------

    public function test_kirim_ulang_tamu_untuk_yang_belum_terverifikasi(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create(['email' => self::EMAIL]);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo(self::EMAIL));
    }

    public function test_kirim_ulang_tamu_pesan_sama_untuk_email_tidak_terdaftar(): void
    {
        Mail::fake();

        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tidak-ada@example.com'])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        // H18-r08 (cermin H15-r04): cabang tidak-ada-akun kini
        // mengirim SATU email decoy (bukan tidak mengirim apa-apa)
        // supaya waktunya sama dengan cabang akun-ada. TIDAK ada
        // kode verifikasi yang dikirim ke peminta.
        Mail::assertNotSent(EmailVerificationCodeMail::class);

        $dari = (string) config('mail.from.address');
        Mail::assertSent(DecoyOtpMail::class, function ($mail) use ($dari) {
            return $mail->hasTo($dari)
                && str_contains($mail->envelope()->subject, '[DECOY]');
        });
    }

    public function test_kirim_ulang_tamu_pesan_sama_untuk_yang_sudah_terverifikasi(): void
    {
        Mail::fake();

        User::factory()->create(['email' => self::EMAIL]);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => self::EMAIL])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        // H18-r08: akun sudah terverifikasi juga mendapat decoy
        // (cabang yang sama dengan tidak-ada-akun), bukan kode.
        Mail::assertNotSent(EmailVerificationCodeMail::class);

        $dari = (string) config('mail.from.address');
        Mail::assertSent(DecoyOtpMail::class, function ($mail) use ($dari) {
            return $mail->hasTo($dari)
                && str_contains($mail->envelope()->subject, '[DECOY]');
        });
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

    // ---------- H16-M14 (d): admin tidak terpengaruh ----------

    public function test_login_admin_tidak_terpengaruh_verifikasi_email(): void
    {
        // Admin dibuat langsung (bukan via AdminSeeder — seeder
        // butuh ADMIN_PASSWORD dari .env dan gagal di lingkungan tes
        // ini; AdminAuthTest pun gagal dengan cara yang sama di sini).
        // 'role' ditulis lewat assignment langsung: SENGAJA tidak
        // ada di $fillable User.
        $admin = User::factory()->unverified()->create([
            'email' => 'admin@lampungcare.local',
            'password' => Hash::make('admin123'),
        ]);
        $admin->role = 'admin';
        $admin->save();

        // Akun admin ini TIDAK punya email_verified_at (NULL,
        // seperti hasil AdminSeeder) — login admin tetap harus bisa,
        // karena AdminAuthController (guard 'admin') tidak pernah
        // memeriksa verifikasi email.
        $this->assertNull($admin->fresh()->email_verified_at);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => 'admin@lampungcare.local',
            'password' => 'admin123',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]))->assertRedirect('/admin');

        $this->assertAuthenticated('admin');
    }

    // ---------- H16-M14 (f): S-3 bagian register ----------

    public function test_register_menolak_wa_degeneratif(): void
    {
        foreach (['6200000000', '6200000001'] as $waDegeneratif) {
            $this->post('/daftar', $this->daftarPayload(['whatsapp' => $waDegeneratif]))
                ->assertSessionHasErrors('whatsapp');

            $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        }
    }

    // ---------- H15-r04: decoy ----------

    public function test_cabang_otp_cocok_mengirim_otp_asli_bukan_decoy(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload())
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionHas('password_reset_email', self::EMAIL);

        Mail::assertSent(ResetPasswordOtp::class, fn ($mail) => $mail->hasTo(self::EMAIL));
        Mail::assertNotSent(DecoyOtpMail::class);
    }

    public function test_cabang_otp_tidak_cocok_mengirim_decoy_ke_alamat_pengirim(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload(['whatsapp' => '089999999999']))
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        // TIDAK ada mail ke peminta/penyerang, TIDAK ada OTP asli.
        Mail::assertNotSent(ResetPasswordOtp::class);

        // ADA satu mail decoy ke alamat pengirim aplikasi sendiri,
        // subjek bertanda "[DECOY]".
        $dari = (string) config('mail.from.address');

        Mail::assertSent(DecoyOtpMail::class, function ($mail) use ($dari) {
            return $mail->hasTo($dari)
                && str_contains($mail->envelope()->subject, '[DECOY]');
        });
    }

    public function test_decoy_tidak_memuat_data_sensitif(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload(['whatsapp' => '089999999999']))
            ->assertRedirect(route('password.request'));

        Mail::assertSent(DecoyOtpMail::class, function ($mail) {
            $isi = $mail->render();

            return ! str_contains($isi, self::EMAIL)
                && ! str_contains($isi, self::WA)
                && ! str_contains($isi, '089999999999');
        });
    }

    public function test_respons_kedua_cabang_otp_sama(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        // Kedua cabang: redirect yang sama + pesan status yang sama
        // (pesan sukses generik) — tidak bisa dibedakan dari luar.
        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload())
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.');

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload(['whatsapp' => '089999999999']))
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.');
    }

    // ---------- R-1/R-2: pad cabang gagal-kirim + lockout ----------

    public function test_cabang_otp_gagal_kirim_membalas_pesan_generik_yang_sama(): void
    {
        // OtpSender selalu gagal (simulasi SMTP down).
        $this->app->bind(OtpSender::class, Hunt17FakeOtpSenderGagal::class);

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload())
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    public function test_cabang_lockout_otp_tetap_dipad(): void
    {
        config(['otp.timing_delay_ms' => 400]);

        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->whatsapp = self::WA;
        $user->save();

        // Kunci lockout sudah terisi (seolah korban sendiri sudah
        // meminta OTP berkali-kali dari IP ini).
        RateLimiter::hit('reset-otp:'.self::EMAIL.':127.0.0.1:kunci', 3600);

        $mulai = microtime(true);

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload())
            ->assertSessionHasErrors('email');

        $this->assertGreaterThanOrEqual(0.35, microtime(true) - $mulai);
    }

    // ---------- R-3: fail-closed pada pencabutan sesi ----------

    public function test_reset_kata_sandi_menghapus_baris_sesi_null_yang_tidak_bisa_di_decode(): void
    {
        config(['session.driver' => 'database']);
        $this->app->bind(OtpSender::class, Hunt17FakeOtpSender::class);

        $user = User::factory()->create([
            'email' => self::EMAIL,
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = self::WA;
        $user->save();

        // Baris NULL dengan payload rusak 'x' (tidak bisa di-decode):
        // R-3 — reset warga kini MENGHAPUSNYA (fail-closed, sama
        // seperti sisi admin), bukan lagi melewatinya.
        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            'id' => 'sesi-rusak-null', 'user_id' => null, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => 'x', 'last_activity' => now()->timestamp,
        ]);

        $this->post('/lupa-kata-sandi/minta-kode', $this->mintaKodePayload())
            ->assertRedirect(route('password.request'));

        $this->post('/lupa-kata-sandi', [
            'otp' => Hunt17FakeOtpSender::$lastOtp,
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertRedirect(route('auth.login'));

        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-rusak-null']);
    }
}

/** Pengirim OTP palsu untuk tes ini (selalu berhasil, OTP bisa dibaca). */
class Hunt17FakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        self::$lastOtp = $otp;

        return true;
    }
}

/** Pengirim OTP palsu untuk tes ini (selalu GAGAL, simulasi SMTP down). */
class Hunt17FakeOtpSenderGagal implements OtpSender
{
    public function send(string $whatsapp, string $otp, string $email): bool
    {
        return false;
    }
}
