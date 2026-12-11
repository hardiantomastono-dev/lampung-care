<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\EmailVerificationCode;
use App\Models\LoginVerificationCode;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\KodeMasukService;
use App\Support\GerbangMasuk;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 22 worker A (auth/keamanan): M1 reservasi slot atomik, M6 pesan
 * pendaftaran jujur, M7 daftar/verifikasi saat login, M8 audit login
 * demo, M11+r03 reklaim, r05 prune kode, r07 audit lockout admin,
 * r10 intended daftar putih, r12 must_change GET/POST, r13 countdown +
 * kelayakan kode, r14 intended tidak hilang, r16 label audit jujur.
 */
class Hunt22AuthTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        config(['otp.timing_delay_ms' => 0]);
    }

    private function warga(array $tambahan = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'warga@contoh.id',
            'password' => Hash::make(self::SANDI),
        ], $tambahan));
    }

    private function admin(array $tambahan = []): User
    {
        $admin = User::factory()->create(array_merge([
            'email' => 'admin@contoh.id',
            'password' => Hash::make(self::SANDI),
        ], $tambahan));
        $admin->role = 'admin';
        $admin->is_super_admin = true;
        $admin->save();

        return $admin;
    }

    private function loginWarga(string $email, string $sandi, string $ip = '203.0.113.10')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/masuk', [
                'email' => $email,
                'password' => $sandi,
                'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
            ]);
    }

    private function loginAdmin(string $email, string $sandi, string $ip = '203.0.113.20')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/admin/login', [
                'email' => $email,
                'password' => $sandi,
                'captcha' => $this->captchaJawaban('/admin/login'),
            ]);
    }

    // ---------- M1: reservasi slot kirim kode ----------

    public function test_m1_slot_kode_masuk_tereservasi_sebelum_smtp_dan_dikembalikan_bila_gagal(): void
    {
        $warga = $this->warga();
        $saatKirim = null;

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($warga, &$saatKirim) {
            // Di tengah SMTP, jeda + kuota SUDAH terhitung (reservasi).
            $saatKirim = [
                RateLimiter::attempts('kode-masuk-kirim-ulang-jeda:'.$warga->email),
                RateLimiter::attempts('kode-masuk-kirim-ulang-global:'.$warga->email),
            ];
            throw new \RuntimeException('SMTP down');
        });
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        $hasil = app(KodeMasukService::class)->kirimDenganHasil($warga, true);

        $this->assertSame(KodeMasukService::HASIL_GAGAL, $hasil);
        $this->assertSame([1, 1], $saatKirim);
        // SMTP terbukti gagal: slot dikembalikan, tidak membakar kuota.
        $this->assertSame(0, RateLimiter::attempts('kode-masuk-kirim-ulang-jeda:'.$warga->email));
        $this->assertSame(0, RateLimiter::attempts('kode-masuk-kirim-ulang-global:'.$warga->email));

        // Kirim berikutnya langsung bisa dan sesudah sukses slot terhitung.
        Mail::fake();
        $this->assertSame(
            KodeMasukService::HASIL_TERKIRIM,
            app(KodeMasukService::class)->kirimDenganHasil($warga, true),
        );
        $this->assertSame(1, RateLimiter::attempts('kode-masuk-kirim-ulang-jeda:'.$warga->email));
        $this->assertSame(1, RateLimiter::attempts('kode-masuk-kirim-ulang-global:'.$warga->email));
    }

    public function test_m1_slot_kirim_ulang_verifikasi_tereservasi_sebelum_smtp(): void
    {
        $warga = User::factory()->unverified()->create(['email' => 'belum@contoh.id']);
        $saatKirim = null;

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($warga, &$saatKirim) {
            $saatKirim = [
                RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$warga->email),
                RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$warga->email),
            ];
        });
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        $this->post('/email/kirim-ulang-verifikasi', ['email' => $warga->email])
            ->assertRedirect('/email/verifikasi');

        $this->assertSame([1, 1], $saatKirim);
        $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$warga->email));
    }

    // ---------- M1: lockout kata sandi dihitung sebelum hash ----------

    public function test_m1_kata_sandi_benar_pada_slot_terakhir_anggaran_tetap_lolos_dan_membersihkan(): void
    {
        Mail::fake();
        $this->warga();

        // 29 dari 30 anggaran global sudah terpakai: percobaan ke-30 yang
        // BENAR tetap dievaluasi (ambang dicek sebelum menambah).
        for ($i = 0; $i < 29; $i++) {
            RateLimiter::hit('masuk-global:warga@contoh.id', 3600);
        }

        $this->loginWarga('warga@contoh.id', self::SANDI)
            ->assertRedirect(route('auth.login.code'));

        $this->assertSame(0, RateLimiter::attempts('masuk-global:warga@contoh.id'));
        $this->assertFalse(RateLimiter::tooManyAttempts('masuk-global:warga@contoh.id:kunci', 1));
    }

    public function test_m1_anggaran_habis_ditolak_sebelum_hash_dan_lockout_dikenakan(): void
    {
        Mail::fake();
        $this->warga();

        // Anggaran per-IP sudah penuh oleh reservasi sebelumnya.
        for ($i = 0; $i < 15; $i++) {
            RateLimiter::hit('masuk:warga@contoh.id:203.0.113.10', 3600);
        }

        // Kata sandi BENAR pun ditolak lockout tanpa dievaluasi.
        $this->loginWarga('warga@contoh.id', self::SANDI)
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertGuest();
        $this->assertTrue(RateLimiter::tooManyAttempts('masuk:warga@contoh.id:203.0.113.10:kunci', 1));
        Mail::assertNothingSent();
    }

    public function test_m1_kegagalan_ke_15_mengenakan_lockout_warga(): void
    {
        Mail::fake();
        $this->warga();

        for ($i = 0; $i < 14; $i++) {
            RateLimiter::hit('masuk:warga@contoh.id:203.0.113.10', 3600);
        }

        $this->loginWarga('warga@contoh.id', 'sandi-salah')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertTrue(RateLimiter::tooManyAttempts('masuk:warga@contoh.id:203.0.113.10:kunci', 1));

        $this->loginWarga('warga@contoh.id', self::SANDI, '203.0.113.10')
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
    }

    // ---------- r07 + M1: audit lockout admin ----------

    public function test_r07_lockout_admin_teraudit_sekali_bukan_tiap_kegagalan(): void
    {
        $this->admin();

        for ($i = 0; $i < 14; $i++) {
            RateLimiter::hit('admin-login:admin@contoh.id:203.0.113.20', 3600);
        }

        $this->loginAdmin('admin@contoh.id', 'sandi-salah')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'lockout_login_admin')->count());

        // Percobaan berikutnya ditolak lockout, audit tidak bertambah.
        $this->loginAdmin('admin@contoh.id', self::SANDI)
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'lockout_login_admin')->count());
        $this->assertGuest('admin');
    }

    public function test_m1_admin_benar_pada_slot_terakhir_global_lolos_dan_membersihkan(): void
    {
        $admin = $this->admin();

        for ($i = 0; $i < 29; $i++) {
            RateLimiter::hit('admin-login-global:admin@contoh.id', 3600);
        }

        $this->loginAdmin('admin@contoh.id', self::SANDI)
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertSame(0, RateLimiter::attempts('admin-login-global:admin@contoh.id'));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'lockout_login_admin')->count());
    }

    // ---------- M7: daftar / verifikasi saat sudah login ----------

    public function test_m7_daftar_saat_login_ditolak_eksplisit_tanpa_akun_baru(): void
    {
        Mail::fake();
        $lama = $this->warga();

        $this->actingAs($lama)->post('/daftar', [
            'name' => 'Akun Baru',
            'email' => 'baru@contoh.id',
            'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat',
            'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => '1',
        ])->assertRedirect(route('home'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Keluar terlebih dahulu'));

        $this->assertNull(User::where('email', 'baru@contoh.id')->first());
        $this->assertAuthenticatedAs($lama);
        Mail::assertNothingSent();
    }

    public function test_m7_verifikasi_akun_lain_diarahkan_masuk_sesi_tetap_akun_lama(): void
    {
        $lama = $this->warga();
        $baru = User::factory()->unverified()->create(['email' => 'baru@contoh.id']);
        EmailVerificationCode::create([
            'email' => $baru->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $this->actingAs($lama)->post('/email/verifikasi', [
            'email' => 'baru@contoh.id',
            'kode' => '123456',
        ])->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'akun lain'));

        $this->assertNotNull($baru->fresh()->email_verified_at);
        $this->assertAuthenticatedAs($lama);
    }

    public function test_m7_verifikasi_akun_sendiri_memakai_intended_tersaring(): void
    {
        $sendiri = User::factory()->unverified()->create(['email' => 'sendiri@contoh.id']);
        EmailVerificationCode::create([
            'email' => $sendiri->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $this->actingAs($sendiri)
            ->withSession([
                'url.intended' => '/lapor',
                'url.intended_guard' => 'web',
                'url.intended_pada' => now()->timestamp,
            ])
            ->post('/email/verifikasi', ['email' => 'sendiri@contoh.id', 'kode' => '123456'])
            ->assertRedirect('/lapor');
    }

    // ---------- M11 + r03: reklaim ----------

    public function test_m11_r03_reklaim_tidak_reset_created_at_dan_melepas_ikatan_flag_sesi(): void
    {
        Mail::fake();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();

        $lama = User::factory()->unverified()->create([
            'name' => 'Pendaftar Pertama',
            'email' => 'direklaim@contoh.id',
            'password' => Hash::make('SandiLama#2026Kuat'),
        ]);
        $lama->whatsapp = '081300011122';
        $lama->is_super_admin = true;
        $lama->peran = 'admin';
        $lama->photo_path = 'avatars/lama.jpg';
        $lama->created_at = now()->subDays(8);
        $lama->save();
        $createdAtLama = $lama->fresh()->created_at->timestamp;

        $laporan = $this->createReport(['title' => 'Laporan akun lama']);
        $laporan->forceFill(['user_id' => $lama->id])->save();
        $dukungan = new ReportSupport([
            'report_id' => $laporan->id,
            'token_hash' => hash('sha256', 'token'),
            'ip_hash' => hash('sha256', 'ip'),
        ]);
        $dukungan->forceFill(['user_id' => $lama->id])->save();
        DB::table('sessions')->insert([
            'id' => 'sesi-lama-123',
            'user_id' => $lama->id,
            'ip_address' => '203.0.113.1',
            'user_agent' => 'uji',
            'payload' => 'x',
            'last_activity' => now()->timestamp,
        ]);

        $this->post('/daftar', [
            'name' => 'Pemilik Email',
            'email' => 'direklaim@contoh.id',
            'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat',
            'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirect(route('verification.notice'));

        $segar = $lama->fresh();
        $this->assertSame('Pemilik Email', $segar->name);
        // M11: umur akun tidak direset.
        $this->assertSame($createdAtLama, $segar->created_at->timestamp);
        // r03: flag/foto dinolkan, ikatan dilepas, sesi dihapus.
        $this->assertFalse((bool) $segar->is_super_admin);
        $this->assertNull($segar->peran);
        $this->assertNull($segar->photo_path);
        $this->assertNull(Report::find($laporan->id)->user_id);
        $this->assertNull(ReportSupport::find($dukungan->id)->user_id);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $lama->id)->count());
    }

    // ---------- r05: prune tiga tabel kode ----------

    public function test_r05_prune_kode_verifikasi_dan_otp_reset_kedaluwarsa_atau_terpakai(): void
    {
        $baris = function (string $email, $expires, $used) {
            return [
                'email' => $email,
                'expires_at' => $expires,
                'attempts' => 0,
                'used_at' => $used,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        };

        foreach (['email_verification_codes' => 'code_hash', 'password_reset_otps' => 'otp_hash', 'login_verification_codes' => 'code_hash'] as $tabel => $kolomHash) {
            DB::table($tabel)->insert([
                $baris('kedaluwarsa@contoh.id', now()->subMinute(), null) + [$kolomHash => 'x'],
                $baris('terpakai@contoh.id', now()->addMinutes(5), now()) + [$kolomHash => 'x'],
                $baris('hidup@contoh.id', now()->addMinutes(5), null) + [$kolomHash => 'x'],
            ]);
        }

        $this->artisan('audit-log:prune')->assertExitCode(0);

        foreach (['email_verification_codes', 'password_reset_otps', 'login_verification_codes'] as $tabel) {
            $this->assertSame(['hidup@contoh.id'], DB::table($tabel)->pluck('email')->all(), $tabel);
        }
    }

    // ---------- r10: intended daftar putih ----------

    public function test_r10_intended_hanya_path_dikenal(): void
    {
        $this->assertNull(GerbangMasuk::saringPathQuery('/tidak-ada'));
        $this->assertNull(GerbangMasuk::saringPathQuery('/permasalahan/AbCd1234EfGh5678/dukung'));
        $this->assertNull(GerbangMasuk::saringPathQuery('/admin/laporan/5/setujui'));
        $this->assertNull(GerbangMasuk::saringPathQuery('/admin/notifikasi-baru'));
        $this->assertNull(GerbangMasuk::saringPathQuery('/masuk'));
        $this->assertNull(GerbangMasuk::saringPathQuery('/lapor/berhasil'));

        $this->assertSame('/lapor', GerbangMasuk::saringPathQuery('/lapor'));
        $this->assertSame('/riwayat', GerbangMasuk::saringPathQuery('/riwayat/LC-ABCD1234'));
        $this->assertSame('/permasalahan/AbCd1234EfGh5678', GerbangMasuk::saringPathQuery('/permasalahan/AbCd1234EfGh5678'));
        $this->assertSame('/permasalahan?q=jalan', GerbangMasuk::saringPathQuery('/permasalahan?q=jalan'));
        $this->assertSame('/admin/laporan', GerbangMasuk::saringPathQuery('/admin/laporan'));
        $this->assertSame('/admin/laporan/5', GerbangMasuk::saringPathQuery('/admin/laporan/5'));
        $this->assertSame('/', GerbangMasuk::saringPathQuery('/'));
    }

    // ---------- r12: must_change GET/POST sama ----------

    public function test_r12_post_auth_ditolak_selama_must_change_kecuali_keluar_darurat(): void
    {
        Mail::fake();
        $staf = $this->admin();
        $staf->must_change_password = true;
        $staf->save();
        $warga = $this->warga();

        $this->actingAs($warga);
        $this->actingAs($staf, 'admin');

        // GET tidak diarahkan ke Riwayat warga.
        $this->get('/masuk')->assertRedirect(route('admin.settings'));
        $this->get('/daftar')->assertRedirect(route('admin.settings'));
        // Darurat tetap terbuka.
        $this->get('/darurat')->assertOk();

        // POST auth ditolak, akun tidak berganti, tidak ada akun baru.
        $this->post('/masuk', ['email' => 'warga@contoh.id', 'password' => self::SANDI, 'captcha' => '1'])
            ->assertRedirect(route('admin.settings'));
        $this->post('/daftar', [
            'name' => 'Baru', 'email' => 'baru@contoh.id', 'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat', 'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => '1',
        ])->assertRedirect(route('admin.settings'));
        $this->post('/admin/login', ['email' => 'admin@contoh.id', 'password' => self::SANDI, 'captcha' => '1'])
            ->assertRedirect(route('admin.settings'));
        $this->assertNull(User::where('email', 'baru@contoh.id')->first());
        $this->assertAuthenticatedAs($staf, 'admin');

        // Keluar website tetap boleh, dashboard tidak ikut keluar (ZIP #130).
        $this->post('/keluar')->assertRedirect(route('auth.login'));
        $this->assertAuthenticatedAs($staf, 'admin');
        $this->assertGuest('web');
    }

    // ---------- r13: countdown + kelayakan ----------

    public function test_r13_countdown_milik_pending_sesi_ini_bukan_kode_terbaru_email(): void
    {
        $warga = $this->warga();
        $milikSesi = now()->addMinutes(3)->timestamp;

        // Kode di DB (milik sesi lain yang login belakangan) lebih lama.
        LoginVerificationCode::create([
            'email' => $warga->email,
            'code_hash' => Hash::make('654321'),
            'expires_at' => now()->addMinutes(9),
            'attempts' => 0,
        ]);

        $this->withSession([
            'masuk_pending' => ['web' => KodeMasukService::buatPending($warga, 'web', $milikSesi)],
        ])->get('/masuk/kode')
            ->assertOk()
            ->assertViewHas('kedaluwarsaKode', $milikSesi);
    }

    public function test_r13_kirim_ulang_dan_verifikasi_cek_kelayakan_sebelum_bakar_kode(): void
    {
        Mail::fake();
        $warga = $this->warga();
        LoginVerificationCode::create([
            'email' => $warga->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);
        $pending = ['masuk_pending' => ['web' => KodeMasukService::buatPending($warga, 'web')]];

        // Akun berubah jadi demo selama pending: kirim ulang ditolak.
        $warga->is_demo = true;
        $warga->save();
        $this->withSession($pending)->post('/masuk/kode/kirim-ulang', ['guard' => 'web'])
            ->assertRedirect(route('auth.login'));
        Mail::assertNothingSent();

        // Kode benar tidak terbakar oleh penolakan kelayakan.
        $this->withSession($pending)->post('/masuk/kode', ['guard' => 'web', 'kode' => '123456'])
            ->assertRedirect(route('auth.login'));
        $kode = LoginVerificationCode::where('email', $warga->email)->first();
        $this->assertNotNull($kode);
        $this->assertSame(0, (int) $kode->attempts);
        $this->assertGuest();
    }

    // ---------- r14: intended tidak hilang ----------

    public function test_r14_admin_must_change_intended_disimpan_untuk_sesudah_ganti_sandi(): void
    {
        $staf = $this->admin();
        $staf->must_change_password = true;
        $staf->save();

        $this->withSession([
            'url.intended' => '/admin/laporan',
            'url.intended_guard' => 'admin',
            'url.intended_pada' => now()->timestamp,
        ]);
        $this->loginAdmin('admin@contoh.id', self::SANDI)
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('url.intended', '/admin/laporan');
        $this->assertAuthenticatedAs($staf, 'admin');

        // Sesudah kata sandi berhasil diganti, intended awal dipakai (bukan
        // tetap di Pengaturan).
        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI,
            'password' => 'KataSandi-Baru-456!',
            'password_confirmation' => 'KataSandi-Baru-456!',
        ])->assertRedirect('/admin/laporan');
        $this->assertFalse((bool) $staf->fresh()->must_change_password);
    }

    public function test_r14_ensure_admin_menyimpan_intended_saat_must_change(): void
    {
        $staf = $this->admin();
        $staf->must_change_password = true;
        $staf->save();

        $this->actingAs($staf, 'admin')->get('/admin/laporan')
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('url.intended', '/admin/laporan');
    }

    public function test_r14_warga_sudah_login_get_masuk_menghormati_intended(): void
    {
        $warga = $this->warga();

        $this->actingAs($warga)
            ->withSession([
                'url.intended' => '/lapor',
                'url.intended_guard' => 'web',
                'url.intended_pada' => now()->timestamp,
            ])
            ->get('/masuk')
            ->assertRedirect('/lapor');
    }

    // ---------- M6 + M8 + r16 ----------

    public function test_m6_pesan_pendaftaran_tidak_menyuruh_hubungi_admin(): void
    {
        Mail::fake();

        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru@contoh.id',
            'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat',
            'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'halaman Bantuan')
                && str_contains($m, 'folder spam')
                && ! str_contains($m, 'hubungi admin'));
    }

    public function test_m8_login_demo_tercatat_di_riwayat_audit(): void
    {
        Mail::fake();
        $demo = $this->warga(['email' => 'demo@lampungcare.local']);
        $demo->is_demo = true;
        $demo->save();

        $this->loginWarga('demo@lampungcare.local', self::SANDI)
            ->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($demo);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'masuk_demo')->where('admin_id', $demo->id)->count());
        Mail::assertNothingSent();
    }

    public function test_r16_label_audit_tebakan_kode_ke_email_admin_jujur(): void
    {
        $this->assertSame(
            'Tebakan Kode ke Email Admin',
            AdminAuditLog::labelAksi('kode_masuk_admin_hangus'),
        );
    }
}
