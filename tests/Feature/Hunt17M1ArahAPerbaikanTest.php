<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\Category;
use App\Models\Report;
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
 * H17-M1 arah (a) — tutup jalur edit yang melewati analisis.
 *
 * Laporan baru_masuk WAJIB lewat diperiksa_ai (analisis) dulu:
 * - baru_masuk → menunggu_admin DITOLAK (transisi normal ditutup).
 * - Lompat tahap dari baru_masuk (mis. → diteruskan) DITOLAK meski
 *   ada alasan — lompat hanya boleh dari status yang sudah
 *   melewati diperiksa_ai (laporan sudah dianalisis).
 * - Alur normal + lompat dari status yang sudah dianalisis tetap
 *   jalan seperti semula.
 */
class Hunt17M1ArahAPerbaikanTest extends TestCase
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

    private function kategoriBerdinas(): Category
    {
        return Category::whereHas('institution')->orderBy('sort_order')->firstOrFail();
    }

    public function test_edit_baru_masuk_ke_menunggu_admin_ditolak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $response = $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_ADMIN,
            'urgency' => 'sedang',
        ]);
        $response->assertSessionHasErrors('status');

        $this->assertStringContainsString(
            'Diperiksa AI',
            $response->getSession()->get('errors')->get('status')[0]
        );

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_BARU, $segar->status);
        $this->assertNull($segar->ai_analyzed_at, 'Laporan yang ditolak maju tidak dianalisis.');
    }

    public function test_edit_baru_masuk_lompat_ke_diteruskan_dengan_alasan_ditolak(): void
    {
        $this->loginAdmin();
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => Report::STATUS_BARU,
            'category_id' => $kat->id,
        ]);

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'tinggi',
            'institution_id' => $kat->institution->id,
            'note' => 'Kasus mendesak, langsung diteruskan ke dinas terkait.',
        ])->assertSessionHasErrors('status');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_BARU, $segar->status);
        $this->assertNull($segar->ai_analyzed_at, 'Lompat dari baru_masuk tidak boleh menganalisis maupun meneruskan.');
    }

    public function test_edit_baru_masuk_ke_diperiksa_ai_memicu_analisis(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_AI,
            'urgency' => 'sedang',
        ])->assertRedirect(route('admin.dashboard'));

        $segar = $report->fresh();
        // Analisis sinkron mendarat di menunggu_admin (pola H16-M2).
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertNotNull($segar->ai_analyzed_at);
    }

    public function test_edit_baru_masuk_ke_ditolak_tetap_bisa(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TOLAK,
            'urgency' => 'sedang',
            'note' => 'Laporan duplikat dari laporan sebelumnya.',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertSame(Report::STATUS_TOLAK, $report->fresh()->status);
    }

    public function test_alur_normal_tetap_jalan_sampai_diteruskan(): void
    {
        $this->loginAdmin();
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => Report::STATUS_BARU,
            'category_id' => $kat->id,
        ]);

        // baru_masuk → diperiksa_ai (edit, analisis jalan) → menunggu_admin.
        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_AI,
            'urgency' => 'sedang',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertSame(Report::STATUS_ADMIN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);

        // menunggu_admin → diteruskan (tombol Setujui).
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
    }

    public function test_lompat_dari_status_yang_sudah_dianalisis_tetap_diizinkan(): void
    {
        $this->loginAdmin();
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => Report::STATUS_AI,
            'category_id' => $kat->id,
        ]);
        $report->forceFill([
            'ai_version' => 1,
            'ai_analyzed_at' => now()->subHour(),
            'ai_mode' => 'aturan',
        ])->save();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'tinggi',
            'institution_id' => $kat->institution->id,
            'note' => 'Kasus mendesak, langsung diteruskan ke dinas terkait.',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
    }

    public function test_dropdown_edit_baru_masuk_tidak_menawarkan_menunggu_admin(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->get(route('admin.reports.edit', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('value="'.Report::STATUS_AI.'"', false)
            ->assertDontSee('value="'.Report::STATUS_ADMIN.'"', false)
            ->assertDontSee('value="'.Report::STATUS_TERUSKAN.'"', false);
    }

    public function test_dropdown_edit_menunggu_admin_menawarkan_diteruskan(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->get(route('admin.reports.edit', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('value="'.Report::STATUS_TERUSKAN.'"', false)
            ->assertSee('value="'.Report::STATUS_SELESAI.'"', false);
    }
}
