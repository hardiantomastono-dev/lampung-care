<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Regresi H12-M2 — analyze() tanpa proteksi race; pulihkanStatusBaru()
 * mereset ke baru_masuk tanpa syarat.
 *
 * (a) Analisis ulang GAGAL pada laporan menunggu_admin → status
 *     tetap menunggu_admin + ai_* lama UTUH (tidak diregresi).
 * (b) Analisis GAGAL pada laporan diperiksa_ai yang SUDAH punya
 *     analisis lama → H13-r14: status tetap diperiksa_ai + ai_*
 *     lama UTUH (tidak diregresi/dihapus); regresi ke baru_masuk
 *     HANYA bila ai_analyzed_at null (belum pernah berhasil
 *     dianalisis) — lihat test baru di bawah.
 * (c) Status berubah di tengah hitungan (admin meneruskan laporan
 *     saat Gemini dipanggil) → tulis ditolak, keputusan admin
 *     menang, ai_* lama utuh.
 *
 * Kegagalan hitungan dipaksa dengan mock RecommendationComposer
 * yang melempar — tanpa itu analyze() Mode Aturan selalu sukses.
 */
class AiAgentReanalyzeRaceTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    /** Service dengan composer yang selalu melempar saat compose(). */
    private function serviceGagal(): AiAgentService
    {
        $composer = Mockery::mock(RecommendationComposer::class);
        $composer->shouldReceive('compose')->andThrow(new \RuntimeException('compose gagal (paksaan tes)'));

        return new AiAgentService(
            new ReportClassifier,
            new CompletenessChecker,
            new UrgencyAssessor,
            $composer,
            new GeminiClient,
        );
    }

    /** Laporan yang SUDAH pernah dianalisis (ai_* lama terisi). */
    private function laporanDianalisis(string $status): Report
    {
        $report = $this->createReport(['status' => $status]);

        $report->tulisKolomInternal([
            'ai_category_id' => $this->category->id,
            'ai_urgency' => 'sedang',
            'ai_completeness' => ['lengkap' => true, 'items' => [], 'kurang' => []],
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now()->subHour(),
            'ai_recommendation' => 'Rekomendasi lama dari analisis sebelumnya.',
        ]);

        return $report->fresh();
    }

    public function test_reanalyze_gagal_pada_menunggu_admin_status_dan_ai_lama_utuh(): void
    {
        $report = $this->laporanDianalisis(Report::STATUS_ADMIN);
        $analyzedAt = $report->ai_analyzed_at;

        $this->assertFalse($this->serviceGagal()->analyze($report));

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertSame($this->category->id, $segar->ai_category_id);
        $this->assertSame('sedang', $segar->ai_urgency);
        $this->assertSame('aturan', $segar->ai_mode);
        $this->assertSame('Rekomendasi lama dari analisis sebelumnya.', $segar->ai_recommendation);
        $this->assertEquals($analyzedAt, $segar->ai_analyzed_at);
    }

    public function test_analisis_gagal_pada_diperiksa_ai_dengan_analisis_lama_ai_tetap_utuh(): void
    {
        // H13-r14 (mengubah perilaku H12-M2 lama): laporan
        // diperiksa_ai yang SUDAH punya analisis sukses sebelumnya
        // TIDAK lagi diregresi ke baru_masuk + ai_* dihapus bila
        // analisis-ulang gagal — saran lama dipertahankan supaya
        // admin masih bisa meninjaunya; kegagalan dicatat satu
        // entri riwayat jujur (H13-M6, anti-spam H13-M18).
        $report = $this->laporanDianalisis(Report::STATUS_AI);
        $analyzedAt = $report->ai_analyzed_at;

        $this->assertFalse($this->serviceGagal()->analyze($report));

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_AI, $segar->status);
        $this->assertSame($this->category->id, $segar->ai_category_id);
        $this->assertSame('sedang', $segar->ai_urgency);
        $this->assertSame('aturan', $segar->ai_mode);
        $this->assertSame('Rekomendasi lama dari analisis sebelumnya.', $segar->ai_recommendation);
        $this->assertEquals($analyzedAt, $segar->ai_analyzed_at);
    }

    public function test_analisis_gagal_pada_diperiksa_ai_tanpa_analisis_lama_kembali_ke_baru_masuk(): void
    {
        // H13-r14, sisi lain: laporan diperiksa_ai yang BELUM PERNAH
        // berhasil dianalisis (ai_analyzed_at null — mis. baru naik
        // dari baru_masuk lalu analisis pertamanya gagal) TETAP
        // diregresi ke baru_masuk — tidak ada saran lama yang perlu
        // dipertahankan.
        $report = $this->createReport(['status' => Report::STATUS_AI]);
        $this->assertNull($report->ai_analyzed_at);

        $this->assertFalse($this->serviceGagal()->analyze($report));

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_BARU, $segar->status);
        $this->assertNull($segar->ai_category_id);
        $this->assertNull($segar->ai_analyzed_at);
    }

    public function test_status_berubah_selama_hitung_tulis_ditolak_keputusan_admin_menang(): void
    {
        config(['services.gemini.key' => 'kunci-palsu-untuk-tes']);

        $report = $this->laporanDianalisis(Report::STATUS_ADMIN);

        // Admin meneruskan laporan TEPAT saat Gemini dipanggil.
        Http::fake(function () use ($report) {
            Report::whereKey($report->id)->update(['status' => Report::STATUS_TERUSKAN]);

            return Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode([
                        'category_slug' => null,
                        'urgency' => null,
                        'recommendation' => null,
                    ])]]]],
                ],
            ], 200);
        });

        $this->assertFalse(app(AiAgentService::class)->analyze($report));

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_TERUSKAN, $segar->status);
        $this->assertSame('Rekomendasi lama dari analisis sebelumnya.', $segar->ai_recommendation);
        $this->assertSame('aturan', $segar->ai_mode);
    }
}
