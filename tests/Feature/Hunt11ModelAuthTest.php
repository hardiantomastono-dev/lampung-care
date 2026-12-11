<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use App\Services\OtpSender;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 11 — KELOMPOK B "Model + auth":
 * H11-02 (normalisasi '62'+'00...'), H11-03 (fail-safe dekripsi
 * users.whatsapp), H11-08 (batas global OTP hanya bila cocok),
 * H11-09 (updateEmail lowercase+trim sebelum unique),
 * R11-09 ($hidden User + Report), R11-10 (regenerate di
 * updatePassword), R11-12 (reset kata sandi tanpa login-sementara
 * guard admin), R11-13 (log login warga sukses).
 */
class Hunt11ModelAuthTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const EMAIL = 'warga@example.com';

    private const WA = '081234567890';

    private const SANDI_LAMA = 'LamaKuat123!x';

    private const SANDI_BARU = 'BaruKuat123!x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');

        $this->app->bind(OtpSender::class, Hunt11FakeOtpSender::class);
        Hunt11FakeOtpSender::$lastOtp = null;
    }

    private function buatWarga(string $email = self::EMAIL, string $wa = self::WA): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'password' => self::SANDI_LAMA,
        ]);
        $user->whatsapp = $wa;
        $user->save();

        return $user;
    }

    private function loginAdmin(): User
    {
        $this->seed([AdminSeeder::class]);
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $admin->update(['password' => Hash::make('admin123')]);

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    /**
     * POST minta-kode dari satu IP (REMOTE_ADDR) — tiap percobaan
     * memakai IP berbeda supaya ember per-(email, IP) dan throttle
     * route tidak ikut mengunci, sehingga yang diukur benar-benar
     * penghitung GLOBAL per email (H11-08).
     */
    private function mintaKodeDariIp(string $ip, array $overrides = [])
    {
        return $this->call('POST', '/lupa-kata-sandi/minta-kode', array_merge([
            'email' => self::EMAIL,
            'whatsapp' => self::WA,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ], $overrides), [], [], ['REMOTE_ADDR' => $ip]);
    }

    /** Alur reset lengkap (minta OTP lalu ganti kata sandi) untuk warga. */
    private function resetKataSandiWarga(): void
    {
        $this->mintaKodeDariIp('127.0.0.99')
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('password_reset_email', self::EMAIL);

        $this->assertNotNull(Hunt11FakeOtpSender::$lastOtp);

        $this->post('/lupa-kata-sandi', [
            'otp' => Hunt11FakeOtpSender::$lastOtp,
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ])->assertRedirect(route('auth.login'));
    }

    // ---------- H11-02: normalisasi '62' + '00...' ----------

    public function test_normalisasi_wa_62_dobel_nol_kanonis(): void
    {
        // '62' + '00...' (dua nol atau lebih) sebelumnya pecah
        // menjadi '00812...' / '000812...' dengan hash berbeda.
        $this->assertSame('081234567890', Report::normalisasiWa('081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('6281234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('+6281234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('62081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('620081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('6200081234567890'));
        $this->assertSame('081234567890', Report::normalisasiWa('+6200081234567890'));

        $hash = Report::hashWa('081234567890');
        foreach (['6281234567890', '+6281234567890', '62081234567890', '620081234567890', '6200081234567890'] as $bentuk) {
            $this->assertSame($hash, Report::hashWa($bentuk), "Hash bentuk {$bentuk} harus sama.");
        }

        // Nomor lain tetap berbeda.
        $this->assertNotSame($hash, Report::hashWa('081299988877'));
        $this->assertNotSame($hash, Report::hashWa('620081299988877'));
    }

    public function test_batas_harian_wa_bentuk_62_dobel_nol_ikut_terhitung(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 5 laporan dengan WA '081234567890' (batas harian per WA = 5).
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Jalan rusak parah laporan ke-{$i}",
                'reporter_wa' => '081234567890',
            ]))->assertStatus(302);
        }

        $this->assertSame(5, Report::count());

        // Nomor SAMA dalam bentuk '62'+'00...' ikut kena batas (429),
        // bukan lolos sebagai nomor baru.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan 62008',
            'reporter_wa' => '620081234567890',
        ]))->assertStatus(429);

        $this->assertSame(5, Report::count());

        // WA yang benar-benar lain masih bisa melapor.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan WA lain',
            'reporter_wa' => '081299988877',
        ]))->assertStatus(302);

        $this->assertSame(6, Report::count());
    }

    // ---------- H11-03: fail-safe dekripsi users.whatsapp ----------

    public function test_whatsapp_rusak_dibaca_null_bukan_throw(): void
    {
        $user = $this->buatWarga();

        // Rusak ciphertext langsung di DB (simulasi data korup /
        // APP_KEY berubah).
        DB::table('users')->where('id', $user->id)->update([
            'whatsapp' => 'bukan-ciphertext-valid',
        ]);

        // Akses TIDAK throw; nilai korup dibaca sebagai kosong.
        $this->assertNull(User::find($user->id)->whatsapp);

        // Menyimpan ulang tidak mengenkripsi-ulang sampah itu.
        $rusak = User::find($user->id);
        $rusak->name = 'Nama Baru';
        $rusak->save();

        $this->assertNull(User::find($user->id)->whatsapp);
    }

    public function test_minta_otp_dengan_whatsapp_rusak_respons_generik_bukan_500(): void
    {
        $user = $this->buatWarga();

        DB::table('users')->where('id', $user->id)->update([
            'whatsapp' => 'bukan-ciphertext-valid',
        ]);

        // Akun korup diperlakukan sebagai "data tidak cocok": pesan
        // sukses generik yang sama, TANPA OTP dibuat, TANPA 500.
        $this->mintaKodeDariIp('127.0.0.100')
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertNull(Hunt11FakeOtpSender::$lastOtp);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => self::EMAIL]);

        // Akun SEHAT lain tetap bisa minta OTP seperti biasa.
        $this->buatWarga('sehat@example.com', '081299988877');
        $this->call('POST', '/lupa-kata-sandi/minta-kode', [
            'email' => 'sehat@example.com',
            'whatsapp' => '081299988877',
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ], [], [], ['REMOTE_ADDR' => '127.0.0.101'])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('password_reset_email', 'sehat@example.com');

        $this->assertNotNull(Hunt11FakeOtpSender::$lastOtp);
    }

    // ---------- H11-08: batas global OTP hanya bila cocok ----------

    public function test_wa_salah_tidak_menghabiskan_kuota_global_korban(): void
    {
        $this->buatWarga();

        // 9 percobaan dengan WA SALAH dari IP berbeda: penghitung
        // global TIDAK boleh terisi (bila terisi, percobaan ke-10
        // yang benar akan kena lockout global).
        for ($i = 1; $i <= 9; $i++) {
            $this->mintaKodeDariIp("10.0.0.{$i}", ['whatsapp' => '089999999999'])
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
                ->assertSessionMissing('password_reset_email');
        }

        $this->assertSame(0, RateLimiter::attempts('reset-otp-global:'.self::EMAIL));
        $this->assertNull(Hunt11FakeOtpSender::$lastOtp);

        // Percobaan ke-10 dengan WA BENAR tetap berhasil (OTP dibuat).
        $this->mintaKodeDariIp('10.0.0.99')
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('password_reset_email', self::EMAIL);

        $this->assertNotNull(Hunt11FakeOtpSender::$lastOtp);
        $this->assertSame(1, RateLimiter::attempts('reset-otp-global:'.self::EMAIL));
    }

    public function test_wa_benar_tetap_menghitung_kuota_global(): void
    {
        $this->buatWarga();

        // 9 percobaan dengan WA BENAR dari IP berbeda: semuanya
        // berhasil dan mengisi penghitung global sampai 9.
        for ($i = 1; $i <= 9; $i++) {
            $this->mintaKodeDariIp("10.1.0.{$i}")
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('password_reset_email', self::EMAIL);
        }

        $this->assertSame(9, RateLimiter::attempts('reset-otp-global:'.self::EMAIL));
        $otpKesembilan = Hunt11FakeOtpSender::$lastOtp;
        $this->assertNotNull($otpKesembilan);

        // Percobaan ke-10 yang benar kena batas global: error lockout
        // (bukan redirect sukses) dan TIDAK ada OTP baru yang dibuat.
        $this->mintaKodeDariIp('10.1.0.99')
            ->assertSessionHasErrors('email');

        $this->assertSame($otpKesembilan, Hunt11FakeOtpSender::$lastOtp);
        $this->assertSame(10, RateLimiter::attempts('reset-otp-global:'.self::EMAIL));
    }

    public function test_respons_tidak_cocok_tetap_generik_setelah_perbaikan_global(): void
    {
        // Anti-enumerasi dipertahankan: email tak dikenal dan WA tak
        // cocok mendapat respons yang PERSIS SAMA dengan yang cocok
        // (redirect + pesan status yang sama, tanpa OTP).
        $this->mintaKodeDariIp('10.2.0.1', [
            'email' => 'tidakada@example.com',
            'whatsapp' => '089999999999',
        ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku 10 menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah 5 kali salah memasukkan.')
            ->assertSessionMissing('password_reset_email');

        $this->assertNull(Hunt11FakeOtpSender::$lastOtp);
        $this->assertDatabaseMissing('password_reset_otps', ['email' => 'tidakada@example.com']);
    }

    // ---------- H11-09: updateEmail lowercase+trim sebelum unique ----------

    public function test_update_email_kapitalisasi_akun_lain_ditolak_validasi_bukan_500(): void
    {
        $warga = User::factory()->create(['email' => 'warga@contoh.id']);
        $warga->role = 'warga';
        $warga->save();

        $admin = $this->loginAdmin();

        $this->post(route('admin.settings.email'), [
            'email' => '  WARGA@CONTOH.ID  ',
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('email');

        // Email admin TIDAK berubah dan akun warga utuh.
        $this->assertSame('admin@lampungcare.local', $admin->fresh()->email);
        $this->assertNotNull(User::where('email', 'warga@contoh.id')->first());
    }

    public function test_update_email_baru_kapital_disimpan_huruf_kecil(): void
    {
        $admin = $this->loginAdmin();

        // S-2 (Hunt 17): POST hanya MEMINTA ganti email — email belum
        // berubah sampai tautan konfirmasi diklik.
        $this->post(route('admin.settings.email'), [
            'email' => 'Admin.Baru@LampungCare.Local',
            'current_password' => 'admin123',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('admin@lampungcare.local', $admin->fresh()->email);

        // Klik tautan konfirmasi (email baru dinormalisasi huruf kecil).
        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin.baru@lampungcare.local']
        );
        $this->get($tautan)->assertRedirect();

        $this->assertSame('admin.baru@lampungcare.local', $admin->fresh()->email);
    }

    // ---------- R11-09: $hidden User + Report ----------

    public function test_hidden_user_dan_report_tidak_terserialisasi(): void
    {
        $this->assertContains('whatsapp', (new User)->getHidden());
        $this->assertContains('password', (new User)->getHidden());
        $this->assertContains('remember_token', (new User)->getHidden());

        $user = $this->buatWarga();
        $arrayUser = $user->fresh()->toArray();
        $this->assertArrayNotHasKey('whatsapp', $arrayUser);
        $this->assertArrayNotHasKey('password', $arrayUser);
        $this->assertArrayNotHasKey('remember_token', $arrayUser);
        $this->assertStringNotContainsString('081234567890', $user->fresh()->toJson());

        $this->assertContains('reporter_name', (new Report)->getHidden());
        $this->assertContains('reporter_wa', (new Report)->getHidden());
        $this->assertContains('reporter_wa_hash', (new Report)->getHidden());

        $report = $this->createReport([
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ]);
        $arrayReport = $report->fresh()->toArray();
        $this->assertArrayNotHasKey('reporter_name', $arrayReport);
        $this->assertArrayNotHasKey('reporter_wa', $arrayReport);
        $this->assertArrayNotHasKey('reporter_wa_hash', $arrayReport);
        $this->assertStringNotContainsString('081234567890', $report->fresh()->toJson());
        $this->assertStringNotContainsString('Budi Santoso', $report->fresh()->toJson());

        // Field publik tetap terserialisasi normal.
        $this->assertArrayHasKey('title', $arrayReport);
        $this->assertArrayHasKey('email', $arrayUser);
    }

    // ---------- R11-10: regenerate di updatePassword ----------

    public function test_update_password_admin_meregenerasi_sesi(): void
    {
        $admin = $this->loginAdmin();

        $this->get('/admin/pengaturan')->assertOk();
        $idSebelum = session()->getId();
        $this->assertNotEmpty($idSebelum);

        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'KataSandiBaru123!@#',
            'password_confirmation' => 'KataSandiBaru123!@#',
        ])->assertRedirect()->assertSessionHas('success');

        // ID sesi berubah (regenerate) — sesi lama tidak bisa dipakai lagi.
        $this->assertNotSame($idSebelum, session()->getId());

        // Kata sandi benar-benar berubah dan admin tetap login.
        $this->assertTrue(Hash::check('KataSandiBaru123!@#', $admin->fresh()->password));
        $this->get('/admin')->assertOk();
    }

    // ---------- R11-12: reset kata sandi tanpa login-sementara guard admin ----------

    public function test_reset_kata_sandi_tidak_melogout_admin_di_browser_yang_sama(): void
    {
        $warga = $this->buatWarga();
        $admin = $this->loginAdmin();

        // Sesi lain milik warga (perangkat lain) + sesi milik warga
        // lain — keduanya berupa baris di tabel sessions.
        $sesiWargaLain = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $sesiWargaLain,
            'user_id' => $warga->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'perangkat-lain',
            'payload' => 'sesi-warga-lain',
            'last_activity' => time(),
        ]);

        $wargaLain = User::factory()->create(['email' => 'lain@example.com']);
        $sesiWargaKedua = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $sesiWargaKedua,
            'user_id' => $wargaLain->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'perangkat-lain',
            'payload' => 'sesi-warga-kedua',
            'last_activity' => time(),
        ]);

        $tokenSebelum = $warga->remember_token;

        $this->resetKataSandiWarga();

        // Kata sandi warga berubah dan remember_token dirotasi
        // (cookie "ingat saya" perangkat lain mati).
        $this->assertTrue(Hash::check(self::SANDI_BARU, $warga->fresh()->password));
        $this->assertNotSame($tokenSebelum, $warga->fresh()->remember_token);

        // Sesi warga di perangkat lain DICABUT...
        $this->assertDatabaseMissing('sessions', ['id' => $sesiWargaLain]);
        // ...sementara sesi warga LAIN tidak tersentuh.
        $this->assertDatabaseHas('sessions', ['id' => $sesiWargaKedua]);

        // Admin yang login di browser yang sama TIDAK ter-logout.
        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($admin, 'admin');

        // Warga tetap belum login di guard mana pun sesudah reset.
        $this->assertGuest('web');
    }

    public function test_reset_kata_sandi_tanpa_admin_tidak_meninggalkan_sesi_admin(): void
    {
        $this->buatWarga();

        $this->resetKataSandiWarga();

        // Tidak ada sesi guard admin yang tertinggal untuk warga
        // (trik login-sementara sudah dicabut).
        $this->assertGuest('admin');
        $this->assertGuest('web');
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    // ---------- R11-13: log login warga sukses ----------

    public function test_login_warga_sukses_dicatat_di_log(): void
    {
        $this->buatWarga();

        $handler = new TestHandler;
        Log::swap(new MonologLogger('test', [$handler]));

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => self::EMAIL,
            'password' => self::SANDI_LAMA,
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect(route('home'));

        $pesan = array_map(fn ($r) => $r['message'], $handler->getRecords());
        $this->assertContains('Login warga berhasil', $pesan);
    }

    public function test_login_warga_gagal_tidak_dicatat_sebagai_sukses(): void
    {
        $this->buatWarga();

        $handler = new TestHandler;
        Log::swap(new MonologLogger('test', [$handler]));

        $this->post('/masuk', [
            'email' => self::EMAIL,
            'password' => 'SalahKuat123!x',
            'captcha' => $this->captchaJawaban('/masuk'),
        ])->assertSessionHasErrors('email');

        $pesan = array_map(fn ($r) => $r['message'], $handler->getRecords());
        $this->assertNotContains('Login warga berhasil', $pesan);
        $this->assertContains('Login warga gagal', $pesan);
    }
}

/** Pengirim OTP palsu untuk test — menangkap OTP yang dikirim. */
class Hunt11FakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        self::$lastOtp = $otp;

        return true;
    }
}
