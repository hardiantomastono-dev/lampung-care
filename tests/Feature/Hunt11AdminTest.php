<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 11 — KELOMPOK C "aksi admin":
 * H11-04 (filter tab Tersembunyi kehilangan ?hidden=1),
 * H11-05 (race double-submit aksi status admin),
 * R11-08 (data-confirm tombol tampilkan-lagi),
 * R11-14 (audit cerita di dalam transaksi),
 * R11-16 (label tab Tersembunyi — publik tetap tampil),
 * R11-19 (tombol X disembunyikan bila sudah tersembunyi).
 */
class Hunt11AdminTest extends TestCase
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

    private function hiddenReport(array $overrides = []): Report
    {
        $report = $this->createReport(array_merge(['status' => Report::STATUS_SELESAI], $overrides));
        $report->forceFill(['is_hidden' => true])->save();

        return $report;
    }

    // ------------------------------------------------------------------
    // H11-04 — pencarian/filter di tab Tersembunyi mempertahankan
    // ?hidden=1 (hidden input di partial filter + topbar)
    // ------------------------------------------------------------------

    public function test_h11_04_tab_tersembunyi_memuat_hidden_input_filter_dan_topbar(): void
    {
        $this->loginAdmin();

        $response = $this->get(route('admin.reports.index', ['hidden' => 1]));
        $response->assertOk();
        // Form filter, form pencarian topbar, dan form ekspor CSV
        // (H20-M2) — semuanya harus membawa hidden=1 supaya
        // ketik/filter/ekspor tidak pindah ke daftar biasa.
        $this->assertSame(3, substr_count($response->getContent(), 'name="hidden" value="1"'));
    }

    public function test_h11_04_daftar_biasa_tidak_memuat_hidden_input(): void
    {
        $this->loginAdmin();

        $response = $this->get(route('admin.reports.index'));
        $response->assertOk();
        $this->assertSame(0, substr_count($response->getContent(), 'name="hidden" value="1"'));
    }

    public function test_h11_04_pencarian_di_tab_tersembunyi_tetap_di_tab(): void
    {
        $hidden = $this->hiddenReport(['title' => 'Jembatan gantung putus di desa seberang']);
        $visible = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1, 'q' => 'Jembatan gantung']))
            ->assertOk()
            ->assertSee($hidden->tracking_code)
            ->assertDontSee($visible->tracking_code)
            ->assertSee('name="hidden" value="1"', false);
    }

    // ------------------------------------------------------------------
    // H11-05 — double-submit berurutan aksi status: klik kedua
    // ditolak rapi, tepat satu riwayat + satu audit
    // ------------------------------------------------------------------

    public function test_h11_05_dua_kali_tandai_selesai_hanya_satu_riwayat_dan_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->loginAdmin();
        $this->post(route('admin.reports.complete', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->post(route('admin.reports.complete', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(Report::STATUS_SELESAI, $report->fresh()->status);
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_SELESAI)->count());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'selesai_laporan')->count());
    }

    public function test_h11_05_dua_kali_tolak_hanya_satu_riwayat_dan_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->loginAdmin();
        $this->post(route('admin.reports.reject', ['report' => $report->id]), ['alasan' => 'Laporan ini di luar kewenangan kami.'])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->post(route('admin.reports.reject', ['report' => $report->id]), ['alasan' => 'Laporan ini di luar kewenangan kami.'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(Report::STATUS_TOLAK, $report->fresh()->status);
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_TOLAK)->count());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'tolak_laporan')->count());
    }

    public function test_h11_05_dua_kali_kembalikan_dari_model_basi_mengulang_analisis(): void
    {
        // H12-M3 MENGUBAH perilaku ini: returnReport kini langsung
        // menjalankan analisis sesudah kembali ke diperiksa_ai, dan
        // analisis mengembalikan laporan ke menunggu_admin — jadi
        // klik kedua (dari model basi yang sama) membaca status segar
        // menunggu_admin dan SAH mengembalikan lagi. Dua klik = dua
        // putaran kembali + analisis; bukan lagi "hanya satu riwayat
        // dan audit". Final: menunggu_admin + ai_analyzed_at terisi.
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $stale = Report::find($report->id);

        $this->loginAdmin();
        $this->get(route('admin.reports.index'))->assertOk();

        $controller = app(AdminController::class);
        $controller->returnReport($stale);
        $controller->returnReport($stale);

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
        $this->assertSame(2, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)->count());
        $this->assertSame(2, AdminAuditLog::where('aksi', 'kembalikan_laporan')->count());
    }

    public function test_h11_05_dua_kali_sembunyikan_hanya_satu_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $this->post(route('admin.reports.hide', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        // Klik kedua: sudah tersembunyi → sukses "sudah", tanpa audit baru.
        $this->post(route('admin.reports.hide', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($report->fresh()->is_hidden);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'sembunyikan_laporan')->count());
    }

    public function test_h11_05_dua_kali_tampilkan_lagi_hanya_satu_audit(): void
    {
        $report = $this->hiddenReport();

        $this->loginAdmin();
        $this->post(route('admin.reports.unhide', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->post(route('admin.reports.unhide', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse($report->fresh()->is_hidden);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'tampilkan_laporan')->count());
    }

    public function test_h11_05_dua_kali_ubah_laporan_dari_model_basi_hanya_satu_riwayat_dan_audit(): void
    {
        // Simulasi dua kirim form Ubah yang bersamaan dari status
        // baru_masuk yang sama (model basi dipakai dua kali).
        // Kirim kedua harus ditolak: status segar sudah AI, bukan
        // lagi baru_masuk seperti saat validasi.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $stale = Report::find($report->id);

        $this->loginAdmin();
        $this->get(route('admin.reports.index'))->assertOk();

        $payload = ['status' => Report::STATUS_AI, 'urgency' => 'sedang', 'versi_laporan' => AdminController::versiLaporan($stale)]; // H20-r09 token wajib; kirim kedua basi
        $controller = app(AdminController::class);
        $controller->updateReport(Request::create('/ubah', 'PUT', $payload), $stale);
        $controller->updateReport(Request::create('/ubah', 'PUT', $payload), $stale);

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)->count());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ubah_laporan')->count());
    }

    public function test_h11_05_dua_kali_terbit_dan_tarik_cerita_hanya_satu_audit_masing_masing(): void
    {
        $story = Story::create([
            'title' => 'Cerita Uji Terbit Ganda',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
            'author_name' => 'Warga Uji',
        ]);

        $this->loginAdmin();
        $this->post(route('admin.stories.publish', ['story' => $story->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->post(route('admin.stories.publish', ['story' => $story->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNotNull($story->fresh()->published_at);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'terbit_cerita')->count());

        $this->post(route('admin.stories.unpublish', ['story' => $story->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->post(route('admin.stories.unpublish', ['story' => $story->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull($story->fresh()->published_at);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'tarik_cerita')->count());
    }

    public function test_h11_05_dua_kali_ganti_foto_dari_model_basi_foto_kedua_ditolak(): void
    {
        Storage::fake('public');

        // Simulasi dua kirim ganti foto yang bersamaan dari model
        // basi yang sama: kirim kedua harus ditolak (foto segar
        // sudah bukan foto awal) dan file barunya ikut dihapus
        // supaya tidak yatim.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $stale = Report::find($report->id);

        $this->loginAdmin();
        $this->get(route('admin.reports.index'))->assertOk();

        $controller = app(AdminController::class);
        $controller->updatePhoto(
            Request::create('/foto', 'POST', [], [], ['photo' => $this->realSmallJpeg('foto-pertama.jpg')]),
            $stale
        );
        $pathPertama = $report->fresh()->photo_path;
        $this->assertNotSame('reports/contoh.jpg', $pathPertama);

        $controller->updatePhoto(
            Request::create('/foto', 'POST', [], [], ['photo' => $this->realSmallJpeg('foto-kedua.jpg')]),
            $stale
        );

        $this->assertSame($pathPertama, $report->fresh()->photo_path);
        // Hanya file foto pertama yang tersimpan; file kedua yang
        // ditolak ikut dihapus (tidak ada file yatim).
        // H20-r06: foto laporan di disk privat 'foto'.
        $this->assertSame([$pathPertama], Storage::disk('foto')->allFiles('reports'));
    }

    public function test_h11_05_admin_js_menonaktifkan_tombol_submit_form_aksi(): void
    {
        $js = file_get_contents(base_path('public/js/admin.js'));

        $this->assertStringContainsString('form[action*="/admin/laporan/"]', $js);
        $this->assertStringContainsString('form[action*="/admin/cerita/"]', $js);
        $this->assertStringContainsString('btn.disabled = true', $js);
        // Didaftar di event submit (bukan click) supaya data-confirm
        // tidak rusak: batal konfirmasi = submit tidak jalan.
        $this->assertStringContainsString("addEventListener('submit'", $js);
    }

    // ------------------------------------------------------------------
    // R11-08 — tombol "Tampilkan lagi" memakai data-confirm
    // ------------------------------------------------------------------

    public function test_r11_08_tombol_tampilkan_lagi_pakai_data_confirm(): void
    {
        $report = $this->hiddenReport();

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee('data-confirm="Tampilkan lagi laporan ini di daftar admin?"', false);
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('data-confirm="Tampilkan lagi laporan ini di daftar admin?"', false);
    }

    // ------------------------------------------------------------------
    // R11-14 — audit cerita tercatat bersama simpan/ubah/hapus
    // (satu transaksi: simpan + AdminAuditLog::catat)
    // ------------------------------------------------------------------

    public function test_r11_14_buat_cerita_mencatat_audit(): void
    {
        $this->loginAdmin();
        $this->post(route('admin.stories.store'), [
            'title' => 'Cerita Audit Baru',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
            'author_name' => 'Warga Uji',
        ])->assertRedirect(route('admin.stories.index'));

        $story = Story::where('title', 'Cerita Audit Baru')->firstOrFail();
        $this->assertNotNull($story);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'buat_cerita',
            'detail' => 'Cerita Audit Baru',
        ]);
    }

    public function test_r11_14_ubah_cerita_mencatat_audit(): void
    {
        $story = Story::create([
            'title' => 'Cerita Audit Lama',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
        ]);

        $this->loginAdmin();
        $this->put(route('admin.stories.update', ['story' => $story->id]), [
            'versi_cerita' => AdminController::versiCerita($story->fresh()),
            'title' => 'Cerita Audit Diubah',
            'body' => str_repeat('Isi cerita yang sudah diubah dan cukup panjang untuk validasi. ', 3),
        ])->assertRedirect(route('admin.stories.index'));

        $this->assertSame('Cerita Audit Diubah', $story->fresh()->title);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ubah_cerita',
            'detail' => 'Cerita Audit Diubah',
        ]);
    }

    public function test_r11_14_hapus_cerita_mencatat_audit(): void
    {
        $story = Story::create([
            'title' => 'Cerita Audit Hapus',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
        ]);

        $this->loginAdmin();
        $this->delete(route('admin.stories.destroy', ['story' => $story->id]), [
            'current_password' => 'admin123',
        ])
            ->assertRedirect(route('admin.stories.index'));

        $this->assertNull(Story::find($story->id));
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'hapus_cerita',
            'detail' => 'Cerita Audit Hapus',
        ]);
    }

    // ------------------------------------------------------------------
    // R11-16 — label tab Tersembunyi jelas: hanya dari daftar admin,
    // laporan TETAP tampil penuh di publik (perilaku tidak diubah)
    // ------------------------------------------------------------------

    public function test_r11_16_tab_tersembunyi_menjelaskan_laporan_tetap_tampil_publik(): void
    {
        $this->hiddenReport();

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee('hanya menyembunyikan laporan dari daftar admin')
            ->assertSee('tampilan publik tidak berubah');
    }

    public function test_r11_16_laporan_tersembunyi_tetap_tampil_di_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $hidden = $this->hiddenReport(['title' => 'Laporan tersembunyi tetap publik']);

        $this->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Laporan tersembunyi tetap publik');
    }

    // ------------------------------------------------------------------
    // R11-19 — tombol X sembunyikan tidak tampil bila sudah tersembunyi
    // ------------------------------------------------------------------

    public function test_r11_19_tombol_x_tampil_untuk_selesai_belum_tersembunyi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee($report->tracking_code)
            ->assertSee('lc-report-hide-btn', false);
    }

    public function test_r11_19_tombol_x_tidak_tampil_di_tab_tersembunyi(): void
    {
        $hidden = $this->hiddenReport();

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee($hidden->tracking_code)
            ->assertSee('Tampilkan lagi')
            ->assertDontSee('lc-report-hide-btn', false);
    }
}
