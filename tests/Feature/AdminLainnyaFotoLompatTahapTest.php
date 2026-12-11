<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\AdminAuditLog;
use App\Models\Category;
use App\Models\Institution;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Item daftar kekurangan Lampung Care — area admin:
 * - Item 11 (S-08): kategori "Lainnya" tanpa dinas otomatis —
 *   penerusan wajib pilih dinas manual + penanda di dasbor.
 * - Item 19 (S-12): ganti foto laporan tercatat di log audit.
 * - Item 21 (H10-R08): lompat tahap hanya dengan alasan wajib
 *   yang tercatat di log audit; transisi normal tetap tanpa alasan.
 */
class AdminLainnyaFotoLompatTahapTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
    }

    /** Kategori "Lainnya" — sengaja tanpa institusi (InstitutionSeeder). */
    private function kategoriLainnya(): Category
    {
        return Category::where('slug', 'lainnya')->firstOrFail();
    }

    private function kategoriBerdinas(): Category
    {
        return Category::whereHas('institution')->orderBy('sort_order')->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Item 11 (S-08a) — teruskan "Lainnya" wajib dinas manual
    // ------------------------------------------------------------------

    public function test_s08_teruskan_lainnya_tanpa_dinas_ditolak_validasi(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriLainnya()->id,
        ]);
        $this->assertNull($report->category->institution);
        $this->assertNull($report->institution_id);

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertSessionHasErrors('institution_id');

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNull($report->fresh()->institution_id);
    }

    public function test_s08_teruskan_lainnya_dengan_dinas_manual_berhasil(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriLainnya()->id,
        ]);
        $dinas = Institution::orderBy('name')->firstOrFail();

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
            'institution_id' => $dinas->id,
        ])->assertRedirect()->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        $this->assertSame($dinas->id, $segar->institution_id);
    }

    public function test_s08_teruskan_kategori_berdinas_tanpa_pilihan_tetap_otomatis(): void
    {
        // Regresi: kategori yang punya dinas otomatis tetap bisa
        // diteruskan tanpa memilih manual (dinas terisi otomatis).
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $kat->id,
        ]);

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        // H20-r10: otomatis tidak membekukan saran.
        $this->assertNull($segar->institution_id);
        $this->assertSame($kat->institution->id, $segar->dinasEfektif()?->id);
    }

    public function test_s08_form_detail_lainnya_menandai_dinas_wajib_dipilih(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriLainnya()->id,
        ]);

        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('dinas tujuan wajib dipilih secara manual', false)
            ->assertSee('name="institution_id" required', false);
    }

    public function test_s08_ubah_laporan_ke_diteruskan_tanpa_dinas_ditolak(): void
    {
        // Jalur edit (updateReport) juga tidak boleh meneruskan
        // "Lainnya" tanpa dinas — sama seperti jalur Teruskan.
        // H17-M1 arah (a): titik awalnya menunggu_admin (sudah
        // dianalisis) — lompat dari baru_masuk kini ditolak di level
        // status, jadi S-08 diuji dari status yang memang boleh maju.
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriLainnya()->id,
        ]);

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'sedang',
            'note' => 'Sudah jelas dinasnya, langsung diteruskan.',
        ])->assertSessionHasErrors('institution_id');

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Item 11 (S-08b) — penanda "Lainnya menunggu instansi" di dasbor
    // ------------------------------------------------------------------

    public function test_s08_dashboard_menampilkan_penanda_lainnya_menunggu_instansi(): void
    {
        $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriLainnya()->id,
        ]);
        // Laporan lain yang TIDAK boleh dihitung: Lainnya tapi masih
        // baru_masuk (belum sampai tahap menunggu_admin).
        $this->createReport([
            'status' => Report::STATUS_BARU,
            'category_id' => $this->kategoriLainnya()->id,
        ]);
        // Laporan menunggu_admin berkategori berdinas juga tidak dihitung.
        $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriBerdinas()->id,
        ]);

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Lainnya')
            ->assertSee('menunggu instansi')
            ->assertSee('1 laporan');
    }

    public function test_s08_dashboard_tanpa_lainnya_menunggu_tidak_menampilkan_penanda(): void
    {
        $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategoriBerdinas()->id,
        ]);

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('menunggu instansi');
    }

    // ------------------------------------------------------------------
    // Item 19 (S-12) — ganti foto tercatat di log audit
    // ------------------------------------------------------------------

    public function test_s12_ganti_foto_mencatat_audit_foto_lama_ke_baru(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('reports/lama.jpg', 'isi-lama');

        $report = $this->createReport(['photo_path' => 'reports/lama.jpg']);

        $this->loginAdmin();
        $this->post(route('admin.reports.photo', ['report' => $report->id]), [
            'photo' => $this->realSmallJpeg('foto-baru.jpg'),
        ])->assertRedirect()->assertSessionHas('success');

        $pathBaru = $report->fresh()->photo_path;
        $this->assertNotSame('reports/lama.jpg', $pathBaru);

        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ganti_foto_laporan',
            'detail' => $report->tracking_code.' foto: reports/lama.jpg → '.$pathBaru,
        ]);
    }

    public function test_s12_ganti_foto_hanya_satu_audit_per_ganti(): void
    {
        // Satu kali ganti foto yang berhasil → tepat satu entri audit
        // (bukan nol, bukan ganda).
        Storage::fake('public');
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->loginAdmin();
        $this->post(route('admin.reports.photo', ['report' => $report->id]), [
            'photo' => $this->realSmallJpeg('foto-baru.jpg'),
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(1, AdminAuditLog::where('aksi', 'ganti_foto_laporan')->count());
    }

    // ------------------------------------------------------------------
    // Item 21 (H10-R08) — lompat tahap hanya dengan alasan wajib
    // ------------------------------------------------------------------

    public function test_h10_r08_lompat_tahap_tanpa_alasan_ditolak_validasi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
        ])->assertSessionHasErrors('note');

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
    }

    public function test_h10_r08_lompat_tahap_dengan_alasan_berhasil_dan_alasan_tercatat_di_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $alasan = 'Dinas sudah memperbaiki di lapangan sebelum status diperbarui.';

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
            'note' => $alasan,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(Report::STATUS_SELESAI, $report->fresh()->status);

        // Alasan tercatat di riwayat status ...
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => Report::STATUS_SELESAI,
            'note' => $alasan,
        ]);
        // ... DAN di log audit.
        $audit = AdminAuditLog::where('aksi', 'ubah_laporan')->firstOrFail();
        $this->assertStringContainsString('lompat tahap', $audit->detail);
        $this->assertStringContainsString($alasan, $audit->detail);
    }

    // H17-M1 arah (a): lompat tahap dari baru_masuk DITOLAK meski
    // ada alasan — laporan baru wajib lewat diperiksa_ai (analisis)
    // dulu. Perilaku lama (lompat baru_masuk → diteruskan diizinkan)
    // ditutup oleh arah (a).
    public function test_h10_r08_lompat_dua_tahap_dari_baru_masuk_ke_diteruskan(): void
    {
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => Report::STATUS_BARU,
            'category_id' => $kat->id,
        ]);
        $alasan = 'Kasus mendesak, langsung diteruskan ke dinas terkait.';

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'tinggi',
            'institution_id' => $kat->institution->id,
            'note' => $alasan,
        ])->assertSessionHasErrors('status');

        $this->assertSame(Report::STATUS_BARU, $report->fresh()->status);
        $this->assertNull($report->fresh()->ai_analyzed_at);
    }

    public function test_h10_r08_transisi_normal_tetap_jalan_tanpa_alasan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'sedang',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);

        // Audit normal TIDAK menandai lompat tahap.
        $audit = AdminAuditLog::where('aksi', 'ubah_laporan')->firstOrFail();
        $this->assertStringNotContainsString('lompat tahap', $audit->detail);
    }

    public function test_h10_r08_mundur_tahap_tetap_ditolak_meski_ada_alasan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_ADMIN,
            'urgency' => 'sedang',
            'note' => 'Alasan apa pun tidak boleh membuat status mundur.',
        ])->assertSessionHasErrors('status');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
    }

    public function test_h10_r08_alasan_lompat_tahap_terlalu_pendek_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
            'note' => 'OK',
        ])->assertSessionHasErrors('note');

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
    }
}
