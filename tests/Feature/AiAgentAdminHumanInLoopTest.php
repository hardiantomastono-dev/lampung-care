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
 * Tes admin human-in-the-loop Agen AI Tahap 2 (Langkah 5
 * RENCANA-AGEN-AI-TAHAP-2): kotak "Hasil Analisis" di halaman
 * detail + ubah laporan admin, dan persetujuan yang mengisi
 * institution_id dari saran AI.
 */
class AiAgentAdminHumanInLoopTest extends TestCase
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

    private function kategori(string $slug): Category
    {
        return Category::where('slug', $slug)->firstOrFail();
    }

    /**
     * Laporan yang sudah dianalisis: pilihan warga Infrastruktur,
     * AI menyarankan Kesehatan (urgensi tinggi, Mode Aturan).
     *
     * Kolom ai_* ditulis lewat tulisKolomInternal — sengaja TIDAK
     * lewat createReport, supaya tes mass assignment di
     * AiAnalysisMigrationTest tetap membuktikan create() tidak bisa
     * mengisi kolom ai_*.
     */
    private function laporanDianalisis(array $overrides = []): Report
    {
        $aiOverrides = [];
        $reportOverrides = [];

        foreach ($overrides as $key => $value) {
            if (str_starts_with($key, 'ai_')) {
                $aiOverrides[$key] = $value;
            } else {
                $reportOverrides[$key] = $value;
            }
        }

        $report = $this->createReport(array_merge([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategori('infrastruktur')->id,
        ], $reportOverrides));

        $report->tulisKolomInternal(array_merge([
            'ai_category_id' => $this->kategori('kesehatan')->id,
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
            'ai_recommendation' => 'Disarankan diteruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.',
        ], $aiOverrides));

        return $report->fresh();
    }

    // ------------------------------------------------------------------
    // Kotak "Hasil Analisis" — tampil bila sudah dianalisis
    // ------------------------------------------------------------------

    public function test_kotak_analisis_tampil_di_detail_admin(): void
    {
        $report = $this->laporanDianalisis();
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('<b>Hasil Analisis</b>', false)
            ->assertSee('Mode Aturan')
            ->assertSee('Kesehatan')
            ->assertSee('pilihan warga: Infrastruktur')
            ->assertSee('Tinggi')
            ->assertSee('Kecamatan terisi')
            ->assertSee('Deskripsi mendetail (≥50 karakter)')
            ->assertSee('Disarankan diteruskan ke Dinas Kesehatan karena menyangkut keselamatan warga.')
            ->assertSee('Dinas Kesehatan / Puskesmas');
    }

    public function test_kotak_analisis_tampil_di_halaman_ubah_admin(): void
    {
        $report = $this->laporanDianalisis();
        $this->loginAdmin();

        $this->get(route('admin.reports.edit', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('<b>Hasil Analisis</b>', false)
            ->assertSee('Mode Aturan')
            ->assertSee('Kesehatan')
            ->assertSee('pilihan warga: Infrastruktur');
    }

    public function test_kotak_analisis_tidak_tampil_bila_belum_dianalisis(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertDontSee('Hasil Analisis AI');

        $this->get(route('admin.reports.edit', ['report' => $report->id]))
            ->assertOk()
            ->assertDontSee('Hasil Analisis AI');
    }

    public function test_kotak_analisis_tanpa_instansi_otomatis_jujur(): void
    {
        // AI menyarankan "Lainnya" (tanpa instansi) — Hunt 29 C-r6: baris
        // saran menyebut "kategori saran tidak punya instansi", bukan
        // mengarang dinas dan tidak bertentangan baris instansi efektif.
        $report = $this->laporanDianalisis([
            'ai_category_id' => $this->kategori('lainnya')->id,
        ]);
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('<b>Hasil Analisis</b>', false)
            ->assertSee('Lainnya')
            ->assertSee('kategori saran tidak punya instansi');
    }

    // ------------------------------------------------------------------
    // Setujui mengisi institution_id dari saran AI
    // ------------------------------------------------------------------

    public function test_setujui_mengisi_institusi_dari_kategori_saran_ai(): void
    {
        $report = $this->laporanDianalisis();
        $dinkes = $this->kategori('kesehatan')->institution;

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()
            ->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        // H20-r10: saran AI tidak dibekukan; dinas efektif tetap saran.
        $this->assertNull($segar->institution_id);
        $this->assertSame($dinkes->id, $segar->dinasEfektif()?->id);
    }

    public function test_pilihan_manual_admin_tetap_menang_atas_saran_ai(): void
    {
        $report = $this->laporanDianalisis();
        $pupr = $this->kategori('infrastruktur')->institution;

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
            'institution_id' => $pupr->id,
        ])->assertRedirect()->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        $this->assertSame($pupr->id, $segar->institution_id);
    }

    public function test_tanpa_saran_ai_fallback_ke_kategori_laporan(): void
    {
        // Regresi: tanpa analisis AI, dinas tetap mengikuti instansi
        // otomatis kategori pilihan warga (Infrastruktur → Dinas PUPR).
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategori('infrastruktur')->id,
        ]);
        $pupr = $this->kategori('infrastruktur')->institution;

        $this->loginAdmin();
        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()
            ->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        $this->assertNull($segar->institution_id);
        $this->assertSame($pupr->id, $segar->dinasEfektif()?->id);
    }
}
