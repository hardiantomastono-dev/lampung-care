<?php

namespace Tests\Unit\AiAgent;

use App\Models\Category;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;

/**
 * Tool 4 — RecommendationComposer: teks rekomendasi dari hasil
 * ketiga tool lain + pemetaan kategori → instansi.
 */
class RecommendationComposerTest extends AiAgentTestCase
{
    private RecommendationComposer $composer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->composer = new RecommendationComposer();
    }

    private function hasilToolsLengkap(): array
    {
        $report = $this->createReport([
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
        ]);

        return [
            'report' => $report,
            'klasifikasi' => (new ReportClassifier())->suggest($report),
            'kelengkapan' => (new CompletenessChecker())->check($report),
            'urgensi' => (new UrgencyAssessor())->assess($report),
        ];
    }

    /** Menyebut nama kategori, instansi tujuan, dan urgensi saran. */
    public function test_menyebut_kategori_instansi_dan_urgensi(): void
    {
        $h = $this->hasilToolsLengkap();

        $teks = $this->composer->compose($h['report'], $h['klasifikasi'], $h['kelengkapan'], $h['urgensi']);

        $this->assertStringContainsString('Infrastruktur', $teks);
        $this->assertStringContainsString('Dinas PUPR', $teks);
        $this->assertStringContainsString('Sedang', $teks);
        $this->assertLessThanOrEqual(RecommendationComposer::MAKS_PANJANG, mb_strlen($teks));
    }

    /** Kategori 'lainnya' tanpa instansi → 'belum ada instansi otomatis'. */
    public function test_kategori_lainnya_tanpa_instansi(): void
    {
        $report = $this->createReport();
        $lainnya = Category::where('slug', 'lainnya')->first();

        $teks = $this->composer->compose($report, [
            'category_id' => $lainnya->id,
            'category_slug' => 'lainnya',
            'confidence' => 'rendah',
            'alasan' => 'Tidak ada kata kunci yang cocok.',
        ], ['lengkap' => true, 'items' => [], 'kurang' => []], ['urgency' => 'sedang', 'alasan' => '']);

        $this->assertStringContainsString('Lainnya', $teks);
        $this->assertStringContainsString(RecommendationComposer::TANPA_INSTANSI, $teks);
    }

    /** Item kelengkapan yang kurang disebutkan di teks. */
    public function test_menyebut_item_kelengkapan_yang_kurang(): void
    {
        $report = $this->createReport();

        $teks = $this->composer->compose($report, [
            'category_id' => $this->category->id,
            'category_slug' => 'infrastruktur',
            'confidence' => 'tinggi',
            'alasan' => '',
        ], [
            'lengkap' => false,
            'items' => [],
            'kurang' => ['Desa terisi', 'Foto bukti ada'],
        ], ['urgency' => 'tinggi', 'alasan' => '']);

        $this->assertStringContainsString('Desa terisi', $teks);
        $this->assertStringContainsString('Foto bukti ada', $teks);
        $this->assertStringContainsString('Tinggi', $teks);
    }

    /** Kelengkapan penuh → teks menyatakan sudah terpenuhi. */
    public function test_kelengkapan_penuh_dinyatakan_terpenuhi(): void
    {
        $h = $this->hasilToolsLengkap();

        $teks = $this->composer->compose($h['report'], $h['klasifikasi'], $h['kelengkapan'], $h['urgensi']);

        $this->assertStringContainsString('Kelengkapan laporan sudah terpenuhi', $teks);
    }

    /** TIDAK PERNAH mengklaim laporan sudah diteruskan / ditangani / disetujui. */
    public function test_tidak_mengklaim_diteruskan_atau_ditangani(): void
    {
        $h = $this->hasilToolsLengkap();

        $teks = $this->composer->compose($h['report'], $h['klasifikasi'], $h['kelengkapan'], $h['urgensi']);

        $this->assertStringNotContainsString('sudah diteruskan', $teks);
        $this->assertStringNotContainsString('telah diteruskan', $teks);
        $this->assertStringNotContainsString('sudah ditangani', $teks);
        $this->assertStringNotContainsString('telah ditangani', $teks);
        $this->assertStringNotContainsString('disetujui', $teks);
        $this->assertStringContainsString('belum diteruskan', $teks);
        $this->assertStringContainsString('menunggu peninjauan admin', $teks);
    }

    /** Slug kategori tak dikenal → nama manusiawi + tanpa instansi, tanpa error. */
    public function test_slug_tak_dikenal_tetap_menghasilkan_teks(): void
    {
        $report = $this->createReport();

        $teks = $this->composer->compose($report, [
            'category_id' => null,
            'category_slug' => 'tidak-dikenal',
            'confidence' => 'rendah',
            'alasan' => '',
        ], ['lengkap' => true, 'items' => [], 'kurang' => []], ['urgency' => 'sedang', 'alasan' => '']);

        $this->assertStringContainsString('Tidak Dikenal', $teks);
        $this->assertStringContainsString(RecommendationComposer::TANPA_INSTANSI, $teks);
        $this->assertLessThanOrEqual(RecommendationComposer::MAKS_PANJANG, mb_strlen($teks));
    }

    /**
     * H12-r08: nama kategori/instansi yang sangat panjang (dari DB,
     * tanpa batas) membuat teks melebihi 1000 karakter — hasil
     * potong HARUS tetap <= 1000 DAN tetap diakhiri kalimat penutup
     * kejujuran secara utuh (bukan terpenggal).
     */
    public function test_nama_panjang_teks_tetap_diakhiri_kalimat_penutup_utuh(): void
    {
        $kategori = Category::create([
            'name' => trim(str_repeat('Infrastruktur Jalan Jembatan ', 40)),
            'slug' => 'infra-panjang',
            'description' => 'Kategori uji nama panjang.',
            'sort_order' => 99,
        ]);
        \App\Models\Institution::create([
            'category_id' => $kategori->id,
            'name' => trim(str_repeat('Dinas Pekerjaan Umum dan Penataan Ruang ', 30)),
        ]);

        $report = $this->createReport();

        $teks = $this->composer->compose($report, [
            'category_id' => $kategori->id,
            'category_slug' => 'infra-panjang',
            'confidence' => 'tinggi',
            'alasan' => '',
        ], ['lengkap' => true, 'items' => [], 'kurang' => []], ['urgency' => 'tinggi', 'alasan' => '']);

        $this->assertLessThanOrEqual(RecommendationComposer::MAKS_PANJANG, mb_strlen($teks));
        $this->assertStringEndsWith(RecommendationComposer::KALIMAT_PENUTUP, $teks);
        $this->assertStringContainsString('belum diteruskan', $teks);
    }
}
