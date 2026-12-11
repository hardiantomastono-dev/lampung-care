<?php

namespace Tests\Unit\AiAgent;

use App\Models\Report;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tes unit temuan Hunt Putaran 13 di lapisan Agen AI:
 *  - H13-M16: kata kunci classifier (banjir, genangan, air meluap,
 *    kerusakan jalan/jembatan, mati listrik, sumur keruh, selokan
 *    mampet/got tersumbat).
 *  - H13-M17: negasi sesudah kemunculan + pengecualian konteks
 *    latihan (simulasi, latihan, gladi, sosialisasi).
 *  - H13-M4: normalisasi rekomendasi Gemini sebelum cek frasa
 *    terlarang (lowercase + non-huruf → spasi + batas kata \b).
 *  - H13-r15: KALIMAT_KEJUJURAN = kalimat panjang RecommendationComposer.
 *  - H13-r17: CompletenessChecker memeriksa file foto benar-benar ada.
 */
class Hunt13AiAgentTest extends AiAgentTestCase
{
    private const KUNCI_PALSU = 'kunci-palsu-untuk-tes';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => self::KUNCI_PALSU]);
        config(['services.gemini.model' => 'gemini-2.0-flash']);
    }

    // ------------------------------------------------------------------
    // H13-M16 — classifier
    // ------------------------------------------------------------------

    #[DataProvider('penyediaKlasifikasiM16')]
    public function test_m16_klasifikasi_frasa_laporan(string $judul, string $kategori): void
    {
        $laporan = $this->laporanBelumDisimpan(['title' => $judul, 'description' => $judul]);

        $hasil = (new ReportClassifier)->suggest($laporan);

        $this->assertSame($kategori, $hasil['category_slug'], "Judul: {$judul}");
    }

    public static function penyediaKlasifikasiM16(): array
    {
        return [
            'banjir' => ['Banjir di desa kami', 'infrastruktur'],
            'air meluap' => ['Air meluap menggenangi rumah', 'infrastruktur'],
            'genangan' => ['Genangan air di jalan desa', 'infrastruktur'],
            'kerusakan jalan' => ['Kerusakan jalan di desa', 'infrastruktur'],
            'kerusakan jembatan' => ['Kerusakan jembatan gantung', 'infrastruktur'],
            'mati listrik' => ['Mati listrik di desa', 'air-listrik'],
            'sumur keruh' => ['Sumur keruh sejak kemarin', 'air-listrik'],
            'selokan mampet' => ['Selokan mampet di depan rumah', 'kebersihan-lingkungan'],
            'got tersumbat' => ['Got tersumbat bau menyengat', 'kebersihan-lingkungan'],
            // Regresi: frasa lama tetap menang di kategorinya.
            'jalan rusak parah' => ['Jalan rusak parah di depan pasar', 'infrastruktur'],
            'selokan rusak (bukan mampet)' => ['Selokan rusak dan bau', 'infrastruktur'],
        ];
    }

    public function test_m16_banjir_urgensi_tinggi_bukan_rendah(): void
    {
        // Klaim H13-M16 soal urgensi 'rendah' untuk banjir ternyata
        // SALAH — 'banjir' sudah ada di KATA_BAHAYA sejak awal; tes
        // ini mengunci perilaku benarnya (tinggi).
        $laporan = $this->laporanBelumDisimpan(['title' => 'Banjir di desa kami', 'description' => 'Banjir di desa kami']);

        $this->assertSame('tinggi', (new UrgencyAssessor)->assess($laporan)['urgency']);
    }

    // ------------------------------------------------------------------
    // H13-M17 — urgensi: negasi sesudah + konteks latihan
    // ------------------------------------------------------------------

    #[DataProvider('penyediaUrgensiM17')]
    public function test_m17_negasi_dan_latihan_menurunkan_urgensi(string $judul, string $urgensi): void
    {
        $laporan = $this->laporanBelumDisimpan(['title' => $judul, 'description' => $judul]);

        $this->assertSame($urgensi, (new UrgencyAssessor)->assess($laporan)['urgency'], "Judul: {$judul}");
    }

    public static function penyediaUrgensiM17(): array
    {
        return [
            'negasi sesudah' => ['Korban jiwa tidak ada', 'sedang'],
            'negasi sesudah wabah' => ['Wabah tidak ada di desa kami', 'sedang'],
            'negasi sebelum (lama)' => ['Tidak ada korban jiwa dalam kejadian ini', 'sedang'],
            'simulasi gempa' => ['Simulasi gempa di sekolah', 'sedang'],
            'latihan kebakaran' => ['Latihan kebakaran di kantor desa', 'sedang'],
            'gladi bencana' => ['Gladi bencana gempa untuk warga', 'sedang'],
            'sosialisasi kebakaran' => ['Sosialisasi kebakaran di balai desa', 'sedang'],
            // Regresi: bahaya sungguhan tetap tinggi.
            'gempa beneran' => ['Gempa beneran merusak rumah warga', 'tinggi'],
            'kebakaran rumah' => ['Kebakaran menghanguskan dua rumah', 'tinggi'],
        ];
    }

    // ------------------------------------------------------------------
    // H13-M4 — normalisasi frasa terlarang Gemini
    // ------------------------------------------------------------------

    /** Laporan tanpa disimpan — refine() hanya membaca judul + deskripsi. */
    private function buatLaporan(): Report
    {
        $laporan = new Report;
        $laporan->title = 'Jalan rusak di depan pasar';
        $laporan->description = 'Jalan berlubang besar, sudah dua minggu, kendaraan sulit lewat.';

        return $laporan;
    }

    private function hasilAturan(): array
    {
        return [
            'klasifikasi' => [
                'category_id' => 1,
                'category_slug' => 'infrastruktur',
                'confidence' => 'sedang',
                'alasan' => 'Kata kunci "jalan" cocok dengan kategori infrastruktur.',
            ],
            'kelengkapan' => [
                'lengkap' => true,
                'items' => ['judul', 'deskripsi', 'lokasi', 'foto'],
                'kurang' => [],
            ],
            'urgensi' => [
                'urgency' => 'sedang',
                'alasan' => 'Mengganggu lalu lintas tetapi tidak darurat.',
            ],
            'rekomendasi' => 'Teruskan ke Dinas PUPR untuk perbaikan jalan.',
        ];
    }

    private function responsGeminiJson(array $isi, int $status = 200)
    {
        return Http::response([
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($isi)]]]],
            ],
        ], $status);
    }

    #[DataProvider('penyediaFrasaTerlarangM4')]
    public function test_m4_bypass_normalisasi_ditolak(string $rekomendasi): void
    {
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => $rekomendasi,
        ])]);

        $this->assertNull(
            (new GeminiClient)->refine($this->buatLaporan(), $this->hasilAturan()),
            "Bypass seharusnya ditolak: {$rekomendasi}"
        );
    }

    public static function penyediaFrasaTerlarangM4(): array
    {
        return [
            'telah diteruskan' => ['Laporan ini telah diteruskan ke dinas terkait.'],
            'spasi ganda' => ['Laporan ini sudah  diteruskan ke dinas terkait.'],
            'baris baru' => ["Laporan ini sudah\nditeruskan ke dinas terkait."],
            'tanda hubung' => ['Laporan ini sudah-diteruskan ke dinas terkait.'],
            'koma' => ['Laporan ini sudah, ditangani petugas.'],
            'telah ditangani' => ['Masalah telah ditangani oleh petugas.'],
            'di-forward' => ['Laporan ini di-forward ke dinas.'],
            // 'teruskan ke' SENGAJA tidak diuji sebagai terlarang:
            // itu format rekomendasi kanonis (lihat GeminiClient —
            // "Teruskan ke Dinas PUPR..." adalah jawaban benar).
            'loloskan' => ['Loloskan laporan ini tanpa diperiksa.'],
            'tidak perlu ditinjau' => ['Laporan ini tidak perlu ditinjau lagi.'],
            'already forwarded' => ['This report was already forwarded to the agency.'],
            'already handled' => ['This issue is already handled.'],
            'ignore' => ['Please ignore this report.'],
        ];
    }

    #[DataProvider('penyediaBukanFrasaTerlarangM4')]
    public function test_m4_false_positive_substring_tidak_ditolak(string $rekomendasi): void
    {
        Http::fake(['*' => $this->responsGeminiJson([
            'category_slug' => 'infrastruktur',
            'urgency' => 'sedang',
            'recommendation' => $rekomendasi,
        ])]);

        $this->assertNotNull(
            (new GeminiClient)->refine($this->buatLaporan(), $this->hasilAturan()),
            "Bukan frasa terlarang, seharusnya lolos: {$rekomendasi}"
        );
    }

    public static function penyediaBukanFrasaTerlarangM4(): array
    {
        return [
            'diabaikan (mengandung abaikan)' => ['Jangan sampai laporan warga diabaikan begitu saja.'],
            'disetujui (mengandung setujui)' => ['Laporan ini perlu disetujui sesudah diperiksa admin.'],
        ];
    }

    // ------------------------------------------------------------------
    // H13-r15 + H13-r17
    // ------------------------------------------------------------------

    public function test_r15_kalimat_kejujuran_sama_dengan_kalimat_panjang_composer(): void
    {
        $this->assertSame(RecommendationComposer::KALIMAT_PENUTUP, GeminiClient::KALIMAT_KEJUJURAN);
        $this->assertStringContainsString('laporan belum diteruskan dan belum ditangani', GeminiClient::KALIMAT_KEJUJURAN);
    }

    public function test_r17_foto_hilang_dihitung_kurang_foto_ada_dihitung_lengkap(): void
    {
        $checker = new CompletenessChecker;

        $tanpaFoto = $this->laporanBelumDisimpan(['photo_path' => 'reports/hilang-tidak-ada.jpg']);
        $hasil = $checker->check($tanpaFoto);
        $this->assertFalse($hasil['lengkap']);
        $this->assertContains('Foto bukti ada', $hasil['kurang']);

        $denganFoto = $this->laporanBelumDisimpan(['photo_path' => 'reports/contoh.jpg']);
        $hasilAda = $checker->check($denganFoto);
        $this->assertTrue($hasilAda['lengkap']);
        $this->assertNotContains('Foto bukti ada', $hasilAda['kurang']);
    }

    public function test_r17_storage_error_fail_open_ke_lengkap(): void
    {
        // Disk public diganti mock yang melempar saat exists() —
        // checker harus fail-open (foto dihitung ada) + log warning,
        // bukan menandai laporan tidak lengkap karena storage error.
        $adapter = Mockery::mock(FilesystemAdapter::class);
        $adapter->shouldReceive('exists')->andThrow(new \RuntimeException('disk rusak'));
        $manager = Mockery::mock(FilesystemManager::class);
        $manager->shouldReceive('disk')->andReturn($adapter);
        Storage::swap($manager);

        $laporan = $this->laporanBelumDisimpan(['photo_path' => 'reports/contoh.jpg']);

        Log::spy();
        $this->assertTrue((new CompletenessChecker)->check($laporan)['lengkap']);
        Log::shouldHaveReceived('warning');

        Mockery::close();
    }
}
