<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordOtp;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\EmailOtpSender;
use App\Services\OtpSender;
use App\Services\WaGatewayOtpSender;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\TestCase;

/**
 * Reset kata sandi DUA LANGKAH dengan OTP (bug A3, 2026-12-06).
 *
 * Alur lama satu-form (email + WA saja cukup mengambil alih akun)
 * sudah dihapus; test ini mengunci alur barunya:
 * - langkah 1: email + WA cocok → OTP 6 digit dibuat (HANYA HASH
 *   yang disimpan), dikirim lewat OtpSender, email di session;
 * - langkah 2: OTP benar (sekali pakai, 10 menit, maks. 5 tebakan
 *   salah) → kata sandi baru (min. 12 + campuran) + sesi lain dicabut;
 * - anti-enumerasi: email/WA tidak cocok tetap menampilkan pesan
 *   sukses yang sama TANPA membuat OTP.
 *
 * Pengirim OTP diganti fake supaya OTP yang dikirim bisa dibaca
 * test (di produksi driver bawaan 'email' mengirimkannya ke Gmail
 * warga). Driver 'log' DIHAPUS ZIP #34 (OWASP #1 — OTP polos di
 * log adalah temuan KRITIS): tidak ada lagi kanal yang menulis OTP
 * ke log, dan pengiriman yang gagal mengembalikan false (fail
 * closed) sambil menghapus OTP yatim.
 */
class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const WA = '081234567890';

    private const SANDI_BARU = 'BaruKuat123!x';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(OtpSender::class, FakeOtpSender::class);
        FakeOtpSender::$lastOtp = null;
        FakeOtpSender::$gagal = false;

        $user = User::factory()->create([
            'email' => self::EMAIL,
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = self::WA;
        $user->save();
    }

    private function mintaKode(array $overrides = [])
    {
        // CAPTCHA (A33): minta-kode wajib lolos hitung-hitungan.
        // GET ?ulang=1 supaya form langkah 1 (yang memuat captcha)
        // selalu tampil, meski session sudah berisi email dari
        // permintaan sebelumnya.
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

    public function test_langkah1_membuat_otp_hash_dan_menyimpan_email_di_session(): void
    {
        $this->mintaKode()
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionHas('password_reset_email', self::EMAIL);

        $this->assertNotNull(FakeOtpSender::$lastOtp);

        $record = PasswordResetOtp::where('email', self::EMAIL)->first();
        $this->assertNotNull($record);
        // OTP polos TIDAK PERNAH disimpan — hanya hash-nya.
        $this->assertNotSame(FakeOtpSender::$lastOtp, $record->otp_hash);
        $this->assertTrue(Hash::check(FakeOtpSender::$lastOtp, $record->otp_hash));
        $this->assertSame(0, $record->attempts);
        $this->assertNull($record->used_at);
    }

    public function test_langkah1_email_atau_wa_tidak_cocok_tidak_membuat_otp_tapi_pesan_sama(): void
    {
        $this->mintaKode(['whatsapp' => '089999999999'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertNull(FakeOtpSender::$lastOtp);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    public function test_langkah1_data_tidak_cocok_tetap_menampilkan_langkah2_yang_sama(): void
    {
        // Temuan hunt #23: probe email+WA tidak terdaftar mendapat
        // alur yang SAMA dengan yang terdaftar — redirect + pesan
        // yang sama, lalu langkah 2 dengan email tersamar dari INPUT
        // pengguna (bukan dari data tersimpan), tanpa OTP dibuat.
        $this->mintaKode(['email' => 'tidakada@example.com', 'whatsapp' => '089999999999'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertNull(FakeOtpSender::$lastOtp);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => 'tidakada@example.com']);

        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('Bila data yang Anda masukkan cocok, kode OTP 6 digit dikirim')
            ->assertSee('ti****@example.com');

        // Mengirim OTP dari langkah 2 yang tidak cocok: responsnya
        // SAMA seperti OTP salah (tetap di langkah 2, pesan generik)
        // — bukan dilempar ke langkah 1 (itu membocorkan bahwa
        // tidak ada OTP yang dibuat).
        $this->post('/lupa-kata-sandi', [
            'otp' => '123456',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ])->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);

        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('Bila data yang Anda masukkan cocok, kode OTP 6 digit dikirim')
            ->assertSee('ti****@example.com');
    }

    public function test_langkah1_data_cocok_menampilkan_langkah2_dengan_email_tersamar_yang_sama(): void
    {
        // Pasangan test #23: alur terdaftar menampilkan langkah 2
        // yang tampilannya sama (judul + email tersamar).
        $this->mintaKode()
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('password_reset_email', self::EMAIL);

        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('Bila data yang Anda masukkan cocok, kode OTP 6 digit dikirim')
            ->assertSee('wa****@example.com');
    }

    public function test_langkah2_otp_salah_kolom_otp_tetap_terisi(): void
    {
        // Temuan hunt #29: OTP salah/kedaluwarsa tidak boleh
        // mengosongkan kolom OTP (view memakai old('otp')).
        $this->mintaKode();

        $this->resetDenganOtp('000000')
            ->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);

        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('value="000000"', false);
    }

    public function test_langkah1_minta_kode_lagi_menghapus_otp_lama(): void
    {
        $this->mintaKode();
        $otpPertama = FakeOtpSender::$lastOtp;

        $this->mintaKode();
        $otpKedua = FakeOtpSender::$lastOtp;

        $this->assertSame(1, PasswordResetOtp::where('email', self::EMAIL)->count());
        $this->assertNotSame($otpPertama, $otpKedua);

        // OTP lama sudah tidak berlaku lagi.
        $this->resetDenganOtp($otpPertama)
            ->assertSessionHasErrors('otp');
    }

    public function test_langkah2_otp_benar_mengganti_kata_sandi_dan_menandai_sekali_pakai(): void
    {
        $this->mintaKode();
        $otp = FakeOtpSender::$lastOtp;

        $this->resetDenganOtp($otp)
            ->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', 'Kata sandi berhasil direset. Silakan masuk dengan kata sandi baru Anda.')
            ->assertSessionMissing('password_reset_email');

        $this->assertTrue(Hash::check(self::SANDI_BARU, User::where('email', self::EMAIL)->first()->password));
        $this->assertNotNull(PasswordResetOtp::where('email', self::EMAIL)->first()->used_at);

        // OTP yang sama tidak bisa dipakai dua kali.
        $this->post('/lupa-kata-sandi', [
            'otp' => $otp,
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ])->assertRedirect(route('password.request'));
    }

    public function test_langkah2_kata_sandi_lemah_ditolak(): void
    {
        $this->mintaKode();

        $this->resetDenganOtp(FakeOtpSender::$lastOtp, 'pendek123')
            ->assertSessionHasErrors('password');

        $this->assertFalse(Hash::check('pendek123', User::where('email', self::EMAIL)->first()->password));
    }

    public function test_langkah2_otp_salah_lima_kali_menghanguskan_otp(): void
    {
        $this->mintaKode();
        $otpBenar = FakeOtpSender::$lastOtp;

        for ($i = 1; $i <= 4; $i++) {
            $this->resetDenganOtp('000000')
                ->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);
        }

        $this->resetDenganOtp('000000')
            ->assertSessionHasErrors(['otp' => 'Terlalu banyak percobaan. Minta kode baru.']);

        $this->assertNotNull(PasswordResetOtp::where('email', self::EMAIL)->first()->used_at);

        // OTP yang benar pun sudah hangus.
        $this->resetDenganOtp($otpBenar)
            ->assertSessionHasErrors('otp');
    }

    public function test_langkah2_otp_kedaluwarsa_ditolak(): void
    {
        $this->mintaKode();

        PasswordResetOtp::where('email', self::EMAIL)
            ->update(['expires_at' => now()->subMinute()]);

        $this->resetDenganOtp(FakeOtpSender::$lastOtp)
            ->assertSessionHasErrors(['otp' => 'Kode OTP tidak valid atau sudah kedaluwarsa.']);
    }

    public function test_langkah2_tanpa_session_dialihkan_ke_langkah1(): void
    {
        $this->resetDenganOtp('123456')
            ->assertRedirect(route('password.request'));
    }

    public function test_langkah1_lockout_per_email_dan_ip_sesudah_10_permintaan_per_jam(): void
    {
        // Isi bucket per (email, IP) — 9 dari 10 — tanpa lewat HTTP
        // supaya throttle route per IP (5/menit) tidak ikut campur.
        // Kunci lockout ZIP #34: 'reset-otp:{email}:{ip}'.
        for ($i = 0; $i < 9; $i++) {
            RateLimiter::hit('reset-otp:'.self::EMAIL.':127.0.0.1', 3600);
        }

        $this->mintaKode()
            ->assertSessionHasErrors(['email' => 'Terlalu banyak permintaan kode OTP. Coba lagi setelah 15 menit.']);

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    public function test_langkah1_lockout_otp_tidak_mengunci_ip_lain(): void
    {
        // Kunci pasangan (email, IP 127.0.0.1) sampai lockout.
        for ($i = 0; $i < 9; $i++) {
            RateLimiter::hit('reset-otp:'.self::EMAIL.':127.0.0.1', 3600);
        }
        $this->mintaKode()
            ->assertSessionHasErrors(['email' => 'Terlalu banyak permintaan kode OTP. Coba lagi setelah 15 menit.']);

        // Dari IP lain permintaan yang sama tetap bisa (OWASP #6):
        // lockout penyerang tidak mengunci pemilik sah.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->post('/lupa-kata-sandi/minta-kode', [
                'email' => self::EMAIL,
                'whatsapp' => self::WA,
                'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
            ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.');

        $this->assertNotNull(FakeOtpSender::$lastOtp);
    }

    public function test_langkah1_pengiriman_gagal_tidak_mengisi_session(): void
    {
        // R-1 (8 Des 2026): cabang gagal-kirim DULU membalas pesan
        // berbeda ("Kode OTP gagal dikirim") TANPA pad — saat SMTP
        // down itu membocorkan bahwa email+WA COCOK (cabang ini
        // hanya tercapai bila OTP sudah dibuat). Kini responsnya
        // DISAMAKAN dengan cabang sukses: pesan generik yang sama +
        // redirect yang sama, dan warga mendarat di langkah 2 seperti
        // bila data tidak cocok. Yang TETAP dijaga: TIDAK ada
        // password_reset_email di session (tidak ada OTP yang bisa
        // dipakai) dan OTP yatim dihapus.
        FakeOtpSender::$gagal = true;
        // Pad dimatikan supaya tes cepat — pad-nya sendiri diuji
        // Hunt17VerifikasiEmailDecoyTest.
        config(['otp.timing_delay_ms' => 0]);

        $this->mintaKode()
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        // OTP yatim ikut dihapus — tidak ada sisa di database.
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
    }

    public function test_langkah2_reset_hanya_mencabut_sesi_web_warga_lain(): void
    {
        $this->mintaKode();
        $otp = FakeOtpSender::$lastOtp;

        // Sesi lain di tabel sessions: satu baris user_id = id warga
        // (guard web di perangkat lain) dan tiga baris user_id NULL —
        // sesi guard admin orang lain + sesi tamu (keduanya dengan
        // payload yang BISA di-decode) dan satu baris NULL dengan
        // payload rusak 'x' (tidak bisa di-decode).
        // H10-08/S-18/S-10: reset kata sandi warga HANYA mencabut
        // sesi milik warga itu — sesi admin dan sesi tamu TIDAK
        // boleh ikut mati (dulu ketiganya dihapus; perilaku itu
        // dicabut 2026-12-07). R-3 (8 Des 2026): baris NULL yang
        // payload-nya tidak bisa di-decode kini DIHAPUS (fail-closed,
        // disamakan dengan AdminController) — jadi baris rusak ikut
        // mati, sementara baris admin/tamu yang bisa di-decode dan
        // terbukti bukan milik warga ini tetap hidup.
        $user = User::where('email', self::EMAIL)->first();
        DB::table('sessions')->insert([
            ['id' => 'sesi-web-lain', 'user_id' => $user->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'x', 'last_activity' => now()->timestamp],
            ['id' => 'sesi-admin-null', 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => $this->enkodePayload(['login_admin_'.sha1(SessionGuard::class) => 99999]), 'last_activity' => now()->timestamp],
            ['id' => 'sesi-tamu-null', 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => $this->enkodePayload(['riwayat_verified:LC-AAAAAAAA' => true]), 'last_activity' => now()->timestamp],
            ['id' => 'sesi-rusak-null', 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'x', 'last_activity' => now()->timestamp],
        ]);

        $this->resetDenganOtp($otp)->assertRedirect(route('auth.login'));

        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-web-lain']);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-admin-null']);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-tamu-null']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-rusak-null']);
    }

    /**
     * Enkode atribut sesi PERSIS seperti produksi (cermin
     * SesiAdminTamuTerpisahTest): JSON lalu encrypt lalu base64.
     */
    private function enkodePayload(array $atribut): string
    {
        return base64_encode(app('encrypter')->encrypt(json_encode($atribut)));
    }

    public function test_langkah1_dan_langkah2_mencatat_permintaan_otp_di_log(): void
    {
        Log::spy();

        $this->mintaKode();
        Log::shouldHaveReceived('info')->with(
            'Permintaan OTP terkirim',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['hasil'] === 'terkirim' && ! array_key_exists('otp', $ctx))
        );

        $otp = FakeOtpSender::$lastOtp;

        $this->resetDenganOtp('000000');
        Log::shouldHaveReceived('warning')->with(
            'Reset kata sandi gagal: OTP salah',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['hasil'] === 'otp_salah' && ! array_key_exists('otp', $ctx))
        );

        $this->resetDenganOtp($otp);
        Log::shouldHaveReceived('info')->with(
            'Reset kata sandi berhasil',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['hasil'] === 'berhasil')
        );
    }

    public function test_langkah1_data_tidak_cocok_dicatat_di_log(): void
    {
        Log::spy();

        $this->mintaKode(['whatsapp' => '089999999999']);

        Log::shouldHaveReceived('warning')->with(
            'Permintaan OTP gagal: data tidak cocok',
            \Mockery::on(fn ($ctx) => $ctx['email'] === self::EMAIL && $ctx['hasil'] === 'gagal')
        );
    }

    /**
     * Driver email (keputusan user 2026-12-06): OTP dikirim ke Gmail
     * warga, bukan ke WA. Pengirim aslinya (EmailOtpSender) diuji
     * langsung di sini — alur di atas memakai FakeOtpSender.
     */
    public function test_driver_email_mengirim_kode_otp_ke_gmail_warga(): void
    {
        Mail::fake();

        $this->assertTrue((new EmailOtpSender)->send(self::WA, '123456', self::EMAIL));

        Mail::assertSent(ResetPasswordOtp::class, function ($mail) {
            return $mail->hasTo(self::EMAIL)
                && $mail->otp === '123456'
                && $mail->expiresMinutes === 10;
        });
    }

    /**
     * OWASP #1 (ZIP #34): bila pengiriman email gagal, OTP TIDAK
     * BOLEH masuk log — send() mengembalikan false (fail closed)
     * dan OTP yatim yang sudah dibuat ikut dihapus.
     */
    public function test_driver_email_gagal_tidak_menulis_otp_ke_log_dan_menghapus_otp_yatim(): void
    {
        $log = $this->tangkapLog();
        Mail::shouldReceive('to')->once()->andThrow(new \Exception('SMTP tidak terjangkau'));

        $this->buatOtpYatim();

        $this->assertFalse((new EmailOtpSender)->send(self::WA, '123456', self::EMAIL));

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertLogTidakMengandungOtp($log, '123456');
    }

    /**
     * OWASP #1 (ZIP #34): mailer log menulis SELURUH isi email
     * (termasuk OTP) ke laravel.log — di production pengiriman
     * lewat mailer log DITOLAK sebelum Mail::send() dipanggil.
     */
    public function test_driver_email_mailer_log_di_production_ditolak(): void
    {
        $log = $this->tangkapLog();
        Mail::fake();

        config(['mail.default' => 'log']);
        app()->detectEnvironment(fn () => 'production');

        $this->buatOtpYatim();

        $this->assertFalse((new EmailOtpSender)->send(self::WA, '123456', self::EMAIL));

        Mail::assertNotSent(ResetPasswordOtp::class);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertLogTidakMengandungOtp($log, '123456');
    }

    /**
     * Mailer log di env testing/local TETAP diizinkan (supaya test
     * dan dev lokal tidak rusak) — penolakan hanya berlaku di
     * production.
     */
    public function test_driver_email_mailer_log_di_testing_tetap_jalan(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);

        $this->assertTrue((new EmailOtpSender)->send(self::WA, '123456', self::EMAIL));

        Mail::assertSent(ResetPasswordOtp::class);
    }

    /**
     * OWASP #9 (ZIP #34): gateway timeout / koneksi putus TIDAK
     * boleh jadi 500 — send() mengembalikan false, OTP yatim
     * dihapus, dan OTP tidak bocor ke log.
     */
    public function test_gateway_timeout_menghapus_otp_dan_mengembalikan_gagal(): void
    {
        $log = $this->tangkapLog();
        config(['otp.wa_gateway.url' => 'https://gateway.example/kirim']);
        Http::fake(['*' => function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }]);

        $this->buatOtpYatim();

        $this->assertFalse((new WaGatewayOtpSender)->send(self::WA, '123456', self::EMAIL));

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertLogTidakMengandungOtp($log, '123456');
    }

    /**
     * OWASP #9 (ZIP #34): gateway mengembalikan respons gagal
     * (mis. 500) — send() mengembalikan false, OTP yatim dihapus,
     * OTP tidak bocor ke log.
     */
    public function test_gateway_respons_gagal_menghapus_otp_dan_tidak_membocorkan_otp(): void
    {
        $log = $this->tangkapLog();
        config(['otp.wa_gateway.url' => 'https://gateway.example/kirim']);
        Http::fake(['*' => Http::response('error', 500)]);

        $this->buatOtpYatim();

        $this->assertFalse((new WaGatewayOtpSender)->send(self::WA, '123456', self::EMAIL));

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertLogTidakMengandungOtp($log, '123456');
    }

    /**
     * OWASP #1 (ZIP #34): gateway belum dikonfigurasi (URL kosong)
     * gagal TERTUTUP — tidak lagi jatuh ke log.
     */
    public function test_gateway_url_kosong_gagal_tertutup(): void
    {
        $log = $this->tangkapLog();
        config(['otp.wa_gateway.url' => '']);

        $this->buatOtpYatim();

        $this->assertFalse((new WaGatewayOtpSender)->send(self::WA, '123456', self::EMAIL));

        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);
        $this->assertLogTidakMengandungOtp($log, '123456');
    }

    /**
     * Jalur sukses gateway: send() mengembalikan true dan OTP
     * tetap ada di database (bisa dipakai warga di langkah 2).
     */
    public function test_gateway_sukses_mengembalikan_true_dan_otp_tetap_ada(): void
    {
        config(['otp.wa_gateway.url' => 'https://gateway.example/kirim']);
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $this->buatOtpYatim();

        $this->assertTrue((new WaGatewayOtpSender)->send(self::WA, '123456', self::EMAIL));

        $this->assertDatabaseHas('password_reset_otps', ['email' => self::EMAIL]);
    }

    /**
     * OWASP #1 (ZIP #34): driver 'log' sudah tidak ada — nilai
     * OTP_DRIVER yang tak dikenal jatuh ke driver 'email' (default
     * aman), bukan ke pengirim berbasis log.
     */
    public function test_binding_driver_log_tidak_lagi_ada_jatuh_ke_email(): void
    {
        // setUp() mengikat OtpSender ke FakeOtpSender — daftarkan
        // ulang binding ASLI dari AppServiceProvider supaya yang
        // diuji adalah binding produksi.
        (new AppServiceProvider($this->app))->register();

        config(['otp.driver' => 'log']);
        $this->assertInstanceOf(EmailOtpSender::class, app(OtpSender::class));

        config(['otp.driver' => 'email']);
        $this->assertInstanceOf(EmailOtpSender::class, app(OtpSender::class));

        config(['otp.driver' => 'wa-gateway']);
        $this->assertInstanceOf(WaGatewayOtpSender::class, app(OtpSender::class));
    }

    /**
     * OTP yatim: record OTP yang sudah dibuat controller (hanya
     * hash yang disimpan) sebelum send() dipanggil — meniru keadaan
     * di AuthController::requestOtp().
     */
    private function buatOtpYatim(): PasswordResetOtp
    {
        return PasswordResetOtp::create([
            'email' => self::EMAIL,
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    /**
     * Tangkap SEMUA baris log ke TestHandler (Laravel di sini tidak
     * punya Log::fake()) supaya test bisa memastikan OTP polos
     * tidak pernah tertulis ke log.
     */
    private function tangkapLog(): TestHandler
    {
        $handler = new TestHandler;
        Log::swap(new MonologLogger('test', [$handler]));

        return $handler;
    }

    /** Pastikan TIDAK ADA satu pun baris log yang mengandung OTP polos. */
    private function assertLogTidakMengandungOtp(TestHandler $handler, string $otp): void
    {
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString($otp, $record['message']);
            $this->assertStringNotContainsString(
                $otp,
                (string) json_encode($record['context'])
            );
        }
    }
}

/** Pengirim OTP palsu untuk test — menangkap OTP yang dikirim. */
class FakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    /** Bila true, send() mengembalikan false (simulasi gagal kirim). */
    public static bool $gagal = false;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        if (self::$gagal) {
            return false;
        }

        self::$lastOtp = $otp;

        return true;
    }
}
