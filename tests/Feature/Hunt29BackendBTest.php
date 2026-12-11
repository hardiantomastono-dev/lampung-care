<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\EmailVerificationCode;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 29 — kelompok BACKEND-B (Admin/Auth), ZIP #117. */
class Hunt29BackendBTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        config(['otp.timing_delay_ms' => 0]);
    }

    private function loginAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin29-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    private function wargaBelumTerverifikasi(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::SANDI),
            'email_verified_at' => null,
        ]);
    }

    private function buatKodeLama(string $email, int $attempts = 0): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
            'attempts' => $attempts,
            'used_at' => null,
        ]);
    }

    private function panggilAdmin(string $metode, array $argumen = []): mixed
    {
        $ref = new ReflectionMethod(AdminController::class, $metode);
        $ref->setAccessible(true);

        return $ref->invoke(app(AdminController::class), ...$argumen);
    }

    // ---------- S2 kirim ulang kode verifikasi ----------

    public function test_tamu_kena_jeda_flash_kondisional_countdown_kondisional_kode_lama_utuh(): void
    {
        $email = 'tamu-jeda@contoh.id';
        $this->wargaBelumTerverifikasi($email);
        $kodeLama = $this->buatKodeLama($email);
        // Jeda 60 detik sedang berjalan.
        RateLimiter::hit('verifikasi-kirim-ulang-jeda:'.$email, 60);
        $penandaLama = ['email' => $email, 'ts' => now()->addMinutes(4)->timestamp];

        // Hunt 30 S1: penanda kini dipasang di semua cabang tamu
        // (termasuk kena jeda) dengan flag kondisional — perilaku
        // lama "penanda lama dibiarkan" membuat tampil/tidaknya
        // hitung mundur jadi oracle enumerasi.
        $this->withSession(['kode_verifikasi_kedaluwarsa' => $penandaLama])
            ->post('/email/kirim-ulang-verifikasi', ['email' => $email])
            ->assertRedirect(route('verification.notice'));

        $penanda = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penanda);
        $this->assertSame($email, $penanda['email']);
        $this->assertTrue($penanda['kondisional']);
        $this->assertGreaterThan(now()->addMinutes(9)->timestamp, $penanda['ts']);

        $status = (string) session('status');
        $this->assertStringContainsString('bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi', $status);
        $this->assertStringNotContainsString('kode verifikasi baru telah dikirim', $status);
        // Kode lama tidak dihapus/diganti.
        $this->assertSame($kodeLama->code_hash, EmailVerificationCode::where('email', $email)->value('code_hash'));
    }

    public function test_tamu_sukses_dan_email_tak_terdaftar_redaksi_dan_countdown_kondisional_sama(): void
    {
        Mail::fake();
        $email = 'tamu-sukses@contoh.id';
        $this->wargaBelumTerverifikasi($email);
        $this->buatKodeLama($email);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => $email])
            ->assertRedirect(route('verification.notice'));
        $statusSukses = (string) session('status');
        $penanda = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penanda);
        $this->assertGreaterThan(now()->addMinutes(9)->timestamp, $penanda['ts']);
        $this->assertTrue($penanda['kondisional']);

        // Hunt 30 S1: cabang email tidak terdaftar kini juga
        // memasang penanda kondisional yang sama polanya —
        // ketiadaannya dulu adalah oracle enumerasi.
        $this->flushSession();
        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'tidak-ada@contoh.id'])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', $statusSukses);

        $penandaDecoy = session('kode_verifikasi_kedaluwarsa');
        $this->assertIsArray($penandaDecoy);
        $this->assertSame('tidak-ada@contoh.id', $penandaDecoy['email']);
        $this->assertTrue($penandaDecoy['kondisional']);
        $this->assertGreaterThan(now()->addMinutes(9)->timestamp, $penandaDecoy['ts']);
    }

    public function test_login_smtp_gagal_kode_lama_dipulihkan_dan_flash_jujur(): void
    {
        $email = 'login-gagal@contoh.id';
        $user = $this->wargaBelumTerverifikasi($email);
        $kodeLama = $this->buatKodeLama($email, attempts: 2);

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andThrow(new \RuntimeException('SMTP mati'));
        Mail::shouldReceive('to')->andReturn($pending);

        $this->actingAs($user->fresh())
            ->post('/email/verification-notification')
            ->assertSessionHas('status');

        $this->assertStringContainsString('Kode sebelumnya yang masih berlaku tetap bisa dipakai', (string) session('status'));
        $pulih = EmailVerificationCode::where('email', $email)->first();
        $this->assertNotNull($pulih);
        $this->assertSame($kodeLama->code_hash, $pulih->code_hash);
        $this->assertSame(2, (int) $pulih->attempts);
        $this->assertSame(
            $kodeLama->expires_at->toDateTimeString(),
            $pulih->expires_at->toDateTimeString()
        );
    }

    // ---------- Ganti email: audit penolakan + redaksi + audit sukses fail-soft ----------

    public function test_ganti_email_kuota_habis_diaudit_terdedup_dan_redaksi_permintaan(): void
    {
        Mail::fake();
        $this->loginAdmin();

        for ($i = 1; $i <= 3; $i++) {
            $this->post('/admin/pengaturan/email', [
                'current_password' => self::SANDI,
                'email' => "baru{$i}@contoh.id",
            ])->assertSessionHas('success');
        }

        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'baru4@contoh.id',
        ])->assertSessionHas('error');
        $error = (string) session('error');
        $this->assertStringContainsString('terlalu sering diajukan', $error);
        $this->assertStringContainsString('3 permintaan per 10 menit', $error);
        $this->assertStringContainsString('gagal terkirim juga terhitung', $error);
        $this->assertStringNotContainsString('terlalu sering dikirim', $error);

        // Penolakan kedua ke tujuan yang SAMA dalam jendela yang
        // sama terdedup (Hunt 30 A-r08/B-r12: dedup kini per
        // akun+jenis+tujuan, jadi tujuan berbeda tidak lagi
        // tertelan — dicakup Hunt30AuthTest).
        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'baru4@contoh.id',
        ])->assertSessionHas('error');

        $this->assertSame(1, AdminAuditLog::where('aksi', 'minta_ganti_email')
            ->where('detail', 'like', '%tidak dijalankan%kuota permintaan%')->count());
    }

    public function test_ganti_email_audit_penolakan_sibuk_terdedup_dan_fail_soft(): void
    {
        $admin = $this->loginAdmin();

        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'sibuk', 60, $admin->email, 'tujuan@contoh.id']);
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'sibuk', 60, $admin->email, 'tujuan@contoh.id']);

        $this->assertSame(1, AdminAuditLog::where('aksi', 'minta_ganti_email')
            ->where('detail', 'like', '%sistem sibuk%')->count());

        // Cache::add melempar tidak menjadi 500.
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('cache mati'));
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [$admin->id, 'habis', 60, $admin->email, 'tujuan@contoh.id']);
        $this->assertTrue(true);
    }

    public function test_ganti_email_audit_sukses_gagal_tidak_500_sesudah_email_terkirim(): void
    {
        Mail::fake();
        $this->loginAdmin();
        Schema::drop('admin_audit_logs');

        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'audit-gagal@contoh.id',
        ])->assertSessionHas('success');
    }

    // ---------- Ekspor CSV snapshot id + variabel view ----------

    public function test_ekspor_snapshot_id_urutan_final_tanpa_duplikat_dan_audit_benar(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringContainsString('$idSnapshotEkspor', $sumber);
        $this->assertStringContainsString("->pluck('reports.id')", $sumber);
        $this->assertStringContainsString('array_chunk($idSnapshotEkspor, 100)', $sumber);
        $this->assertStringNotContainsString('$query->chunk(', $sumber);

        $this->loginAdmin();
        $lama = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Ekspor lama']);
        $tengah = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Ekspor tengah']);
        $baru = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Ekspor baru']);
        $lama->forceFill(['created_at' => now()->subDays(3)])->save();
        $tengah->forceFill(['created_at' => now()->subDays(2)])->save();
        $baru->forceFill(['created_at' => now()->subDay()])->save();

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $isi = (string) $respons->streamedContent();

        foreach ([$lama, $tengah, $baru] as $report) {
            $this->assertSame(1, substr_count($isi, $report->public_id), $report->public_id);
        }
        // Urutan mendesak-dulu snapshot: terbaru dulu di antara setara.
        $this->assertLessThan(strpos($isi, $tengah->public_id), strpos($isi, $baru->public_id));
        $this->assertLessThan(strpos($isi, $lama->public_id), strpos($isi, $tengah->public_id));
        $this->assertStringNotContainsString('CATATAN: ekspor dibatasi', $isi);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ekspor_laporan')
            ->where('detail', 'like', 'Ekspor CSV 3 baris%')->count());
    }

    public function test_index_laporan_meneruskan_konstanta_ekspor_ke_view(): void
    {
        $this->loginAdmin();

        $this->get('/admin/laporan')
            ->assertOk()
            ->assertViewHas('eksporMaksBaris', 5000)
            ->assertViewHas('eksporKuotaMaks', 20)
            ->assertViewHas('eksporKuotaJendela', '10 menit');
    }

    // ---------- Audit cetak ----------

    public function test_audit_cetak_redaksi_admin_menyatakan_bukan_verifikasi_sistem(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->postJson('/admin/laporan/'.$report->id.'/surat-pengantar/cetak', ['konfirmasi_cetak' => 1])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $audit = AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('Admin menyatakan surat tercetak', $audit->detail);
        $this->assertStringContainsString('bukan verifikasi sistem', $audit->detail);
        $this->assertStringNotContainsString('mengonfirmasi surat tercetak', $audit->detail);
    }

    // ---------- Kuota analisis: race status + refund + dedup ----------

    public function test_analisis_sesudah_aksi_status_berubah_slot_kembali_tanpa_audit(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);

        $layanan = new class extends AiAgentService
        {
            public function __construct() {}

            public function analyzeDenganHasil(Report $report): string
            {
                return self::HASIL_STATUS_BERUBAH;
            }
        };
        $this->app->instance(AiAgentService::class, $layanan);

        $sisa = null;
        $ref = new ReflectionMethod(AdminController::class, 'jalankanAnalisisSesudahAksi');
        $ref->setAccessible(true);
        $argumen = [$report, 'setujui laporan', &$sisa];
        $hasil = $ref->invokeArgs(app(AdminController::class), $argumen);

        $this->assertSame('keputusan_admin', $hasil);
        // Reservasi (1->2) dikembalikan ke 1.
        $this->assertSame(1, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->count());
    }

    public function test_reanalyze_race_status_sesudah_pra_dispatch_slot_kembali_tanpa_audit(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);

        // Job -> service: status berpindah sebelum hitungan, analisis
        // menolak dengan HASIL_STATUS_BERUBAH (Hunt 30 B-r04: job kini
        // meneruskan kode hasil analyzeDenganHasil, bukan analyze()).
        $layanan = new class extends AiAgentService
        {
            public function __construct() {}

            public function analyzeDenganHasil(Report $report): string
            {
                $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

                return self::HASIL_STATUS_BERUBAH;
            }
        };
        $this->app->instance(AiAgentService::class, $layanan);

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('error');
        $this->assertStringContainsString('sudah melewati tahap analisis', (string) session('error'));
        $this->assertSame(1, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->count());
    }

    public function test_refund_rate_limiter_kunci_kosong_dan_timer_lewat_tidak_memberi_kuota_ekstra(): void
    {
        // Kunci kosong: decrement tidak boleh membuat attempts -1.
        $this->panggilAdmin('kembalikanSlotRateLimiter', ['uji-refund-kosong', 600, 'uji-refund-kosong-kunci']);
        $this->assertSame(0, RateLimiter::attempts('uji-refund-kosong'));
        RateLimiter::hit('uji-refund-kosong', 600);
        $this->assertSame(1, RateLimiter::attempts('uji-refund-kosong'));

        // Timer jendela asal sudah lewat (penghitung tanpa timer):
        // refund tidak decrement.
        Cache::put('uji-refund-timer-lewat', 3, 600);
        $this->assertSame(0, RateLimiter::availableIn('uji-refund-timer-lewat'));
        $this->panggilAdmin('kembalikanSlotRateLimiter', ['uji-refund-timer-lewat', 600, 'uji-refund-timer-lewat-kunci']);
        $this->assertSame(3, RateLimiter::attempts('uji-refund-timer-lewat'));

        // Jendela hidup normal: refund mengurangi tepat satu.
        RateLimiter::hit('uji-refund-normal', 600);
        RateLimiter::hit('uji-refund-normal', 600);
        $this->panggilAdmin('kembalikanSlotRateLimiter', ['uji-refund-normal', 600, 'uji-refund-normal-kunci']);
        $this->assertSame(1, RateLimiter::attempts('uji-refund-normal'));
    }

    public function test_audit_penolakan_kuota_dedup_per_pemicu_dihapus_saat_slot_kembali_dan_fail_soft(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $reservasi = ['jenis' => 'habis', 'sisa' => 600];

        $this->panggilAdmin('auditPenolakanKuotaAnalisis', [$report, 'tombol analisis ulang', $reservasi]);
        $this->panggilAdmin('auditPenolakanKuotaAnalisis', [$report, 'aksi admin (setujui laporan)', $reservasi]);
        $this->panggilAdmin('auditPenolakanKuotaAnalisis', [$report, 'tombol analisis ulang', $reservasi]);

        // Pemicu berbeda tidak saling menelan; pemicu sama terdedup.
        $this->assertSame(2, AdminAuditLog::where('aksi', 'analisis_ulang_laporan')
            ->where('detail', 'like', '%tidak dijalankan%')->count());

        // Slot kembali menghapus dedup: episode berikutnya tercatat.
        $this->panggilAdmin('kembalikanSlotKuotaAnalisis', [$report]);
        $this->panggilAdmin('auditPenolakanKuotaAnalisis', [$report, 'tombol analisis ulang', $reservasi]);
        $this->assertSame(3, AdminAuditLog::where('aksi', 'analisis_ulang_laporan')
            ->where('detail', 'like', '%tidak dijalankan%')->count());

        // Cache::add melempar = fail-soft, bukan 500 sesudah aksi status.
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('cache mati'));
        $this->panggilAdmin('auditPenolakanKuotaAnalisis', [$report, 'aksi admin (ubah laporan)', $reservasi]);
        $this->assertTrue(true);
    }

    public function test_service_analyze_dengan_hasil_membedakan_status_berubah(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->assertSame(
            AiAgentService::HASIL_STATUS_BERUBAH,
            app(AiAgentService::class)->analyzeDenganHasil($report)
        );
        $this->assertFalse(app(AiAgentService::class)->analyze($report));
    }

    // ---------- Lockout konfirmasi ----------

    public function test_lockout_bersih_pada_masa_depan_diclamp_dan_tombstone_bertahan(): void
    {
        $admin = $this->loginAdmin();
        Cache::put('konfirmasi-sandi:'.$admin->id, [
            'gagal' => 0,
            'pending' => [],
            'jendela_selesai' => null,
            'generasi' => 2,
            'bersih_pada' => now()->timestamp + 3600, // masa depan (detik, format lama)
        ], 1200);

        $state = $this->panggilAdmin('bacaStateKonfirmasi');
        $sekarangMs = (int) (microtime(true) * 1000);
        $this->assertLessThanOrEqual($sekarangMs + 1000, $state['bersih_pada']);
        $this->assertGreaterThan($sekarangMs - 5000, $state['bersih_pada']);

        // State kosong + tombstone tua (>15 menit, <24 jam) tidak dihapus.
        $state['bersih_pada'] = $sekarangMs - 20 * 60 * 1000;
        $this->panggilAdmin('simpanStateKonfirmasi', [$state]);
        $tersimpan = Cache::get('konfirmasi-sandi:'.$admin->id);
        $this->assertIsArray($tersimpan);
        $this->assertSame(2, $tersimpan['generasi']);
    }

    public function test_lockout_token_milidetik_reservasi_sesudah_bersih_detik_sama_tidak_diabaikan(): void
    {
        $admin = $this->loginAdmin();

        // Token reservasi baru beresolusi milidetik.
        $token = $this->panggilAdmin('reservasiSlotKonfirmasi', ['uji']);
        $bagian = explode('.', $token);
        $this->assertGreaterThan(100_000_000_000, (int) $bagian[1]);
        $this->panggilAdmin('lepaskanSlotKonfirmasi', ['uji', $token]);

        $bersihMs = (int) (microtime(true) * 1000) - 400;
        Cache::put('konfirmasi-sandi:'.$admin->id, [
            'gagal' => 0,
            'pending' => [],
            'jendela_selesai' => null,
            'generasi' => 3,
            'bersih_pada' => $bersihMs,
        ], 1200);

        // Token basi SEBELUM pembersihan: diabaikan.
        $this->panggilAdmin('catatGagalKonfirmasi', ['uji', 'tokenlama.'.($bersihMs - 200).'.3']);
        $this->assertSame(0, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);

        // Token basi SESUDAH pembersihan (detik yang sama): terhitung.
        $this->panggilAdmin('catatGagalKonfirmasi', ['uji', 'tokenbaru.'.($bersihMs + 200).'.3']);
        $this->assertSame(1, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);
    }

    public function test_lockout_catat_gagal_mutasi_cache_gagal_sinyal_sibuk_bukan_senyap(): void
    {
        $this->loginAdmin();
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('cache mati'));

        try {
            $this->panggilAdmin('catatGagalKonfirmasi', ['uji', 'token.123.0']);
            $this->fail('catatGagalKonfirmasi harus melempar sinyal sistem sibuk');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'Sistem sedang sibuk mencatat percobaan konfirmasi kata sandi',
                $e->errors()['current_password'][0] ?? ''
            );
        }
    }

    // ---------- Report helper ----------

    public function test_photo_path_tercatat_hanya_path_nyata(): void
    {
        foreach ([null, '', '   ', 'placeholder.jpg', ' placeholder.jpg '] as $path) {
            $report = new Report;
            $report->forceFill(['photo_path' => $path]);
            $this->assertFalse($report->photoPathTercatat(), var_export($path, true));
        }

        $report = new Report;
        $report->forceFill(['photo_path' => 'reports/foto-asli.jpg']);
        $this->assertTrue($report->photoPathTercatat());
    }
}
