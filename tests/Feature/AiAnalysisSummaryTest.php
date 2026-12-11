<?php

namespace Tests\Feature;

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
 * ZIP #68 (Item 2): ringkasan "Hasil Analisis AI" di atas panel detail
 * (di dalam .lc-detail-grid, sesudah judul) — supaya drawer detail
 * langsung menampilkannya tanpa menggulir ke kotak penuh di bawah.
 * Isi kotak penuh (partials/ai-analysis-box) TIDAK diubah — dikunci
 * tes yang sudah ada di AiAgentAdminHumanInLoopTest.
 */
class AiAnalysisSummaryTest extends TestCase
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
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function laporanDianalisis(): Report
    {
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => Category::where('slug', 'infrastruktur')->firstOrFail()->id,
        ]);

        $report->tulisKolomInternal([
            'ai_category_id' => Category::where('slug', 'kesehatan')->firstOrFail()->id,
            'ai_urgency' => 'tinggi',
            'ai_completeness' => [
                'lengkap' => false,
                'items' => [
                    ['label' => 'Kecamatan terisi', 'ok' => true],
                    ['label' => 'Desa terisi', 'ok' => true],
                    ['label' => 'Detail alamat mendetail (≥10 karakter)', 'ok' => true],
                    ['label' => 'Foto bukti ada', 'ok' => true],
                    ['label' => 'Deskripsi mendetail (≥50 karakter)', 'ok' => false],
                ],
                'kurang' => ['Deskripsi mendetail (≥50 karakter)'],
            ],
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now(),
            'ai_recommendation' => 'Disarankan diteruskan ke Dinas Kesehatan karena menyangkut keselamatan warga dan perlu penanganan cepat dari petugas.',
        ]);

        return $report->fresh();
    }

    public function test_ringkasan_tampil_di_dalam_detail_grid_dengan_tautan_analisis_lengkap(): void
    {
        $report = $this->laporanDianalisis();
        $this->loginAdmin();

        $response = $this->get(route('admin.reports.show', ['report' => $report->id]))->assertOk();
        $html = $response->getContent();

        $response
            ->assertSee('Hasil Analisis')
            ->assertSee('Mode Aturan')
            ->assertSee('Kesehatan')
            ->assertSee('Tinggi')
            ->assertSee('4 / 5 item lengkap')
            ->assertSee('Disarankan diteruskan ke Dinas Kesehatan')
            ->assertSee('Lihat analisis lengkap')
            ->assertSee('#hasil-analisis-ai', false);

        // Ringkasan berada DI DALAM .lc-detail-grid (yang diekstrak
        // drawer) — dan SEBELUM kotak penuh, tepat sesudah judul.
        $gridPos = strpos($html, 'lc-detail-grid');
        $summaryPos = strpos($html, 'lc-ai-summary');
        $boxPos = strpos($html, 'id="hasil-analisis-ai"');
        $this->assertNotFalse($gridPos);
        $this->assertNotFalse($summaryPos);
        $this->assertNotFalse($boxPos);
        $this->assertLessThan($summaryPos, $gridPos);
        $this->assertLessThan($boxPos, $summaryPos);
    }

    public function test_ringkasan_badge_gemini_bila_ai_mode_gemini(): void
    {
        $report = $this->laporanDianalisis();
        $report->tulisKolomInternal(['ai_mode' => 'gemini']);
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Dianalisis Gemini');
    }

    public function test_laporan_belum_dianalisis_memuat_status_menunggu(): void
    {
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->loginAdmin();

        $response = $this->get(route('admin.reports.show', ['report' => $report->id]))->assertOk();
        $html = $response->getContent();

        $response
            ->assertSee('Analisis — menunggu')
            ->assertSee('Laporan ini belum dianalisis.')
            ->assertDontSee('Lihat analisis lengkap');

        // Status menunggu tetap di dalam .lc-detail-grid (drawer).
        $this->assertLessThan(
            strpos($html, 'lc-ai-summary'),
            strpos($html, 'lc-detail-grid')
        );
    }

    public function test_kotak_penuh_tetap_ada_dan_tidak_berubah(): void
    {
        $report = $this->laporanDianalisis();
        $this->loginAdmin();

        // Kotak penuh tetap tampil lengkap di bawah (isi tidak diubah
        // ZIP #68 — hanya ditambah id anchor).
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('id="hasil-analisis-ai"', false)
            ->assertSee('pilihan warga: Infrastruktur')
            ->assertSee('Disarankan diteruskan ke Dinas Kesehatan karena menyangkut keselamatan warga dan perlu penanganan cepat dari petugas.')
            ->assertSee('Kecamatan terisi');
    }
}
