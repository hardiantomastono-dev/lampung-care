<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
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
 * H18-r01 (ZIP #86) — returnReport dari status 'diteruskan' (opsi 2,
 * keputusan user 8 Des 14:39): return TETAP DIIZINKAN, tapi wajib
 * disertai alasan minimal 10 karakter (standar yang sama dengan
 * alasan tolak), peringatan "Surat pengantar mungkin sudah dicetak"
 * tampil di halaman detail, dan jejak recall tercatat di riwayat +
 * log audit. Guard lama dipertahankan: return hanya dari
 * menunggu_admin / diteruskan; return dari menunggu_admin tidak
 * berubah (alasan tidak wajib).
 */
class Hunt18R01ReturnDiteruskanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        Storage::fake('public');
        Setting::flushCache();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function riwayatKembali(Report $report): int
    {
        return ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)->count();
    }

    public function test_r01_return_dari_diteruskan_tanpa_alasan_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginAdmin();

        $this->post(route('admin.reports.return', ['report' => $report->id]))
            ->assertSessionHasErrors('alasan');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertSame(0, $this->riwayatKembali($report));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'kembalikan_laporan')->count());
    }

    public function test_r01_return_dari_diteruskan_alasan_pendek_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginAdmin();

        $this->post(route('admin.reports.return', ['report' => $report->id]), [
            'alasan' => 'Salah.',
        ])->assertSessionHasErrors('alasan');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertSame(0, $this->riwayatKembali($report));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'kembalikan_laporan')->count());
    }

    public function test_r01_return_dari_diteruskan_dengan_alasan_lolos_dan_jejak_recall_tercatat(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginAdmin();

        $this->post(route('admin.reports.return', ['report' => $report->id]), [
            'alasan' => 'Dinas tujuan ternyata salah, perlu dikoreksi dulu.',
        ])->assertRedirect()
            ->assertSessionHas('success');

        // H12-M3: return langsung menjalankan analisis ulang, jadi
        // status akhir kembali menunggu_admin (bukan diperiksa_ai).
        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);

        // Jejak recall di riwayat: satu entri kembali ke diperiksa_ai
        // yang menyebut asal diteruskan. H19-M7 (ZIP #92): alasan +
        // bahasa surat pengantar INTERNAL — tidak di catatan riwayat
        // (tampil ke warga), melainkan di detail audit.
        $entri = ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)
            ->orderBy('id')
            ->first();
        $this->assertNotNull($entri);
        $this->assertStringContainsString('dari Diteruskan', $entri->note);
        $this->assertStringNotContainsString('surat pengantar mungkin sudah dicetak', $entri->note);
        $this->assertStringNotContainsString('Dinas tujuan ternyata salah', $entri->note);

        // Jejak recall + alasan lengkap di log audit (internal).
        $audit = AdminAuditLog::where('aksi', 'kembalikan_laporan')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('dikembalikan dari diteruskan', $audit->detail);
        $this->assertStringContainsString('surat pengantar mungkin sudah dicetak', $audit->detail);
        $this->assertStringContainsString('Dinas tujuan ternyata salah', $audit->detail);
    }

    public function test_r01_return_dari_menunggu_admin_tetap_jalan_tanpa_alasan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->loginAdmin();

        $this->post(route('admin.reports.return', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);

        // Riwayat tetap tercatat, tapi TANPA jejak recall (bukan dari
        // diteruskan) dan tanpa alasan.
        $entri = ReportStatusHistory::where('report_id', $report->id)
            ->where('status', Report::STATUS_AI)
            ->orderBy('id')
            ->first();
        $this->assertNotNull($entri);
        $this->assertStringNotContainsString('dari Diteruskan', $entri->note);
        $this->assertStringNotContainsString('surat pengantar', $entri->note);

        $audit = AdminAuditLog::where('aksi', 'kembalikan_laporan')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('dikembalikan dari diteruskan', $audit->detail ?? '');
    }

    public function test_r01_detail_diteruskan_menampilkan_peringatan_surat_pengantar(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginAdmin();

        $html = $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Surat pengantar mungkin sudah dicetak', $html);
        $this->assertStringContainsString('name="alasan"', $html);
        $this->assertStringContainsString('Alasan pengembalian', $html);
    }

    public function test_r01_detail_menunggu_admin_tidak_menampilkan_peringatan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->loginAdmin();

        $html = $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->getContent();

        // Peringatan hanya untuk diteruskan — di halaman
        // menunggu_admin tidak ada peringatan surat pengantar maupun
        // kolom alasan pengembalian. (Form Tolak di halaman ini juga
        // memakai name="alasan", tapi labelnya "Alasan penolakan".)
        $this->assertStringNotContainsString('Surat pengantar mungkin sudah dicetak', $html);
        $this->assertStringNotContainsString('Alasan pengembalian', $html);
    }
}
