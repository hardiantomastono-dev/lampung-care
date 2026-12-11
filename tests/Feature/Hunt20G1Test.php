<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Institution;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 20 G1 (ZIP #97): M1 surat, M2+M5 ekspor, M3 data pelapor
 * per peran, M4+M8+M10 agregat/antrean, r10 preselect dinas,
 * D4 peringatan tanpa hasil analisis.
 */
class Hunt20G1Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'StafBaru#2026Kuat';

    private const SANDI_UTAMA = 'AdminUtama#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        $this->seed(AdminSeeder::class);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make(self::SANDI_UTAMA)]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'staf-'.$peran.'@lampungcare.local',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        return $staf;
    }

    private function loginSebagai(User $user): void
    {
        // Ganti staf di tengah tes: sesi lama membawa hash kata
        // sandi staf sebelumnya (AuthenticateSession menendang).
        $this->flushSession();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // ---- M1 surat pengantar ----

    public function test_m1_surat_hanya_admin_dan_teraudit_cetak_ulang(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        foreach ([User::PERAN_MODERATOR, User::PERAN_PETUGAS, User::PERAN_PENGAMAT] as $peran) {
            $this->loginSebagai($this->buatStaf($peran));
            $this->get(route('admin.reports.surat-pengantar', $report))->assertForbidden();
        }
        $this->assertSame(0, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        $admin = $this->buatStaf(User::PERAN_ADMIN);
        $this->loginSebagai($admin);
        // Hunt 23 S3: GET hanya audit BUKA, bukan CETAK.
        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()
            ->assertSee('Admin Lampung Care')
            ->assertDontSee('Surat ini adalah <strong>cetak ulang</strong>', false);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count());

        // Buka kedua: kaki jujur pernah dibuka, belum tentu dicetak.
        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertSee('pernah dibuka sebelumnya')->assertDontSee('Surat ini adalah <strong>cetak ulang</strong>', false);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        // POST tombol Cetak: audit cetak; sesudah itu penanda cetak ulang.
        $this->post(route('admin.reports.surat-pengantar.cetak', $report), ['konfirmasi_cetak' => '1'])->assertOk();
        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertSee('cetak ulang');

        // Admin Utama: label peran sebenarnya.
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertSee('Admin Utama Lampung Care');
    }

    public function test_m1_surat_selesai_tidak_memohon_tindak_lanjut(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $this->loginSebagai($this->adminUtama());

        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()
            ->assertSee('telah ditandai selesai')
            ->assertDontSee('kami memohon agar laporan ini dapat');
    }

    // ---- M2+M5 ekspor CSV ----

    public function test_m2_ekspor_wajib_kata_sandi_dan_teraudit(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.reports.export'), [])
            ->assertSessionHasErrors('current_password');
        $this->post(route('admin.reports.export'), ['current_password' => 'salah'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(0, AdminAuditLog::where('aksi', 'ekspor_laporan')->count());

        // Hunt 21 r11: audit ditulis sesudah stream selesai —
        // eksekusi stream-nya dulu (streamedContent).
        $this->post(route('admin.reports.export'), ['current_password' => self::SANDI_UTAMA])
            ->assertOk()->streamedContent();
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('1 baris', $audit->detail);
    }

    public function test_m2_moderator_hanya_ekspor_disetujui_admin_boleh_semua(): void
    {
        $menunggu = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $teruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $tolak = $this->createReport(['status' => Report::STATUS_TOLAK]);

        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        // Filter status eksplisit belum disetujui: tetap kosong.
        $csv = $this->post(route('admin.reports.export'), [
            'current_password' => self::SANDI, 'status' => Report::STATUS_ADMIN,
        ])->assertOk()->streamedContent();
        $this->assertStringNotContainsString($menunggu->public_id, $csv);

        $csv = $this->post(route('admin.reports.export'), ['current_password' => self::SANDI])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString($teruskan->public_id, $csv);
        $this->assertStringContainsString($tolak->public_id, $csv);
        $this->assertStringNotContainsString($menunggu->public_id, $csv);

        // Admin: filter eksplisit dihormati.
        $this->loginSebagai($this->adminUtama());
        $csv = $this->post(route('admin.reports.export'), [
            'current_password' => self::SANDI_UTAMA, 'status' => Report::STATUS_ADMIN,
        ])->assertOk()->streamedContent();
        $this->assertStringContainsString($menunggu->public_id, $csv);
    }

    public function test_m5_ekspor_menumpuk_persis_daftar_untuk_admin_bukan_moderator(): void
    {
        $lama = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $lama->forceFill(['is_hidden' => true, 'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)])->save();

        $this->loginSebagai($this->adminUtama());
        $csv = $this->post(route('admin.reports.export'), [
            'current_password' => self::SANDI_UTAMA, 'menumpuk' => 1,
        ])->assertOk()->streamedContent();
        $this->assertStringContainsString($lama->public_id, $csv);

        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        $csv = $this->post(route('admin.reports.export'), [
            'current_password' => self::SANDI, 'menumpuk' => 1,
        ])->assertOk()->streamedContent();
        $this->assertStringNotContainsString($lama->public_id, $csv);
    }

    // ---- M3 data pelapor per peran ----

    public function test_m3_pengamat_tanpa_nama_wa_penuh_alamat_dan_alasan_internal(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
        ]);
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_AI,
            'note' => 'Dikembalikan admin dari Diteruskan ke pemeriksaan — surat pengantar mungkin sudah dicetak. Alasan: rahasia internal xyz',
        ]);
        AdminAuditLog::catat($this->adminUtama()->id, 'kembalikan_laporan',
            $report->tracking_code.' → diperiksa_ai (Alasan: rahasia internal xyz)');

        $this->loginSebagai($this->buatStaf(User::PERAN_PENGAMAT));
        foreach ([
            route('admin.reports.index'),
            route('admin.dashboard'),
            route('admin.reports.today'),
            route('admin.aspirations.index'),
            route('admin.reports.show', $report),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('Budi Santoso', $html, $url);
            $this->assertStringNotContainsString('wa.me/6281234567890', $html, $url);
            $this->assertStringNotContainsString('08123****67890', $html, $url);
        }
        $detail = $this->get(route('admin.reports.show', $report))->assertOk()->getContent();
        $this->assertStringContainsString('08****90', $detail);
        $this->assertStringNotContainsString('RT 03 RW 01', $detail);
        $this->assertStringNotContainsString('rahasia internal xyz', $detail);

        $audit = $this->get(route('admin.audit-log'))->assertOk()->getContent();
        $this->assertStringNotContainsString('rahasia internal xyz', $audit);

        // Moderator tetap seperti sekarang.
        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        $detail = $this->get(route('admin.reports.show', $report))->assertOk()->getContent();
        $this->assertStringContainsString('Budi Santoso', $detail);
        $this->assertStringContainsString('wa.me/6281234567890', $detail);
        $this->assertStringContainsString('RT 03 RW 01', $detail);
        $this->assertStringContainsString('rahasia internal xyz', $detail);
    }

    public function test_m3_petugas_data_pelapor_hanya_cakupannya(): void
    {
        $teruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);

        $this->assertTrue($petugas->bolehLihatDataPelapor($teruskan));
        $menunggu = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->assertFalse($petugas->bolehLihatDataPelapor($menunggu));
        $this->assertSame('', $menunggu->waMeUrlUntuk($petugas));
        $this->assertSame('08****90', $menunggu->waTersamarUntuk($petugas));

        $this->loginSebagai($petugas);
        $this->get(route('admin.reports.show', $teruskan))
            ->assertOk()->assertSee('Budi Santoso')->assertSee('Hubungi via WhatsApp');
    }

    // ---- M4+M8+M10 agregat & antrean ----

    public function test_m4_m8_hero_definisi_badge_peta_dan_cakupan_petugas(): void
    {
        $this->createReport(['status' => Report::STATUS_BARU, 'urgency' => 'tinggi']);
        $this->createReport(['status' => Report::STATUS_AI]);
        $this->createReport(['status' => Report::STATUS_ADMIN]);
        $tersembunyi = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $tersembunyi->forceFill(['is_hidden' => true])->save();
        $this->createReport(['status' => Report::STATUS_BARU, 'is_demo' => true, 'urgency' => 'tinggi']);
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'urgency' => 'tinggi']);
        $this->createReport(['status' => Report::STATUS_SELESAI, 'urgency' => 'tinggi']);

        $this->loginSebagai($this->adminUtama());
        $stats = $this->get(route('admin.dashboard'))->assertOk()->viewData('stats');
        // ZIP #131: kartu dashboard mode demo sama website;
        // badge menu tetap antrean asli (3).
        $this->assertSame(1, $stats['menunggu']);
        $this->assertSame(3, Report::hitungBadgeAntrean());
        $this->assertSame(1, $stats['mendesak']); // demo tinggi baru
        $this->assertSame(1, $stats['total_titik']);
        $this->assertSame(0, $stats['total_titik_demo']);

        $this->loginSebagai($this->buatStaf(User::PERAN_PETUGAS));
        $response = $this->get(route('admin.dashboard'))->assertOk();
        $stats = $response->viewData('stats');
        $this->assertSame(0, $stats['menunggu']);
        $this->assertSame(0, $stats['mendesak']); // mode demo, cakupan petugas tanpa demo
        $this->assertSame(0, $stats['total_titik']);
        $this->assertSame(0, $response->viewData('badgeLainnya'));
        $this->assertSame(2, $response->viewData('tren')['total']);
        $response->assertDontSee('Menunggu Pemeriksaan')
            ->assertDontSee('Laporan Baru Hari Ini');
    }

    public function test_m4_kartu_lainnya_hanya_admin_moderator(): void
    {
        $lainnya = \App\Models\Category::whereDoesntHave('institution')->first();
        $this->assertNotNull($lainnya);
        $this->createReport(['status' => Report::STATUS_ADMIN, 'category_id' => $lainnya->id]);

        $this->loginSebagai($this->buatStaf(User::PERAN_PENGAMAT));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('badgeLainnya', 0)
            ->assertDontSee('menunggu instansi');

        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('badgeLainnya', 1)
            ->assertSee('menunggu instansi');
    }

    public function test_m10_filter_antrean_termasuk_demo_zip128_dan_tautan_memakainya(): void
    {
        $baru = $this->createReport(['status' => Report::STATUS_BARU]);
        $ai = $this->createReport(['status' => Report::STATUS_AI]);
        $admin = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $demo = $this->createReport(['status' => Report::STATUS_BARU, 'is_demo' => true]);
        $sembunyi = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $sembunyi->forceFill(['is_hidden' => true])->save();
        $teruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($this->adminUtama());
        $html = $this->get(route('admin.reports.index', ['antrean' => 1]))
            ->assertOk()->getContent();
        // ZIP #128: demo IKUT tampil di antrean berlabel DATA DEMO.
        foreach ([$baru, $ai, $admin, $demo] as $r) {
            $this->assertStringContainsString($r->tracking_code, $html);
        }
        $this->assertStringContainsString('DATA DEMO', $html);
        foreach ([$sembunyi, $teruskan] as $r) {
            $this->assertStringNotContainsString($r->tracking_code, $html);
        }

        $dasbor = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('antrean=1', $dasbor);
        $this->assertStringContainsString('Lihat antrean', $dasbor);
    }

    // ---- r10 preselect dinas ----

    public function test_r10_preselect_kosong_saran_info_dan_kosongkan_kembali_otomatis(): void
    {
        $katBerdinas = \App\Models\Category::whereHas('institution')->firstOrFail();
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $katBerdinas->id,
        ]);
        $saran = $katBerdinas->institution;

        $this->loginSebagai($this->adminUtama());
        $html = $this->get(route('admin.reports.show', $report))->assertOk()->getContent();
        $this->assertStringContainsString('Saran otomatis:', $html);
        $this->assertStringContainsString($saran->name, $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<option value="'.$saran->id.'"[^>]*selected/', $html);

        // Teruskan kosong: tidak membekukan saran.
        $this->post(route('admin.reports.approve', $report), [
            'dari_status' => Report::STATUS_ADMIN, 'institution_id' => '',
        ])->assertRedirect();
        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertNull($report->fresh()->institution_id);
        $this->assertSame($saran->id, $report->fresh()->dinasEfektif()?->id);

        // Manual tersimpan lalu dikosongkan lewat update = null.
        $manual = Institution::where('id', '!=', $saran->id)->firstOrFail();
        $report->forceFill(['institution_id' => $manual->id])->save();
        $this->put(route('admin.reports.update', $report), [
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'sedang',
            'institution_id' => '',
            'versi_laporan' => \App\Http\Controllers\AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect();
        $this->assertNull($report->fresh()->institution_id);
        $this->assertSame($saran->id, $report->fresh()->dinasEfektif()?->id);
    }

    // ---- D4 peringatan tanpa analisis ----

    public function test_d4_maju_manual_tanpa_analisis_dengan_peringatan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_AI]);
        $this->assertNull($report->ai_analyzed_at);

        $this->loginSebagai($this->adminUtama());
        $this->post(route('admin.reports.approve', $report), [
            'dari_status' => Report::STATUS_AI,
        ])->assertRedirect()
            ->assertSessionHas('warning', fn ($pesan) => str_contains($pesan, 'TANPA hasil analisis'));
        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);

        // Jalur update juga memperingatkan.
        $lain = $this->createReport(['status' => Report::STATUS_AI]);
        $this->put(route('admin.reports.update', $lain), [
            'status' => Report::STATUS_ADMIN,
            'urgency' => 'sedang',
            'versi_laporan' => \App\Http\Controllers\AdminController::versiLaporan($lain->fresh()),
        ])->assertRedirect()
            ->assertSessionHas('warning', fn ($pesan) => str_contains($pesan, 'TANPA hasil analisis'));

        // Dengan hasil analisis: tanpa peringatan.
        $dianalisis = $this->createReport(['status' => Report::STATUS_AI]);
        $dianalisis->forceFill(['ai_analyzed_at' => now()])->save();
        $this->post(route('admin.reports.approve', $dianalisis), [
            'dari_status' => Report::STATUS_AI,
        ])->assertRedirect()->assertSessionMissing('warning');
    }
}
