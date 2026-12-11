<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Institution;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use App\Services\KodeMasukService;
use App\Support\Tombol419;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 25 (ZIP #113): 4 SEDANG + 21 RINGAN [LANGSUNG]. */
class Hunt25Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function loginAdmin(string $peran = User::PERAN_ADMIN): User
    {
        $admin = User::factory()->create([
            'email' => 'admin-uji-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => $peran,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    // SEDANG 1: reservasi slot lockout sebelum bcrypt.
    public function test_lockout_konfirmasi_reservasi_slot_dan_field_lain_melepas_slot(): void
    {
        $admin = $this->loginAdmin();

        // Kata sandi benar + email tidak sah: slot dikembalikan, tidak
        // mengisi lockout.
        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'bukan-email',
        ])->assertSessionHasErrors('email');
        $this->assertSame(0, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0); // Hunt 26 B-r1: state token

        // Lima tebakan salah menghabiskan slot; tebakan benar berikutnya
        // tetap ditolak lockout (slot sudah tereservasi sebelum bcrypt).
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/laporan/ekspor', ['current_password' => 'salah-'.$i])
                ->assertSessionHasErrors('current_password');
        }
        $this->assertSame(5, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0); // Hunt 26 B-r1
        $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'konfirmasi_sandi_gagal_beruntun']);

        // Semua jalur manual memakai reservasi yang sama.
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertGreaterThanOrEqual(6, substr_count($sumber, 'reservasiSlotKonfirmasi('));
        $this->assertStringContainsString("Cache::lock('konfirmasi-sandi-kunci:'", $sumber);
        $this->assertStringContainsString("Cache::lock('nama-staf-kunci'", $sumber);
        // SEDANG 2: lockForUpdate titik sisa + chunk sesi (A-r04).
        $this->assertStringContainsString('lazyById(500', $sumber);
        $this->assertGreaterThanOrEqual(8, substr_count($sumber, 'lockForUpdate()->firstOrFail()'));
    }

    // SEDANG 4 + C-r07: filter mempertahankan mode; tab jujur.
    public function test_filter_mempertahankan_menumpuk_antrean_dan_label_tab_jujur(): void
    {
        $this->loginAdmin();
        $this->get('/admin/laporan?menumpuk=1')->assertOk()
            ->assertSee('name="menumpuk" value="1"', false)
            ->assertSee('Semua Laporan (selain tersembunyi)');
        $this->get('/admin/laporan?antrean=1')->assertOk()
            ->assertSee('name="antrean" value="1"', false);
    }

    // SEDANG 3 + A-r02: label demo efektif di Blade + eager-load user.
    public function test_label_demo_efektif_dan_tidak_n_plus_1(): void
    {
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        $laporan = $this->createReport([
            'user_id' => $demo->id, 'is_demo' => false,
            'status' => Report::STATUS_ADMIN, 'title' => 'Laporan Akun Demo Belakangan',
        ]);
        for ($i = 0; $i < 15; $i++) {
            $warga = User::factory()->create();
            $this->createReport(['user_id' => $warga->id, 'status' => Report::STATUS_ADMIN,
                'title' => 'Laporan Warga Nomor '.$i.' Uji']);
        }

        $this->loginAdmin();
        $this->get('/admin/laporan/'.$laporan->id)->assertOk()->assertSee('DATA DEMO');

        DB::enableQueryLog();
        $this->get('/admin/laporan')->assertOk();
        $queryUser = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'from "users"') && str_contains($q['query'], 'is_demo'))
            ->count();
        DB::disableQueryLog();
        // Eager-load: bukan satu query exists per kartu.
        $this->assertLessThanOrEqual(3, $queryUser);
    }

    // A-r07/B-r4: LIKE publik escape '!' di SQLite.
    public function test_pencarian_publik_escape_like_sqlite(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN,
            'title' => 'Jalan a_b rusak parah sekali']);
        $warga = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($warga);
        $this->get('/permasalahan?q='.urlencode('a_b'))->assertOk()
            ->assertSee('Jalan a_b rusak parah sekali');
        $this->get('/permasalahan?q='.urlencode('aXb'))->assertOk()
            ->assertDontSee('Jalan a_b rusak parah sekali');
    }

    // B-r1 + B-r2: negasi klausa koma/latihan/tidak-lagi-ada; skor frasa.
    public function test_negasi_klausa_koma_dan_skor_klasifikasi_tidak_ganda(): void
    {
        $assessor = new UrgencyAssessor;
        foreach ([
            'Tidak ada korban, banjir besar merendam rumah warga',
            'Bukan sampah masalahnya, banjir merendam rumah',
            'Ini bukan simulasi, banjir sungguhan merendam rumah',
            'Latihan selesai kemarin, banjir sungguhan datang malam ini',
        ] as $deskripsi) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame('tinggi', $assessor->assess($r)['urgency'], $deskripsi);
        }
        $r = new Report(['title' => 'Kondisi desa terkini', 'description' => 'Banjir tidak lagi ada di desa']);
        $this->assertSame('sedang', $assessor->assess($r)['urgency']);

        $classifier = new ReportClassifier;
        $satu = $classifier->suggest(new Report([
            'title' => 'Jembatan retak di desa', 'description' => 'Jembatan retak perlu diperiksa petugas.',
        ]));
        $this->assertSame('infrastruktur', $satu['category_slug']);
        $this->assertSame('sedang', $satu['confidence']);
        $this->assertStringNotContainsString('jembatan,', $satu['alasan']);
    }

    // B-r7: urgensi kosong diurutkan sebagai sedang.
    public function test_urgensi_kosong_diurutkan_sedang(): void
    {
        $kosong = $this->createReport(['status' => Report::STATUS_BARU, 'urgency' => null,
            'title' => 'Laporan Urgensi Kosong Uji']);
        $this->createReport(['status' => Report::STATUS_BARU, 'urgency' => 'rendah',
            'title' => 'Laporan Urgensi Rendah Uji']);
        $kosong->forceFill(['created_at' => now()->subDay()])->save();

        $this->loginAdmin();
        $isi = $this->get('/admin/laporan')->assertOk()->getContent();
        $this->assertLessThan(
            strpos($isi, 'Laporan Urgensi Rendah Uji'),
            strpos($isi, 'Laporan Urgensi Kosong Uji')
        );
    }

    // A-r05/B-r10: kuota + audit analisis ulang; riwayat tidak duplikat.
    public function test_analisis_ulang_kuota_audit_dan_riwayat_tidak_duplikat(): void
    {
        $admin = $this->loginAdmin();
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN,
            'title' => 'Jalan rusak parah di desa', 'description' => 'Jalan rusak parah membahayakan warga desa setiap hari.']);
        $sebelum = ReportStatusHistory::where('report_id', $laporan->id)
            ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')->count();

        $this->post('/admin/laporan/'.$laporan->id.'/analisis-ulang')->assertSessionHas('success');
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'analisis_ulang_laporan', 'admin_id' => $admin->id,
        ]);
        $this->assertSame($sebelum, ReportStatusHistory::where('report_id', $laporan->id)
            ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')->count());

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$laporan->id, 600);
        }
        $this->post('/admin/laporan/'.$laporan->id.'/analisis-ulang')
            ->assertSessionHas('error');
    }

    // A-r06 no-store admin; B-r9 prune surat; B-r11/C-r06 419; C-r08 digit.
    public function test_no_store_prune_surat_419_dan_digit_config(): void
    {
        $this->loginAdmin();
        $respons = $this->get('/admin')->assertOk();
        $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));

        foreach (['cetak_surat_pengantar', 'hapus_laporan'] as $aksiLama) {
            DB::table('admin_audit_logs')->insert(['admin_id' => auth('admin')->id(), 'aksi' => $aksiLama,
                'detail' => 'lama', 'created_at' => now()->subDays(100)]);
        }
        $this->artisan('audit-log:prune')->assertExitCode(0);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'cetak_surat_pengantar']);
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'hapus_laporan']);

        $tombol = Tombol419::tombol('email/verification-notification');
        $this->assertSame('verification.notice', $tombol[0]['route']);
        $view419 = file_get_contents(resource_path('views/errors/419.blade.php'));
        $this->assertStringContainsString('Tombol419::tombol', $view419);
        $this->assertStringNotContainsString('asalWarga419', $view419);

        config(['otp.length' => 8]);
        $this->assertStringContainsString('8 digit', KodeMasukService::pesanStatusKirim(KodeMasukService::HASIL_TERKIRIM));
    }

    // B-r8: audit ekspor default jujur + pengosongan dinas tercatat.
    public function test_audit_ekspor_default_dan_pengosongan_dinas(): void
    {
        $this->loginAdmin();
        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $respons->streamedContent();
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->latest('id')->first();
        $this->assertStringContainsString('default-disetujui', (string) $audit->detail);
        $this->assertStringNotContainsString('status=semua', (string) $audit->detail);

        $dinas = Institution::first();
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN, 'institution_id' => $dinas->id]);
        $this->put('/admin/laporan/'.$laporan->id, [
            'status' => Report::STATUS_ADMIN,
            'urgency' => $laporan->urgencyOrDefault(),
            'institution_id' => '',
            'versi_laporan' => AdminController::versiLaporan($laporan->fresh()),
        ])->assertSessionHas('success');
        $auditUbah = AdminAuditLog::where('aksi', 'ubah_laporan')->latest('id')->first();
        $this->assertStringContainsString('dinas tujuan', (string) $auditUbah->detail);
    }

    // C-r01 edit final nonaktif; C-r02/C-r03/C-r04 teks jujur; tren agregat.
    public function test_edit_final_nonaktif_teks_jujur_dan_tren(): void
    {
        $this->loginAdmin(User::PERAN_PETUGAS);
        $final = $this->createReport(['status' => Report::STATUS_SELESAI, 'title' => 'Laporan Final Uji Edit']);
        // Petugas tidak punya laporan.kelola — pakai admin biasa untuk edit.
        $this->loginAdmin();
        $this->get('/admin/laporan/'.$final->id.'/ubah')->assertOk()
            ->assertSee('form di bawah hanya untuk dilihat')
            ->assertSee('disabled', false);

        $this->get('/admin/aspirasi')->assertOk()
            ->assertSee('termasuk laporan contoh berlabel DATA DEMO');
        $this->get('/admin/laporan/hari-ini')->assertOk()
            ->assertSee('tidak termasuk laporan contoh (DATA DEMO) dan yang disembunyikan');
        $this->get('/admin')->assertOk()->assertDontSee('Menampilkan 500 laporan terbaru');

        // Tren agregat tetap menghitung laporan minggu ini.
        $this->createReport(['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Tren Minggu Ini']);
        $isi = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('Laporan Tren Minggu Ini', $isi);
    }
}
