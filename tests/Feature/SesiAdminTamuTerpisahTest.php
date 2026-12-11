<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OtpSender;
use Database\Seeders\AdminSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * H10-08/S-18/S-10 — sesi admin dan sesi tamu dipisah (2026-12-07).
 *
 * Masalah lama: sesi admin (login hanya lewat guard 'admin') dan
 * sesi tamu (flag verifikasi Riwayat Saya) sama-sama menyimpan
 * user_id NULL di tabel sessions, dan reset kata sandi warga +
 * ganti kata sandi admin menghapus SEMUA baris NULL — admin dan
 * tamu ikut terlempar tanpa alasan.
 *
 * Perilaku baru yang dikunci di sini:
 * - reset kata sandi WARGA hanya mencabut sesi milik warga itu
 *   (user_id = id warga, plus sesi guard admin milik warga itu
 *   sendiri bila ia juga pemegang akun admin);
 * - ganti kata sandi ADMIN mencabut SEMUA sesi admin (keputusan
 *   user 2026-12-07 "semua admin keluar": sesi admin milik admin
 *   itu di perangkat lain, sesi admin LAIN, plus sesi guard web
 *   miliknya), bukan sesi tamu; sesi berjalan pengganti kata sandi
 *   tetap hidup;
 * - sesi yang payload-nya tidak bisa di-decode: ganti kata sandi
 *   admin MENGHAPUSNYA (fail-closed — lihat AdminController);
 *   reset warga pun MENGHAPUSNYA sejak R-3 (8 Des 2026, disamakan
 *   dengan sisi admin — sebelumnya reset warga TIDAK menyentuhnya).
 *
 * Driver sesi di sini DIPAKSA 'database' seperti produksi
 * (phpunit.xml memakai 'array', yang tidak pernah menulis baris
 * sessions). Baris "perangkat lain" dibuat dengan payload yang
 * bentuknya PERSIS seperti produksi — base64_encode(encrypt(JSON
 * atribut)) — supaya decoder di controller diuji terhadap format
 * yang sebenarnya, bukan payload karangan.
 */
class SesiAdminTamuTerpisahTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL_WARGA = 'warga@example.com';

    private const WA_WARGA = '081234567890';

    private const SANDI_LAMA = 'LamaKuat123!x';

    private const SANDI_BARU = 'BaruKuat123!x';

    private const SANDI_ADMIN = 'admin123';

    private const SANDI_ADMIN_BARU = 'KataSandiBaru123!@#';

    protected function setUp(): void
    {
        parent::setUp();

        // Driver sesi database seperti produksi — tanpa ini tidak
        // ada baris sessions yang bisa diperiksa.
        config(['session.driver' => 'database']);

        $this->app->bind(OtpSender::class, SesiFakeOtpSender::class);
        SesiFakeOtpSender::$lastOtp = null;

        $warga = User::factory()->create([
            'email' => self::EMAIL_WARGA,
            'password' => self::SANDI_LAMA,
        ]);
        $warga->whatsapp = self::WA_WARGA;
        $warga->save();
    }

    // ---------- Pembantu: payload produksi ----------

    /**
     * Kunci guard di payload sesi, seperti yang ditulis framework:
     * 'login_{guard}_{sha1(SessionGuard::class)}'.
     */
    private function kunciLogin(string $guard): string
    {
        return 'login_'.$guard.'_'.sha1(SessionGuard::class);
    }

    /**
     * Enkode atribut sesi PERSIS seperti produksi: JSON lalu
     * encrypt (session.encrypt=true) lalu base64 — sama seperti
     * EncryptedStore + DatabaseSessionHandler menulisnya.
     */
    private function enkodePayload(array $atribut): string
    {
        return base64_encode(app('encrypter')->encrypt(json_encode($atribut)));
    }

    /** Decode payload satu baris sessions (cermin decoder controller). */
    private function dekodePayload(string $payload): ?array
    {
        $mentah = base64_decode($payload, true);

        if ($mentah === false) {
            return null;
        }

        try {
            $teks = app('encrypter')->decrypt($mentah);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($teks)) {
            return null;
        }

        $atribut = json_decode($teks, true);

        return is_array($atribut) ? $atribut : null;
    }

    private function sisipkanSesi(string $id, ?int $userId, array $atribut): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'perangkat-lain',
            'payload' => $this->enkodePayload($atribut),
            'last_activity' => now()->timestamp,
        ]);
    }

    /** Sesi tamu: hanya flag verifikasi Riwayat Saya, tanpa kunci login. */
    private function sisipkanSesiTamu(string $id, string $kode = 'LC-TEST123'): void
    {
        $this->sisipkanSesi($id, null, [
            '_token' => Str::random(40),
            'riwayat_verified:'.$kode => true,
            'riwayat_verified_at:'.$kode => now()->timestamp,
        ]);
    }

    /** Sesi guard admin milik $adminId di "perangkat lain". */
    private function sisipkanSesiAdmin(string $id, int $adminId): void
    {
        $this->sisipkanSesi($id, null, [
            '_token' => Str::random(40),
            $this->kunciLogin('admin') => $adminId,
            'sesi_admin' => true,
        ]);
    }

    /** Sesi guard web milik $userId di "perangkat lain". */
    private function sisipkanSesiWeb(string $id, int $userId): void
    {
        $this->sisipkanSesi($id, $userId, [
            '_token' => Str::random(40),
            $this->kunciLogin('web') => $userId,
        ]);
    }

    /** Cari id baris sessions yang payload-nya memuat login_admin = $adminId. */
    private function cariIdSesiAdmin(int $adminId): ?string
    {
        foreach (DB::table('sessions')->get(['id', 'payload']) as $row) {
            $atribut = $this->dekodePayload((string) $row->payload);

            if ($atribut !== null && ($atribut[$this->kunciLogin('admin')] ?? null) === $adminId) {
                return $row->id;
            }
        }

        return null;
    }

    // ---------- Pembantu: alur HTTP ----------

    private function buatAdmin(string $email = 'admin@lampungcare.local'): User
    {
        $this->seed([AdminSeeder::class]);
        $admin = User::where('email', $email)->first();
        $admin->update(['password' => Hash::make(self::SANDI_ADMIN)]);

        return $admin;
    }

    /** Login admin LEWAT HTTP (bukan actingAs) — menulis baris sesi sungguhan. */
    private function loginAdminHttp(): User
    {
        $admin = $this->buatAdmin();

        // ZIP #106: admin masuk tanpa kode, langsung Dashboard.
        \Illuminate\Support\Facades\Mail::fake();
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => self::SANDI_ADMIN,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertRedirect(route('admin.dashboard'));

        return $admin;
    }

    /**
     * Simulasi "browser lain": buang atribut sesi di memori supaya
     * request berikutnya mendapat id sesi baru yang kosong — persis
     * seperti browser yang belum pernah membuka situs ini. Baris
     * sesi browser sebelumnya TETAP ada di tabel sessions.
     */
    private function gantiKeBrowserBaru(): void
    {
        $this->app['session.store']->flush();
    }

    /** Lanjutkan sesi browser dengan id tertentu (lewat cookie sesi). */
    private function lanjutkanSesi(string $sessionId): void
    {
        $this->app['session.store']->flush();
        $this->withCookie(config('session.cookie'), $sessionId);
    }

    /** Alur reset kata sandi warga lengkap (minta OTP lalu ganti). */
    private function resetKataSandiWarga(string $email = self::EMAIL_WARGA, string $wa = self::WA_WARGA): void
    {
        $this->post('/lupa-kata-sandi/minta-kode', [
            'email' => $email,
            'whatsapp' => $wa,
            'captcha' => $this->captchaJawaban('/lupa-kata-sandi?ulang=1'),
        ])->assertRedirect(route('password.request'))
            ->assertSessionHas('password_reset_email', $email);

        $this->assertNotNull(SesiFakeOtpSender::$lastOtp);

        $this->post('/lupa-kata-sandi', [
            'otp' => SesiFakeOtpSender::$lastOtp,
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ])->assertRedirect(route('auth.login'));
    }

    // ---------- (6) Format payload: login admin menulis penanda ----------

    public function test_login_admin_menulis_penanda_dan_kunci_guard_di_payload(): void
    {
        $admin = $this->loginAdminHttp();

        $idSesi = $this->cariIdSesiAdmin($admin->id);
        $this->assertNotNull($idSesi, 'Tidak ada baris sessions untuk login admin.');

        $row = DB::table('sessions')->where('id', $idSesi)->first();
        // Sesi admin menyimpan user_id NULL (guard default 'web').
        $this->assertNull($row->user_id);

        $atribut = $this->dekodePayload((string) $row->payload);
        $this->assertNotNull($atribut, 'Payload sesi admin harus bisa di-decode.');
        $this->assertSame($admin->id, $atribut[$this->kunciLogin('admin')] ?? null);
        $this->assertTrue($atribut['sesi_admin'] ?? null);
    }

    // ---------- (a) Reset warga TIDAK mengeluarkan admin di browser lain ----------

    public function test_reset_kata_sandi_warga_tidak_menghapus_sesi_admin_di_browser_lain(): void
    {
        $admin = $this->loginAdminHttp();
        $idSesiAdmin = $this->cariIdSesiAdmin($admin->id);
        $this->assertNotNull($idSesiAdmin);

        // Warga mereset dari browser lain (sesi baru yang kosong).
        $this->gantiKeBrowserBaru();
        $this->resetKataSandiWarga();

        // Baris sesi admin di browser lain UTUH — termasuk isinya.
        $this->assertDatabaseHas('sessions', ['id' => $idSesiAdmin]);
        $row = DB::table('sessions')->where('id', $idSesiAdmin)->first();
        $atribut = $this->dekodePayload((string) $row->payload);
        $this->assertSame($admin->id, $atribut[$this->kunciLogin('admin')] ?? null);

        // Dan sesi itu MASIH BISA DIPAKAI: admin kembali ke dasbor
        // tanpa login ulang.
        $this->lanjutkanSesi($idSesiAdmin);
        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    // ---------- (b) Reset warga TIDAK menghapus flag verifikasi Riwayat tamu ----------

    public function test_reset_kata_sandi_warga_tidak_menghapus_flag_verifikasi_riwayat_tamu(): void
    {
        $idSesiTamu = Str::random(40);
        $this->sisipkanSesiTamu($idSesiTamu);
        $payloadSebelum = DB::table('sessions')->where('id', $idSesiTamu)->value('payload');

        $this->resetKataSandiWarga();

        // Baris sesi tamu UTUH — payload-nya tidak berubah sedikit pun.
        $this->assertDatabaseHas('sessions', ['id' => $idSesiTamu]);
        $this->assertSame(
            $payloadSebelum,
            DB::table('sessions')->where('id', $idSesiTamu)->value('payload')
        );

        $atribut = $this->dekodePayload((string) $payloadSebelum);
        $this->assertTrue($atribut['riwayat_verified:LC-TEST123'] ?? null);
    }

    // ---------- (d) Reset warga TETAP mencabut sesi web warga di perangkat lain ----------

    public function test_reset_kata_sandi_warga_tetap_mencabut_sesi_web_warga_di_perangkat_lain(): void
    {
        $warga = User::where('email', self::EMAIL_WARGA)->first();
        $wargaLain = User::factory()->create(['email' => 'lain@example.com']);

        $idSesiWarga = Str::random(40);
        $idSesiWargaLain = Str::random(40);
        $this->sisipkanSesiWeb($idSesiWarga, $warga->id);
        $this->sisipkanSesiWeb($idSesiWargaLain, $wargaLain->id);

        $this->resetKataSandiWarga();

        $this->assertDatabaseMissing('sessions', ['id' => $idSesiWarga]);
        $this->assertDatabaseHas('sessions', ['id' => $idSesiWargaLain]);
        $this->assertTrue(Hash::check(self::SANDI_BARU, $warga->fresh()->password));
    }

    // ---------- (5) Reset warga mencabut sesi admin MILIK warga itu sendiri ----------

    public function test_reset_kata_sandi_warga_mencabut_sesi_admin_milik_warga_itu_sendiri(): void
    {
        // Warga ini juga pemegang akun admin (satu baris users bisa
        // berrole admin) dan mereset lewat alur OTP warga.
        $admin = User::factory()->create([
            'email' => 'admin-reset@example.com',
            'password' => self::SANDI_LAMA,
        ]);
        $admin->role = 'admin';
        $admin->whatsapp = '081299988877';
        $admin->save();

        $idSesiAdminMiliknya = Str::random(40);
        $idSesiTamu = Str::random(40);
        $this->sisipkanSesiAdmin($idSesiAdminMiliknya, $admin->id);
        $this->sisipkanSesiTamu($idSesiTamu);

        $this->resetKataSandiWarga('admin-reset@example.com', '081299988877');

        // Sesi admin MILIKNYA dicabut — sesi tamu dibiarkan hidup.
        $this->assertDatabaseMissing('sessions', ['id' => $idSesiAdminMiliknya]);
        $this->assertDatabaseHas('sessions', ['id' => $idSesiTamu]);
    }

    // ---------- (c) Ganti kata sandi admin mengeluarkan SEMUA admin lain ----------

    public function test_ganti_kata_sandi_admin_mengeluarkan_semua_admin_lain_tapi_bukan_tamu(): void
    {
        $admin = $this->loginAdminHttp();
        $adminLain = User::factory()->create(['email' => 'admin-lain@example.com']);
        $adminLain->role = 'admin';
        $adminLain->save();
        $warga = User::where('email', self::EMAIL_WARGA)->first();

        $idSesiAdminLain = Str::random(40);
        $idSesiTamu = Str::random(40);
        $idSesiAdminOrangLain = Str::random(40);
        $idSesiWebWarga = Str::random(40);
        $idSesiRusak = Str::random(40);
        $this->sisipkanSesiAdmin($idSesiAdminLain, $admin->id);
        $this->sisipkanSesiTamu($idSesiTamu);
        $this->sisipkanSesiAdmin($idSesiAdminOrangLain, $adminLain->id);
        $this->sisipkanSesiWeb($idSesiWebWarga, $warga->id);
        // Payload rusak (tidak bisa di-decode) — fail-closed: ikut dihapus.
        DB::table('sessions')->insert([
            'id' => $idSesiRusak,
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'perangkat-lain',
            'payload' => 'x',
            'last_activity' => now()->timestamp,
        ]);

        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI_ADMIN,
            'password' => self::SANDI_ADMIN_BARU,
            'password_confirmation' => self::SANDI_ADMIN_BARU,
        ])->assertRedirect()->assertSessionHas('success');

        // Sesi admin MILIK admin ini di perangkat lain DICABUT...
        $this->assertDatabaseMissing('sessions', ['id' => $idSesiAdminLain]);
        // ...termasuk baris yang payload-nya tidak bisa di-decode
        // (fail-closed — tidak bisa dibuktikan itu sesi tamu).
        $this->assertDatabaseMissing('sessions', ['id' => $idSesiRusak]);
        // ...DAN sesi admin ORANG LAIN ikut DICABUT (keputusan user
        // 2026-12-07 "semua admin keluar") — sementara sesi tamu
        // dan sesi web warga TIDAK tersentuh.
        $this->assertDatabaseMissing('sessions', ['id' => $idSesiAdminOrangLain]);
        $this->assertDatabaseHas('sessions', ['id' => $idSesiTamu]);
        $this->assertDatabaseHas('sessions', ['id' => $idSesiWebWarga]);

        // Kata sandi berubah dan admin tetap login di sesi berjalan.
        $this->assertTrue(Hash::check(self::SANDI_ADMIN_BARU, $admin->fresh()->password));
        $this->get('/admin')->assertOk();
    }

    // ---------- Ganti kata sandi admin mencabut sesi web milik admin itu ----------

    public function test_ganti_kata_sandi_admin_mencabut_sesi_web_milik_admin_itu(): void
    {
        $admin = $this->loginAdminHttp();

        $idSesiWebAdmin = Str::random(40);
        $this->sisipkanSesiWeb($idSesiWebAdmin, $admin->id);

        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI_ADMIN,
            'password' => self::SANDI_ADMIN_BARU,
            'password_confirmation' => self::SANDI_ADMIN_BARU,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('sessions', ['id' => $idSesiWebAdmin]);
    }
}

class SesiFakeOtpSender implements OtpSender
{
    public static ?string $lastOtp = null;

    public function send(string $whatsapp, string $otp, string $email): bool
    {
        self::$lastOtp = $otp;

        return true;
    }
}
