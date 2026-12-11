<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\OtpSender;
use App\Services\SimpleCaptcha;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 10 — KELOMPOK 4 (auth / config / routes / CSP / font):
 * S-06 (pesan captcha kedaluwarsa), S-15 (audit login/logout admin),
 * S-17 (config OTP), S-19 (throttle GET form), H10-R09 (auth:admin di
 * logout admin), H10-R01 (hash CSP --d:30ms), H10-R03 (fraunces.woff2
 * dihapus), H10-R06 (register tahan SMTP gagal).
 */
class Hunt10AuthConfigTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function admin(): User
    {
        return User::where('email', 'admin@lampungcare.local')->firstOrFail();
    }

    private function loginAdmin(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => 'admin@lampungcare.local',
            'password' => 'admin123',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]))->assertRedirect(route('admin.dashboard'));
    }

    private function mintaKode(array $overrides = [])
    {
        return $this->post('/lupa-kata-sandi/minta-kode', array_merge([
            'email' => 'warga@example.com',
            'whatsapp' => '081234567890',
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ], $overrides));
    }

    private function daftarPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Warga Baru',
            'email' => 'baru@example.com',
            'whatsapp' => '081234567890',
            'password' => 'KuatSekali123!x',
            'password_confirmation' => 'KuatSekali123!x',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ], $overrides);
    }

    // ---- S-06: pesan captcha kedaluwarsa dibedakan -----------------------

    public function test_riwayat_captcha_kedaluwarsa_menampilkan_pesan_kedaluwarsa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();
        $jawaban = $this->captchaJawaban('/riwayat');

        // Soal sudah lewat 10 menit, tapi jawabannya BENAR — pesannya
        // harus soal kedaluwarsa, bukan jawaban salah.
        $this->withSession(['captcha_kadaluarsa:riwayat' => now()->subMinute()->timestamp])
            ->post('/riwayat', [
                'kode' => $report->tracking_code,
                'wa' => '081234567890',
                'captcha' => $jawaban,
            ])->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_KEDALUWARSA]);
    }

    public function test_riwayat_captcha_salah_tetap_menampilkan_pesan_salah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();
        $benar = (int) $this->captchaJawaban('/riwayat');

        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '081234567890',
            'captcha' => (string) ($benar + 1),
        ])->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_SALAH]);
    }

    public function test_admin_login_captcha_kedaluwarsa_menampilkan_pesan_kedaluwarsa(): void
    {
        $jawaban = $this->captchaJawaban('/admin/login');

        $this->withSession(['captcha_kadaluarsa:admin-masuk' => now()->subMinute()->timestamp])
            ->post('/admin/login', [
                'email' => 'admin@lampungcare.local',
                'password' => 'admin123',
                'captcha' => $jawaban,
            ])->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_KEDALUWARSA]);
    }

    public function test_admin_login_captcha_salah_tetap_menampilkan_pesan_salah(): void
    {
        $benar = (int) $this->captchaJawaban('/admin/login');

        $this->post('/admin/login', [
            'email' => 'admin@lampungcare.local',
            'password' => 'admin123',
            'captcha' => (string) ($benar + 1),
        ])->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_SALAH]);
    }

    // ---- S-15: audit log mencatat login + logout admin -------------------

    public function test_login_admin_berhasil_dicatat_di_audit_log(): void
    {
        $this->loginAdmin();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $this->admin()->id,
            'aksi' => 'masuk_admin',
        ]);
    }

    public function test_logout_admin_dicatat_di_audit_log(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->post('/admin/logout')->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $this->admin()->id,
            'aksi' => 'keluar_admin',
        ]);
    }

    // ---- H10-R09: POST /admin/logout wajib auth:admin --------------------

    public function test_warga_tidak_bisa_memakai_logout_admin(): void
    {
        $warga = User::factory()->create(['email' => 'warga@example.com']);
        $this->actingAs($warga, 'web');

        // Warga login (guard web) adalah "tamu" bagi guard admin —
        // redirectGuestsTo (bootstrap/app.php) mengarahkan mereka ke
        // beranda, bukan ke login admin (perilaku lama EnsureAdmin).
        $this->post('/admin/logout')->assertRedirect('/admin/login'); // ZIP #129

        // Sesi warga TIDAK ikut di-invalidate.
        $this->assertAuthenticated('web');
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'keluar_admin']);
    }

    public function test_tamu_post_logout_admin_dialihkan_ke_login(): void
    {
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'keluar_admin']);
    }

    // ---- S-17: config OTP satu sumber kebenaran --------------------------

    public function test_config_otp_max_requests_per_hour_adalah_10(): void
    {
        $this->assertSame(10, config('otp.max_requests_per_hour'));
    }

    public function test_batas_otp_mengikuti_config_bukan_konstanta(): void
    {
        // Turunkan batas lewat config saja: bila controller masih
        // memakai konstanta lama, permintaan ke-2 akan lolos.
        config(['otp.max_requests_per_hour' => 2]);
        $this->app->bind(OtpSender::class, Hunt10FakeOtpSender::class);

        $user = User::factory()->create([
            'email' => 'warga@example.com',
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = '081234567890';
        $user->save();

        $this->mintaKode()->assertRedirect(route('password.request'));

        $this->mintaKode()->assertSessionHasErrors([
            'email' => 'Terlalu banyak permintaan kode OTP. Coba lagi setelah 15 menit.',
        ]);
    }

    // ---- S-19: throttle GET form ------------------------------------------

    /**
     * Enam GET form tetap bisa dibuka normal (tidak langsung 429).
     */
    public function test_enam_get_form_bisa_dibuka_normal(): void
    {
        // ZIP #104: form tamu dibuka sebelum masuk, form terkunci sesudah masuk.
        foreach (['/masuk', '/daftar', '/admin/login', '/lupa-kata-sandi'] as $url) {
            $this->get($url)->assertOk($url);
        }
        $this->masukSebagaiWarga();
        foreach (['/lapor', '/riwayat'] as $url) {
            $this->get($url)->assertOk($url);
        }
    }

    /**
     * Banjir GET /masuk: 60 pertama lolos, ke-61 ditolak 429.
     * (Kunci throttle:60,1 adalah domain+IP — satu ember per IP yang
     * dipakai bersama route lain berpola sama; tiap test memakai
     * aplikasi/cache segar, jadi banjir di sini tidak bocor ke test
     * lain.)
     */
    public function test_banjir_get_masuk_dibatasi_429(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->get('/masuk')->assertOk();
        }

        $this->get('/masuk')->assertStatus(429);
    }

    public function test_banjir_get_lapor_dibatasi_429(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 1; $i <= 60; $i++) {
            $this->get('/lapor')->assertOk();
        }

        $this->get('/lapor')->assertStatus(429);
    }

    // ---- H10-R01: hash CSP --d:30ms ---------------------------------------

    public function test_header_csp_memuat_hash_d_30ms(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Hash dihitung dari nilai atribut persis '--d:30ms'.
        $hash = 'sha256-'.base64_encode(hash('sha256', '--d:30ms', true));
        $this->assertSame('sha256-3LSt4sJYN3Mp0muhNaYKizG4ekssTAk5yWnOENienwg=', $hash);

        $csp = $this->get('/')->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString($hash, $csp);
    }

    // ---- H10-R03: fraunces.woff2 tidak dipakai ----------------------------

    public function test_fraunces_normal_tidak_ada_dan_tidak_direferensikan(): void
    {
        $this->assertFileDoesNotExist(public_path('fonts/fraunces.woff2'));
        // Varian italic yang DIPAKAI (Fraunces italic 600) tetap ada.
        $this->assertFileExists(public_path('fonts/fraunces-italic.woff2'));

        // Tidak ada lagi referensi ke file yang dihapus di bundle CSS.
        $this->assertStringNotContainsString('fraunces.woff2', file_get_contents(public_path('css/app.css')));
        $this->assertStringNotContainsString('fraunces.woff2', file_get_contents(public_path('css/public.css')));
    }

    // ---- H10-R06: register tahan SMTP gagal -------------------------------

    public function test_register_tetap_berhasil_bila_email_verifikasi_gagal(): void
    {
        // SMTP menunjuk ke port tertutup: koneksi langsung ditolak.
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 9,
            'mail.mailers.smtp.encryption' => null,
            'mail.mailers.smtp.username' => null,
            'mail.mailers.smtp.password' => null,
            'mail.mailers.smtp.timeout' => 5,
            // R-1: pad dimatikan supaya tes cepat — pad-nya sendiri
            // diuji Hunt17VerifikasiEmailDecoyTest.
            'otp.timing_delay_ms' => 0,
        ]);

        // R-1: cabang gagal-kirim kini membalas pesan sukses generik
        // yang SAMA seperti pendaftaran normal (bukan lagi pesan
        // "kode verifikasi gagal dikirim" yang membocorkan bahwa
        // email belum terdaftar saat SMTP down).
        $this->post('/daftar', $this->daftarPayload())
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');

        // Akun TETAP terbentuk meski email gagal.
        $this->assertDatabaseHas('users', ['email' => 'baru@example.com']);
    }

    public function test_register_normal_tetap_mengirim_pesan_sukses(): void
    {
        $this->post('/daftar', $this->daftarPayload())
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');

        $this->assertDatabaseHas('users', ['email' => 'baru@example.com']);
    }
}

/** Pengirim OTP palsu untuk test S-17 (selalu berhasil). */
class Hunt10FakeOtpSender implements OtpSender
{
    public function send(string $whatsapp, string $otp, string $email): bool
    {
        return true;
    }
}
