<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/** Hunt Putaran 30 — gelombang 1 area AUTH (S1, A-r01/B-r05,
 * B-r06/C-r02, A-r08/B-r12, A-r10, B-r14). */
class Hunt30AuthTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        config(['otp.timing_delay_ms' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function warga(string $email, bool $terverifikasi): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::SANDI),
            'email_verified_at' => $terverifikasi ? now() : null,
        ]);
    }

    private function buatKodeLama(string $email, int $attempts = 0, bool $terpakai = false): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => $attempts,
            'used_at' => $terpakai ? now() : null,
        ]);
    }

    private function loginAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin30-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    private function panggilAdmin(string $metode, array $argumen = []): mixed
    {
        $ref = new ReflectionMethod(AdminController::class, $metode);
        $ref->setAccessible(true);

        return $ref->invoke(app(AdminController::class), ...$argumen);
    }

    private function assertPenandaKondisional(string $email): void
    {
        $penanda = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penanda, 'penanda hitung mundur harus ada di semua cabang tamu');
        $this->assertSame($email, $penanda['email']);
        $this->assertTrue($penanda['kondisional']);
        // Cap dari awal permintaan + masa berlaku: pola yang sama di
        // semua cabang, tidak melebihi ±10 menit dari sekarang.
        $this->assertGreaterThan(now()->addMinutes(9)->timestamp, $penanda['ts']);
        $this->assertLessThanOrEqual(now()->addMinutes(10)->timestamp + 2, $penanda['ts']);
    }

    // ---------- S1: hitung mundur tamu bukan oracle enumerasi ----------

    public function test_tamu_semua_cabang_memasang_penanda_kondisional_yang_sama_pola(): void
    {
        Mail::fake();

        // (a) Terdaftar + belum terverifikasi + kirim sukses.
        $emailSukses = 'tamu30-sukses@contoh.id';
        $this->warga($emailSukses, false);
        $this->buatKodeLama($emailSukses);
        $this->post('/email/kirim-ulang-verifikasi', ['email' => $emailSukses])
            ->assertRedirect(route('verification.notice'));
        $status = (string) session('status');
        $this->assertPenandaKondisional($emailSukses);

        // (b) Email tidak terdaftar (decoy).
        $this->flushSession();
        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tamu30-tidak-ada@contoh.id'])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', $status);
        $this->assertPenandaKondisional('tamu30-tidak-ada@contoh.id');

        // (c) Sudah terverifikasi (decoy).
        $emailTerverifikasi = 'tamu30-terverifikasi@contoh.id';
        $this->warga($emailTerverifikasi, true);
        $this->flushSession();
        $this->post('/email/kirim-ulang-verifikasi', ['email' => $emailTerverifikasi])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', $status);
        $this->assertPenandaKondisional($emailTerverifikasi);

        // (d) Belum terverifikasi tetapi kena jeda 60 detik.
        $emailJeda = 'tamu30-jeda@contoh.id';
        $this->warga($emailJeda, false);
        $kodeJeda = $this->buatKodeLama($emailJeda);
        RateLimiter::hit('verifikasi-kirim-ulang-jeda:'.$emailJeda, 60);
        $this->flushSession();
        $this->post('/email/kirim-ulang-verifikasi', ['email' => $emailJeda])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', $status);
        $this->assertPenandaKondisional($emailJeda);
        // Kode lama cabang jeda tidak diganti.
        $this->assertSame($kodeJeda->code_hash, EmailVerificationCode::where('email', $emailJeda)->value('code_hash'));
    }

    public function test_halaman_kode_tamu_merender_hitung_mundur_kondisional(): void
    {
        Mail::fake();

        // Cabang decoy pun menampilkan elemen hitung mundur yang
        // sama, berredaksi kondisional (data-kode-kondisional=1).
        $this->followingRedirects()
            ->post('/email/kirim-ulang-verifikasi', ['email' => 'tamu30-render@contoh.id'])
            ->assertOk()
            ->assertSee('data-kode-kedaluwarsa=', false)
            ->assertSee('data-kode-kondisional="1"', false);
    }

    // ---------- B-r06/C-r02: cap dari kedaluwarsa kode + login ----------

    public function test_login_kirim_ulang_sukses_memperbarui_penanda_dari_expires_at_kode(): void
    {
        Mail::fake();
        $email = 'login30-sukses@contoh.id';
        $user = $this->warga($email, false);
        $this->buatKodeLama($email);

        // Penanda lama sudah lewat + kondisional: tidak boleh
        // menyatakan kode baru yang masih berlaku sudah kedaluwarsa.
        $this->actingAs($user->fresh())
            ->withSession(['kode_verifikasi_kedaluwarsa' => [
                'email' => $email,
                'ts' => now()->subMinute()->timestamp,
                'kondisional' => true,
            ]])
            ->post('/email/verification-notification')
            ->assertSessionHas('status');

        $kodeBaru = EmailVerificationCode::where('email', $email)->first();
        $this->assertNotNull($kodeBaru);
        $penanda = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penanda);
        $this->assertSame($email, $penanda['email']);
        $this->assertFalse($penanda['kondisional']);
        // Persis expires_at baris kode yang dibuat, bukan cap
        // selesai-kirim.
        $this->assertSame($kodeBaru->expires_at->timestamp, $penanda['ts']);
    }

    public function test_tamu_smtp_lambat_cap_tidak_melebihi_kedaluwarsa_kode(): void
    {
        $email = 'tamu30-lambat@contoh.id';
        $this->warga($email, false);
        $this->buatKodeLama($email);

        $awal = Carbon::now();
        Carbon::setTestNow($awal);

        // SMTP "lambat" 2 menit: waktu bergerak selama pengiriman.
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($awal) {
            Carbon::setTestNow($awal->copy()->addMinutes(2));
        });
        Mail::shouldReceive('to')->andReturn($pending);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => $email])
            ->assertRedirect(route('verification.notice'));

        $kodeBaru = EmailVerificationCode::where('email', $email)->first();
        $this->assertNotNull($kodeBaru);
        $penanda = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penanda);
        // Cap dihitung dari awal permintaan, bukan selesai-kirim
        // (yang akan memberi awal+12 menit): tidak melebihi
        // kedaluwarsa kode sebenarnya.
        $this->assertLessThanOrEqual($kodeBaru->expires_at->timestamp, $penanda['ts']);
        $this->assertSame($awal->timestamp + 600, $penanda['ts']);
    }

    // ---------- A-r01/B-r05: pemulihan snapshot segar + fail-soft ----------

    public function test_login_smtp_gagal_memulihkan_attempts_terakhir_kode_lama(): void
    {
        $email = 'login30-pulih@contoh.id';
        $user = $this->warga($email, false);
        // Anggaran tebakan hampir habis: pemulihan tidak boleh
        // mengembalikan anggaran penuh.
        $kodeLama = $this->buatKodeLama($email, attempts: 4);

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andThrow(new \RuntimeException('SMTP mati'));
        Mail::shouldReceive('to')->andReturn($pending);

        $this->actingAs($user->fresh())->post('/email/verification-notification');

        $pulih = EmailVerificationCode::where('email', $email)->first();
        $this->assertNotNull($pulih);
        $this->assertSame($kodeLama->code_hash, $pulih->code_hash);
        $this->assertSame(4, (int) $pulih->attempts);
        $this->assertNull($pulih->used_at);
    }

    public function test_login_smtp_gagal_kode_lama_hangus_atau_terpakai_tidak_hidup_lagi(): void
    {
        foreach (['hangus' => [5, false], 'terpakai' => [0, true]] as $label => [$attempts, $terpakai]) {
            $email = "login30-{$label}@contoh.id";
            $user = $this->warga($email, false);
            $this->buatKodeLama($email, attempts: $attempts, terpakai: $terpakai);

            $pending = Mockery::mock();
            $pending->shouldReceive('send')->andThrow(new \RuntimeException('SMTP mati'));
            Mail::shouldReceive('to')->andReturn($pending);

            $this->actingAs($user->fresh())->post('/email/verification-notification');

            $this->assertSame(
                0,
                EmailVerificationCode::where('email', $email)->count(),
                "kode lama {$label} tidak boleh dipulihkan"
            );
            $this->flushSession();
        }
    }

    public function test_login_smtp_gagal_pemulihan_db_gagal_tidak_500(): void
    {
        $email = 'login30-pulih-gagal@contoh.id';
        $user = $this->warga($email, false);
        $this->buatKodeLama($email, attempts: 1);

        // Tabel hilang di tengah pengiriman: pembersihan/pemulihan
        // sesudah gagal SMTP melempar QueryException dan harus
        // fail-soft (flash gagal biasa), bukan 500.
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () {
            Schema::drop('email_verification_codes');
            throw new \RuntimeException('SMTP mati');
        });
        Mail::shouldReceive('to')->andReturn($pending);

        $this->actingAs($user->fresh())
            ->post('/email/verification-notification')
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertStringContainsString(
            'Kode sebelumnya yang masih berlaku tetap bisa dipakai',
            (string) session('status')
        );
    }

    // ---------- A-r08/B-r12: dedup audit penolakan per tujuan ----------

    public function test_audit_penolakan_ganti_email_dedup_per_tujuan(): void
    {
        $admin = $this->loginAdmin();

        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'habis', 600, $admin->email, 'tujuan-a@contoh.id']);
        // Tujuan sama (beda kapitalisasi/spasi): terdedup.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'habis', 600, $admin->email, ' Tujuan-A@Contoh.id ']);
        // Tujuan berbeda dalam jendela yang sama: tetap teraudit.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'habis', 600, $admin->email, 'tujuan-b@contoh.id']);

        $detail = AdminAuditLog::where('aksi', 'minta_ganti_email')
            ->where('detail', 'like', '%tidak dijalankan%')
            ->pluck('detail');
        $this->assertCount(2, $detail);
        $this->assertTrue($detail->contains(fn ($d) => str_contains($d, 'tujuan-a@contoh.id')));
        $this->assertTrue($detail->contains(fn ($d) => str_contains($d, 'tujuan-b@contoh.id')));
    }

    // ---------- A-r10: pembersihan lockout gagal tidak senyap ----------

    public function test_bersihkan_lockout_mutasi_cache_gagal_sinyal_sibuk_bukan_senyap(): void
    {
        $this->loginAdmin();
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('cache mati'));

        try {
            $this->panggilAdmin('bersihkanLockoutKonfirmasi', ['uji', 'token.123.0']);
            $this->fail('bersihkanLockoutKonfirmasi harus melempar sinyal sistem sibuk');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'Sistem sedang sibuk mereset catatan percobaan konfirmasi kata sandi',
                $e->errors()['current_password'][0] ?? ''
            );
            $this->assertStringContainsString(
                'permintaan ini belum dijalankan',
                $e->errors()['current_password'][0] ?? ''
            );
        }
    }

    // ---------- B-r14: token purba generasi 0 tidak terhitung ----------

    public function test_lockout_token_purba_generasi_nol_tidak_mengisi_episode_baru(): void
    {
        $admin = $this->loginAdmin();
        // Episode baru sesudah tombstone kedaluwarsa: state mulai
        // lagi dari generasi 0 tanpa bersih_pada.
        Cache::put('konfirmasi-sandi:'.$admin->id, [
            'gagal' => 0,
            'pending' => [],
            'jendela_selesai' => null,
            'generasi' => 0,
            'bersih_pada' => null,
        ], 1200);

        $sekarangMs = (int) (microtime(true) * 1000);

        // Token menggantung 25 jam (> pending maks + tombstone):
        // diabaikan walau generasinya sama-sama 0.
        $this->panggilAdmin('catatGagalKonfirmasi', ['uji', 'tokenpurba.'.($sekarangMs - 25 * 3600 * 1000).'.0']);
        $this->assertSame(0, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);

        // Kontrol: token basi 1 jam (di luar pending, di dalam
        // tombstone) tetap terhitung seperti sebelumnya.
        $this->panggilAdmin('catatGagalKonfirmasi', ['uji', 'tokenbasi.'.($sekarangMs - 3600 * 1000).'.0']);
        $this->assertSame(1, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);
    }
}
