<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\EmailVerificationCode;
use App\Models\LoginVerificationCode;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\KodeMasukService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Hunt 21 kelompok A (ZIP #105): M1 anggaran kode masuk, M2 klaim
 * atomik tiga alur kode, M3 pending jujur + umur absolut + ikatan
 * kata sandi, r02 prune kode masuk, r04 audit kode admin hangus,
 * r06 kode lama tidak dibunuh login ulang (pending admin
 * dibuang sejak ZIP #106: kode khusus warga).
 */
class Hunt21KelompokATest extends TestCase
{
    use RefreshDatabase;

    private function warga(string $email = 'warga@contoh.id'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make('KataSandi-Kuat-123!'),
        ]);
    }

    private function admin(string $email = 'admin@contoh.id'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make('KataSandi-Kuat-123!'),
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
    }

    private function kodeTerakhir(): string
    {
        return (string) Mail::sent(LoginVerificationCodeMail::class)->last()->kode;
    }

    private function kodeSalah(string $benar): string
    {
        return $benar === '000000' ? '111111' : '000000';
    }

    private function loginWarga(): void
    {
        $this->post('/masuk', [
            'email' => 'warga@contoh.id',
            'password' => 'KataSandi-Kuat-123!',
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('auth.login.code'));
    }

    // ---- M1: kuota pengiriman semua kiriman ---------------------------

    public function test_m1_kuota_dan_jeda_berlaku_untuk_semua_pengiriman_kode_masuk(): void
    {
        Mail::fake();
        $warga = $this->warga();
        $layanan = app(KodeMasukService::class);

        // Kirim pertama sesudah kata sandi benar ikut mengisi jeda.
        $this->assertSame(KodeMasukService::HASIL_TERKIRIM, $layanan->kirimDenganHasil($warga));
        $this->assertSame(
            KodeMasukService::HASIL_TERLALU_CEPAT,
            $layanan->kirimDenganHasil($warga, true),
            'Kirim-ulang langsung sesudah kirim pertama kena jeda yang sama.',
        );

        // Sembilan kiriman lagi (jeda dibersihkan manual) = total 10/jam.
        for ($i = 0; $i < 9; $i++) {
            RateLimiter::clear('kode-masuk-kirim-ulang-jeda:'.$warga->email);
            $this->assertSame(KodeMasukService::HASIL_TERKIRIM, $layanan->kirimDenganHasil($warga, true));
        }

        RateLimiter::clear('kode-masuk-kirim-ulang-jeda:'.$warga->email);
        $this->assertSame(
            KodeMasukService::HASIL_KUOTA,
            $layanan->kirimDenganHasil($warga, true),
            'Kiriman ke-11 dalam sejam ditolak kuota per email.',
        );

        // Jalur login ulang (kirim pertama) pun kena kuota yang sama
        // begitu tidak ada kode aktif yang bisa dipakai ulang.
        LoginVerificationCode::where('email', $warga->email)
            ->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(
            KodeMasukService::HASIL_KUOTA,
            $layanan->kirimDenganHasil($warga),
            'Login ulang tidak me-reset kuota pengiriman per email.',
        );

        Mail::assertSentCount(10);
    }

    public function test_m1_anggaran_tebakan_per_email_lintas_kode_dan_lockout(): void
    {
        Mail::fake();
        $warga = $this->warga();
        $layanan = app(KodeMasukService::class);

        // 6 kode x 5 tebakan salah = 30 tebakan gagal lintas kode.
        for ($putaran = 0; $putaran < 6; $putaran++) {
            RateLimiter::clear('kode-masuk-kirim-ulang-jeda:'.$warga->email);
            $hasil = $layanan->kirimDenganHasil($warga, $putaran > 0);
            $this->assertSame(KodeMasukService::HASIL_TERKIRIM, $hasil);
            $salah = $this->kodeSalah($this->kodeTerakhir());

            for ($i = 0; $i < 5; $i++) {
                $this->assertFalse($layanan->periksa($warga->email, $salah));
            }
        }

        // Anggaran habis -> lockout: kode baru yang BENAR pun ditolak.
        RateLimiter::clear('kode-masuk-kirim-ulang-jeda:'.$warga->email);
        $this->assertSame(KodeMasukService::HASIL_TERKIRIM, $layanan->kirimDenganHasil($warga, true));
        $this->assertFalse(
            $layanan->periksa($warga->email, $this->kodeTerakhir()),
            'Kode benar ditolak selama lockout tebakan per email.',
        );
    }

    public function test_m1_kode_benar_membersihkan_anggaran_tebakan(): void
    {
        Mail::fake();
        $warga = $this->warga();
        $layanan = app(KodeMasukService::class);

        $layanan->kirimDenganHasil($warga);
        $benar = $this->kodeTerakhir();

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($layanan->periksa($warga->email, $this->kodeSalah($benar)));
        }
        $this->assertSame(4, RateLimiter::attempts('kode-masuk-tebakan-global:'.$warga->email));

        $this->assertTrue($layanan->periksa($warga->email, $benar));
        $this->assertSame(0, RateLimiter::attempts('kode-masuk-tebakan-global:'.$warga->email));
    }

    // ---- M2: klaim atomik sebelum Hash::check -------------------------

    public function test_m2_kode_masuk_attempts_penuh_ditolak_tanpa_evaluasi(): void
    {
        $warga = $this->warga();
        LoginVerificationCode::create([
            'email' => $warga->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 5,
            'used_at' => null,
        ]);

        $layanan = app(KodeMasukService::class);
        $this->assertFalse($layanan->periksa($warga->email, '123456'));
        $this->assertSame(5, LoginVerificationCode::where('email', $warga->email)->value('attempts'));

        // Evaluasi ke-5 yang benar tetap diterima.
        LoginVerificationCode::where('email', $warga->email)->update(['attempts' => 4]);
        $this->assertTrue($layanan->periksa($warga->email, '123456'));
    }

    public function test_m2_kode_verifikasi_registrasi_attempts_penuh_ditolak(): void
    {
        $warga = User::factory()->unverified()->create(['email' => 'baru@contoh.id']);
        EmailVerificationCode::create([
            'email' => $warga->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 5,
            'used_at' => null,
        ]);

        $this->post('/email/verifikasi', ['email' => $warga->email, 'kode' => '123456'])
            ->assertSessionHasErrors('kode');
        $this->assertFalse($warga->fresh()->hasVerifiedEmail());
        $this->assertSame(5, EmailVerificationCode::where('email', $warga->email)->value('attempts'));

        // Tebakan salah ke-5 menghanguskan kode.
        EmailVerificationCode::where('email', $warga->email)->update(['attempts' => 4]);
        $this->post('/email/verifikasi', ['email' => $warga->email, 'kode' => '654321'])
            ->assertSessionHasErrors('kode');
        $this->assertNotNull(EmailVerificationCode::where('email', $warga->email)->value('used_at'));
    }

    public function test_m2_otp_reset_attempts_penuh_ditolak(): void
    {
        $warga = $this->warga();
        $hashLama = $warga->password;
        PasswordResetOtp::create([
            'email' => $warga->email,
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 5,
            'used_at' => null,
        ]);

        $this->withSession(['password_reset_email' => $warga->email])
            ->post('/lupa-kata-sandi', [
                'otp' => '123456',
                'password' => 'KataSandi-Baru-123!',
                'password_confirmation' => 'KataSandi-Baru-123!',
            ])->assertSessionHasErrors('otp');
        $this->assertSame($hashLama, $warga->fresh()->password);
        $this->assertSame(5, PasswordResetOtp::where('email', $warga->email)->value('attempts'));

        // Tebakan salah ke-5 menghanguskan OTP.
        PasswordResetOtp::where('email', $warga->email)->update(['attempts' => 4]);
        $this->withSession(['password_reset_email' => $warga->email])
            ->post('/lupa-kata-sandi', [
                'otp' => '654321',
                'password' => 'KataSandi-Baru-123!',
                'password_confirmation' => 'KataSandi-Baru-123!',
            ])->assertSessionHasErrors('otp');
        $this->assertNotNull(PasswordResetOtp::where('email', $warga->email)->value('used_at'));
    }

    // ---- M3: kirim-ulang jujur + umur absolut + ikatan kata sandi -----

    public function test_m3_kirim_ulang_terlalu_cepat_jujur_dan_pending_tidak_diperpanjang(): void
    {
        Mail::fake();
        $this->warga();
        $this->loginWarga();
        $kedaluwarsaAwal = session('masuk_pending')['web']['kedaluwarsa'];

        $this->post('/masuk/kode/kirim-ulang', ['guard' => 'web'])
            ->assertSessionHasErrors('kode');

        $this->assertStringContainsString(
            'terlalu cepat',
            session('errors')->first('kode'),
        );
        $this->assertSame($kedaluwarsaAwal, session('masuk_pending')['web']['kedaluwarsa']);
        Mail::assertSentCount(1);
    }

    public function test_m3_kirim_ulang_terkirim_memperpanjang_dibatasi_umur_absolut(): void
    {
        Mail::fake();
        $this->warga();
        $this->loginWarga();

        $pending = session('masuk_pending');
        $pending['web']['dibuat'] = now()->subMinutes(25)->timestamp;
        $pending['web']['kedaluwarsa'] = now()->addMinute()->timestamp;

        RateLimiter::clear('kode-masuk-kirim-ulang-jeda:warga@contoh.id');
        $this->withSession(['masuk_pending' => $pending])
            ->post('/masuk/kode/kirim-ulang', ['guard' => 'web'])
            ->assertSessionHas('status', 'Kode verifikasi baru telah dikirim ke email Anda; kode sebelumnya tidak berlaku lagi.');

        $kedaluwarsa = session('masuk_pending')['web']['kedaluwarsa'];
        $this->assertLessThanOrEqual(
            $pending['web']['dibuat'] + KodeMasukService::PENDING_UMUR_MAKS_DETIK,
            $kedaluwarsa,
            'Perpanjangan tidak melewati umur absolut 30 menit.',
        );
        $this->assertGreaterThan(now()->addMinutes(4)->timestamp, $kedaluwarsa);
    }

    public function test_m3_pending_lewat_umur_absolut_gugur(): void
    {
        Mail::fake();
        $this->warga();
        $this->loginWarga();

        $pending = session('masuk_pending');
        $pending['web']['dibuat'] = now()->subMinutes(31)->timestamp;
        $pending['web']['kedaluwarsa'] = now()->addMinutes(10)->timestamp;

        $this->withSession(['masuk_pending' => $pending])
            ->get('/masuk/kode')
            ->assertRedirect(route('auth.login'));
    }

    public function test_m3_pending_gugur_sesudah_kata_sandi_diganti(): void
    {
        Mail::fake();
        $warga = $this->warga();
        $this->loginWarga();
        $kode = $this->kodeTerakhir();

        // Kata sandi diganti di tempat lain sesudah pending dibuat.
        $warga->update(['password' => Hash::make('KataSandi-Lain-456!')]);

        $this->post('/masuk/kode', ['kode' => $kode, 'guard' => 'web'])
            ->assertRedirect(route('auth.login'));
        $this->assertGuest();
    }

    public function test_m3_kirim_ulang_gagal_smtp_jujur_dan_kode_lama_tetap_bisa_dipakai(): void
    {
        Mail::fake();
        $this->warga();
        $this->loginWarga();
        $kodeLama = $this->kodeTerakhir();
        $kedaluwarsaAwal = session('masuk_pending')['web']['kedaluwarsa'];

        RateLimiter::clear('kode-masuk-kirim-ulang-jeda:warga@contoh.id');
        Mail::shouldReceive('to')->once()->andThrow(new \Exception('SMTP tidak terjangkau'));

        $this->post('/masuk/kode/kirim-ulang', ['guard' => 'web'])
            ->assertSessionHasErrors('kode');
        $this->assertStringContainsString('gagal dikirim', session('errors')->first('kode'));
        $this->assertSame($kedaluwarsaAwal, session('masuk_pending')['web']['kedaluwarsa']);

        // Kode lama yang masih berlaku dipulihkan, bukan ikut hangus.
        $this->post('/masuk/kode', ['kode' => $kodeLama, 'guard' => 'web'])
            ->assertRedirect();
        $this->assertAuthenticated();
    }

    // ---- r02: prune ----------------------------------------------------

    public function test_r02_prune_menghapus_kode_masuk_kedaluwarsa_dan_hangus(): void
    {
        LoginVerificationCode::create([
            'email' => 'kedaluwarsa@contoh.id', 'code_hash' => Hash::make('111111'),
            'expires_at' => now()->subMinute(), 'attempts' => 0, 'used_at' => null,
        ]);
        LoginVerificationCode::create([
            'email' => 'hangus@contoh.id', 'code_hash' => Hash::make('222222'),
            'expires_at' => now()->addMinutes(10), 'attempts' => 5, 'used_at' => now(),
        ]);
        LoginVerificationCode::create([
            'email' => 'berlaku@contoh.id', 'code_hash' => Hash::make('333333'),
            'expires_at' => now()->addMinutes(10), 'attempts' => 1, 'used_at' => null,
        ]);

        $this->artisan('audit-log:prune')->assertExitCode(0);

        $this->assertDatabaseMissing('login_verification_codes', ['email' => 'kedaluwarsa@contoh.id']);
        $this->assertDatabaseMissing('login_verification_codes', ['email' => 'hangus@contoh.id']);
        $this->assertDatabaseHas('login_verification_codes', ['email' => 'berlaku@contoh.id']);
    }

    // ---- r04: audit kode admin hangus ----------------------------------

    public function test_r04_kode_masuk_admin_hangus_tercatat_di_riwayat_audit(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $warga = $this->warga();
        $layanan = app(KodeMasukService::class);

        foreach ([$admin, $warga] as $user) {
            $layanan->kirimDenganHasil($user);
            $salah = $this->kodeSalah($this->kodeTerakhir());
            for ($i = 0; $i < 5; $i++) {
                $this->assertFalse($layanan->periksa($user->email, $salah));
            }
        }

        $this->assertSame(1, AdminAuditLog::where('aksi', 'kode_masuk_admin_hangus')->count());
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'kode_masuk_admin_hangus',
        ]);
    }

    // ---- r06: kode lama + pending per guard ----------------------------

    public function test_r06_login_ulang_tidak_membunuh_kode_yang_masih_berlaku(): void
    {
        Mail::fake();
        $warga = $this->warga();
        $layanan = app(KodeMasukService::class);

        $this->assertSame(KodeMasukService::HASIL_TERKIRIM, $layanan->kirimDenganHasil($warga));
        $kode = $this->kodeTerakhir();

        // Browser/tab kedua login lagi: tidak ada email baru, kode
        // pertama tetap bisa ditebus.
        $this->assertSame(KodeMasukService::HASIL_MASIH_BERLAKU, $layanan->kirimDenganHasil($warga));
        Mail::assertSentCount(1);
        $this->assertTrue($layanan->periksa($warga->email, $kode));
    }

    public function test_r06_pending_warga_dibuang_saat_admin_masuk_tanpa_kode(): void
    {
        // ZIP #106: admin masuk tanpa kode; pending kode warga di
        // sesi yang sama dibuang supaya tidak bisa ditebus dari
        // sesi admin.
        Mail::fake();
        $this->warga();
        $admin = $this->admin();

        $this->loginWarga();
        $kodeWarga = $this->kodeTerakhir();
        $this->assertArrayHasKey('web', session('masuk_pending'));

        $this->post('/admin/login', [
            'email' => 'admin@contoh.id',
            'password' => 'KataSandi-Kuat-123!',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertNull(session('masuk_pending'));

        // Kode warga lama tidak bisa ditebus lagi.
        $this->post('/masuk/kode', ['kode' => $kodeWarga, 'guard' => 'web'])
            ->assertRedirect(route('auth.login'));
        $this->assertGuest('web');
    }
}
