<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes orkestrasi Agen AI Tahap 2 (Langkah 4 RENCANA-AGEN-AI-TAHAP-2):
 * AiAgentService::analyze() + AnalyzeReportJob + pemicuan dari
 * ReportController@store + tombol "Jalankan Ulang Analisis".
 *
 * Kunci Gemini PALSU dipakai lewat config — TIDAK PERNAH kunci asli.
 * Semua panggilan HTTP difake; tidak ada request nyata ke Google.
 * Tanpa kunci (default env tes), agen jalan Mode Aturan.
 */
class AiAgentOrchestrationTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const KUNCI_PALSU = 'kunci-palsu-untuk-tes';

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

    /** Respons generateContent Gemini dengan jawaban JSON $isi. */
    private function responsGeminiJson(array $isi, int $status = 200)
    {
        return Http::response([
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($isi)]]]],
            ],
        ], $status);
    }

    /** Kirim laporan warga lewat POST /lapor (alur penuh). */
    private function kirimLaporan(array $overrides = [])
    {
        return $this->post('/lapor', $this->validPayload($overrides));
    }

    /** Laporan yang baru dikirim (satu-satunya di DB tes ini). */
    private function laporanTerkirim(): Report
    {
        return Report::firstOrFail();
    }

    // ------------------------------------------------------------------
    // (a) Alur warga penuh — Mode Aturan (tanpa kunci)
    // ------------------------------------------------------------------

    public function test_kirim_laporan_menjalankan_analisis_mode_aturan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->kirimLaporan()
            ->assertRedirectContains('/lapor/berhasil') // ZIP #95: halaman sukses terpisah
            ->assertSessionHas('laporan_berhasil');

        $report = $this->laporanTerkirim();

        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertSame('aturan', $report->ai_mode);
        $this->assertNotNull($report->ai_analyzed_at);
        $this->assertNotNull($report->ai_recommendation);
        $this->assertNotNull($report->ai_completeness);
        $this->assertIsArray($report->ai_completeness);

        // Judul "Jalan rusak parah..." → klasifikasi aturan menyarankan
        // Infrastruktur; urgensi sedang (tanpa kata bahaya).
        $infrastruktur = Category::where('slug', 'infrastruktur')->firstOrFail();
        $this->assertSame($infrastruktur->id, $report->ai_category_id);
        $this->assertSame('sedang', $report->ai_urgency);

        // Riwayat analisis tercatat dengan catatan netral (tanpa kata
        // "AI" — riwayat yang sama tampil di lacak publik).
        $this->assertTrue(
            ReportStatusHistory::where('report_id', $report->id)
                ->where('status', Report::STATUS_ADMIN)
                ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')
                ->exists(),
            'Riwayat analisis tidak tercatat.'
        );
    }

    // ------------------------------------------------------------------
    // (b) Kunci palsu + Gemini sukses → Mode Gemini
    // ------------------------------------------------------------------

    public function test_kunci_palsu_dan_gemini_sukses_mode_gemini(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake([
            '*' => $this->responsGeminiJson([
                'category_slug' => 'kesehatan',
                'urgency' => 'tinggi',
                'recommendation' => 'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga di sekitar pasar.',
            ]),
        ]);

        $this->kirimLaporan()->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = $this->laporanTerkirim();
        $kesehatan = Category::where('slug', 'kesehatan')->firstOrFail();

        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertSame('gemini', $report->ai_mode);
        $this->assertSame($kesehatan->id, $report->ai_category_id);
        $this->assertSame('tinggi', $report->ai_urgency);
        // H12-M16: rekomendasi Gemini disimpan dengan akhiran
        // kejujuran yang dipaksa server-side (bukan verbatim).
        $this->assertSame(
            'Segera teruskan ke Dinas Kesehatan karena menyangkut keselamatan warga di sekitar pasar. '.\App\Services\AiAgent\GeminiClient::KALIMAT_KEJUJURAN,
            $report->ai_recommendation
        );
        $this->assertTrue(
            ReportStatusHistory::where('report_id', $report->id)
                ->where('note', 'Diverifikasi awal, menunggu persetujuan admin')
                ->exists(),
            'Riwayat analisis tidak tercatat.'
        );
    }

    // ------------------------------------------------------------------
    // (c) Gemini 500 → fallback Mode Aturan, status tetap menunggu_admin
    // ------------------------------------------------------------------

    public function test_gemini_500_fallback_mode_aturan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake(['*' => Http::response('gangguan server', 500)]);

        $this->kirimLaporan()->assertRedirectContains('/lapor/berhasil'); // ZIP #95

        $report = $this->laporanTerkirim();

        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertSame('aturan', $report->ai_mode);
        $this->assertNotNull($report->ai_category_id);
        $this->assertNotNull($report->ai_recommendation);
    }

    // ------------------------------------------------------------------
    // (d) Tombol "Jalankan Ulang Analisis"
    // ------------------------------------------------------------------

    public function test_tombol_ulang_analisis_admin_bisa_tamu_tidak_bisa(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        // Tamu (belum login) dialihkan ke login admin.
        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect('/admin/login');
        $this->assertSame(Report::STATUS_BARU, $report->fresh()->status);

        // Admin: tombol tampil di detail, analisis jalan, status maju.
        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Jalankan Ulang Analisis');

        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertSame('aturan', $segar->ai_mode);
        $this->assertNotNull($segar->ai_analyzed_at);
    }

    public function test_tombol_ulang_analisis_dari_menunggu_admin_bisa(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->loginAdmin();
        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertSame('aturan', $segar->ai_mode);
        $this->assertNotNull($segar->ai_analyzed_at);
    }

    public function test_tombol_ulang_analisis_laporan_diteruskan_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertDontSee('Jalankan Ulang Analisis');

        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('error', 'Laporan ini sudah melewati tahap analisis.');

        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // (e) store() tetap sukses walau Gemini melempar ConnectionException
    // ------------------------------------------------------------------

    public function test_store_tetap_sukses_walau_gemini_melempar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        config(['services.gemini.key' => self::KUNCI_PALSU]);
        Http::fake(function () {
            throw new ConnectionException('Connection timed out.');
        });

        $this->kirimLaporan()
            ->assertRedirectContains('/lapor/berhasil') // ZIP #95: halaman sukses terpisah
            ->assertSessionHas('laporan_berhasil');

        // Laporan tersimpan dan analisis jatuh ke Mode Aturan.
        $report = $this->laporanTerkirim();
        $this->assertSame(Report::STATUS_ADMIN, $report->status);
        $this->assertSame('aturan', $report->ai_mode);
    }
}
