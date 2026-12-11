<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 10 — KELOMPOK 3 "Admin":
 * H10-04 (tampilkan lagi + tab Tersembunyi), H10-05 (filter Aspirasi),
 * H10-06 (data-confirm tombol sembunyikan), H10-R07 (audit di dalam
 * transaksi), H10-R10 (regenerasi sesi sesudah ganti email),
 * S-13 (double-click Setujui), S-14 (tautan Riwayat Audit di sidebar).
 */
class Hunt10AdminTest extends TestCase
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
        // H12-M6 (agen lain): EnsureAdmin kini menolak sesi admin
        // tanpa stempel login (admin_login_at) bila
        // password_changed_at terisi — login via form menulis stempel
        // itu, actingAs tidak. Tanpa baris ini semua tes admin di
        // file ini 302 ke /admin/login.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function hiddenReport(array $overrides = []): Report
    {
        $report = $this->createReport(array_merge(['status' => Report::STATUS_SELESAI], $overrides));
        $report->forceFill(['is_hidden' => true])->save();

        return $report;
    }

    // ------------------------------------------------------------------
    // H10-04 — tampilkan lagi (unhide)
    // ------------------------------------------------------------------

    public function test_h10_04_admin_bisa_menampilkan_lagi_laporan_tersembunyi(): void
    {
        $report = $this->hiddenReport();

        $this->loginAdmin();
        $response = $this->post(route('admin.reports.unhide', ['report' => $report->id]));

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertFalse($report->fresh()->is_hidden);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'tampilkan_laporan',
            'detail' => $report->tracking_code.' ditampilkan lagi di daftar',
        ]);
    }

    public function test_h10_04_laporan_tersembunyi_muncul_lagi_di_daftar_sesudah_ditampilkan(): void
    {
        $report = $this->hiddenReport();

        $this->loginAdmin();
        $this->post(route('admin.reports.unhide', ['report' => $report->id]));

        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee($report->tracking_code);
    }

    public function test_h10_04_tamu_tidak_bisa_menampilkan_lagi_laporan(): void
    {
        $report = $this->hiddenReport();

        $this->post(route('admin.reports.unhide', ['report' => $report->id]))
            ->assertRedirect(route('admin.login'));

        $this->assertTrue($report->fresh()->is_hidden);
    }

    public function test_h10_04_tab_tersembunyi_menampilkan_laporan_tersembunyi_saja(): void
    {
        $hidden = $this->hiddenReport();
        $visible = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();

        // Daftar biasa: tersembunyi tidak tampil.
        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertDontSee($hidden->tracking_code)
            ->assertSee($visible->tracking_code);

        // Tab Tersembunyi: hanya yang tersembunyi yang tampil,
        // beserta tombol tampilkan-lagi.
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee($hidden->tracking_code)
            ->assertDontSee($visible->tracking_code)
            ->assertSee('Tampilkan lagi')
            ->assertSee('Tersembunyi');
    }

    public function test_h10_04_pencarian_admin_menemukan_laporan_tersembunyi_lewat_tab(): void
    {
        $hidden = $this->hiddenReport(['title' => 'Jembatan gantung putus di desa seberang']);

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1, 'q' => 'Jembatan gantung']))
            ->assertOk()
            ->assertSee($hidden->tracking_code);
    }

    public function test_h10_04_halaman_detail_laporan_tersembunyi_punya_tombol_tampilkan_lagi(): void
    {
        $report = $this->hiddenReport();

        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Tampilkan lagi di daftar')
            ->assertSee(route('admin.reports.unhide', ['report' => $report->id]), false);
    }

    // ------------------------------------------------------------------
    // H10-05 — Aspirasi memfilter laporan tersembunyi
    // ------------------------------------------------------------------

    public function test_h10_05_daftar_aspirasi_tidak_menampilkan_laporan_tersembunyi(): void
    {
        $hidden = $this->hiddenReport(['aspirasi' => 'Mohon jembatan segera diperbaiki.']);
        $visible = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'aspirasi' => 'Mohon jembatan segera diperbaiki.',
        ]);

        $this->loginAdmin();
        $this->get(route('admin.aspirations.index'))
            ->assertOk()
            ->assertDontSee($hidden->tracking_code)
            ->assertSee($visible->tracking_code);
    }

    // ------------------------------------------------------------------
    // H10-06 — tombol sembunyikan memakai data-confirm, bukan onsubmit
    // ------------------------------------------------------------------

    public function test_h10_06_tombol_sembunyikan_tanpa_onsubmit_dan_pakai_data_confirm(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $response = $this->get(route('admin.reports.index'));

        $response->assertOk();
        $response->assertSee($report->tracking_code);
        // Satu-satunya inline handler di view sudah dihapus: tidak ada
        // lagi atribut onsubmit di halaman ini.
        $response->assertDontSee('onsubmit=', false);
        // Konfirmasi tetap ada lewat pola data-confirm (ditangani
        // admin.js:397-401, sama seperti tombol Hapus cerita).
        // H13 (ZIP #69): teks diperjelas — "dari daftar admin" +
        // "tetap tampil publik — ini BUKAN hapus" supaya X tidak
        // dikira hapus permanen.
        // ZIP #88: teks X tahap 1 (semua status) menyebut tab
        // Tersembunyi + BUKAN hapus permanen.
        $response->assertSee('data-confirm="Sembunyikan laporan ini dari daftar admin? Laporan masuk tab Tersembunyi dan tetap tersimpan — tampilan publiknya tidak berubah', false);
    }

    // ------------------------------------------------------------------
    // H10-R07 — audit tetap tercatat pada jalur sukses sesudah
    // dipindah ke dalam transaksi (hide / ganti kata sandi / ganti email)
    // ------------------------------------------------------------------

    public function test_h10_r07_sembunyikan_mencatat_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $this->post(route('admin.reports.hide', ['report' => $report->id]))
            ->assertRedirect();

        $this->assertTrue($report->fresh()->is_hidden);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'sembunyikan_laporan']);
    }

    public function test_h10_r07_ganti_kata_sandi_mencatat_audit(): void
    {
        $this->loginAdmin();
        $response = $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'KataSandiBaru123!@#',
            'password_confirmation' => 'KataSandiBaru123!@#',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'ganti_kata_sandi']);
    }

    public function test_h10_r07_ganti_email_mencatat_audit(): void
    {
        $this->loginAdmin();
        $response = $this->post(route('admin.settings.email'), [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'admin123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        // S-2 (Hunt 17): permintaan dicatat sebagai 'minta_ganti_email';
        // 'ganti_email' baru tercatat saat tautan konfirmasi diklik.
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'minta_ganti_email',
            'detail' => 'admin@lampungcare.local → admin.baru@lampungcare.local',
        ]);

        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin.baru@lampungcare.local']
        );
        $this->get($tautan)->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ganti_email',
            'detail' => 'admin@lampungcare.local → admin.baru@lampungcare.local',
        ]);
    }

    // ------------------------------------------------------------------
    // H10-R10 — ganti email meregenerasi sesi (sesi tetap hidup,
    // admin tidak terlempar sesudah ganti email)
    // ------------------------------------------------------------------

    public function test_h10_r10_sesi_admin_tetap_hidup_sesudah_ganti_email(): void
    {
        $this->loginAdmin();
        $this->post(route('admin.settings.email'), [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'admin123',
        ])->assertRedirect();

        // S-2 (Hunt 17): email belum berubah sampai tautan konfirmasi
        // diklik, tapi sesi admin tetap hidup sesudah permintaan.
        $this->assertSame(
            'admin@lampungcare.local',
            User::where('email', 'admin@lampungcare.local')->first()->email
        );
        $this->get(route('admin.dashboard'))->assertOk();

        // Klik tautan konfirmasi: email berubah, sesi tetap hidup
        // (diregenerasi, bukan dihancurkan).
        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin.baru@lampungcare.local']
        );
        $this->get($tautan)->assertRedirect();

        $this->assertSame(
            'admin.baru@lampungcare.local',
            User::where('email', 'admin.baru@lampungcare.local')->first()->email
        );

        // Sesi teregenerasi, bukan dihancurkan: admin masih login.
        $this->get(route('admin.dashboard'))->assertOk();
    }

    // ------------------------------------------------------------------
    // S-13 — double-click Setujui: satu request = tepat satu tahap
    // ------------------------------------------------------------------

    public function test_s13_setujui_maju_tepat_satu_tahap(): void
    {
        // H12-M1 + H12-M3: approve dari baru_masuk memajukan SATU
        // tahap (baru_masuk -> diperiksa_ai) lalu langsung memicu
        // analisis sinkron, jadi status AKHIR adalah menunggu_admin
        // dengan ai_analyzed_at terisi — bukan berhenti di
        // diperiksa_ai tanpa analisis. Riwayat mencatat kedua
        // langkah (setujui + analisis), audit tepat satu baris.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_BARU,
        ])->assertRedirect();

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)->count());
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_ADMIN)->count());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'setujui_laporan')->count());
    }

    public function test_s13_dua_klik_bersamaan_dari_status_yang_sama_tidak_mengulang_tahap(): void
    {
        // H12-M1: dua klik "Setujui" yang bersamaan — keduanya
        // membawa dari_status=baru_masuk (status saat form dirender).
        // Klik pertama maju + analisis (akhir: menunggu_admin); klik
        // kedua membaca status segar ≠ dari_status dan DITOLAK rapi
        // ("sudah berubah — muat ulang") tanpa riwayat/audit ganda.
        // Perilaku lama (dua approve berurutan maju dua tahap lewat
        // dua baris audit) SUDAH TIDAK BERLAKU.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $stale = Report::find($report->id);

        $this->loginAdmin();
        // Satu GET dulu supaya sesi + URL sebelumnya ada untuk back().
        $this->get(route('admin.reports.index'))->assertOk();

        $controller = app(AdminController::class);
        $controller->approveReport(Request::create('/setujui', 'POST', ['dari_status' => Report::STATUS_BARU]), $stale);
        $controller->approveReport(Request::create('/setujui', 'POST', ['dari_status' => Report::STATUS_BARU]), $stale);

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
        $stages = ReportStatusHistory::where('report_id', $report->id)
            ->whereIn('status', [Report::STATUS_AI, Report::STATUS_ADMIN])
            ->orderBy('id')->pluck('status')->all();
        // Satu tahap setujui + satu langkah analisis — tidak ada
        // tahap yang diulang atau dilompati oleh klik ganda.
        $this->assertSame([Report::STATUS_AI, Report::STATUS_ADMIN], $stages);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'setujui_laporan')->count());
    }

    public function test_s13_setujui_laporan_selesai_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $response = $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_SELESAI,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(Report::STATUS_SELESAI, $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // S-14 — tautan Riwayat Audit di sidebar
    // ------------------------------------------------------------------

    public function test_s14_sidebar_memuat_tautan_riwayat_audit(): void
    {
        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Riwayat Audit')
            ->assertSee(route('admin.audit-log'), false);
    }
}
