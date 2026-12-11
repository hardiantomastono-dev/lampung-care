<?php

namespace Tests\Unit\AiAgent;

use App\Services\AiAgent\UrgencyAssessor;

/**
 * Tool 3 — UrgencyAssessor: saran urgensi berbasis kata kunci.
 */
class UrgencyAssessorTest extends AiAgentTestCase
{
    private UrgencyAssessor $assessor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assessor = new UrgencyAssessor();
    }

    /** Kata bahaya 'banjir' → tinggi. */
    public function test_kata_bahaya_banjir_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Banjir merendam rumah warga',
            'description' => 'Air sudah setinggi lutut orang dewasa dan masuk ke dalam rumah sejak subuh.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
        $this->assertStringContainsString('banjir', $hasil['alasan']);
    }

    /** Frasa multi-kata 'jembatan retak' → tinggi. */
    public function test_frasa_bahaya_jembatan_retak_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jembatan retak',
            'description' => 'Retakan pada jembatan makin lebar setiap hari dan membahayakan warga yang melintas.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
    }

    /** 'listrik padam' (kata bahaya) → tinggi. */
    public function test_listrik_padam_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Listrik padam seharian',
            'description' => 'Satu dusun gelap gulita sejak pagi, warga tidak bisa beraktivitas malam hari.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
    }

    /** is_darurat=true → tinggi walau tanpa kata bahaya. */
    public function test_is_darurat_tinggi_tanpa_kata_bahaya(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Butuh bantuan segera',
            'description' => 'Mohon bantuan secepatnya untuk warga kami yang sedang kesulitan.',
            'is_darurat' => true,
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
        $this->assertStringContainsString('darurat', $hasil['alasan']);
    }

    /** Tanpa kata kunci apa pun → sedang (default). */
    public function test_tanpa_kata_kunci_default_sedang(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jalan rusak di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak dan membahayakan warga yang melintas setiap hari.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('sedang', $hasil['urgency']);
    }

    /** Kata minor eksplisit 'rumput liar' → rendah. */
    public function test_kata_minor_rumput_liar_rendah(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Rumput liar menutupi taman desa',
            'description' => 'Taman desa sudah lama tidak dibersihkan sehingga rumput liar tumbuh tinggi.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('rendah', $hasil['urgency']);
    }

    /** Kata bahaya menang atas kata minor bila keduanya ada. */
    public function test_bahaya_menang_atas_minor(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Banjir dan rumput liar',
            'description' => 'Banjir merendam taman desa yang sudah lama ditumbuhi rumput liar.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
    }

    /**
     * H12-r03: negasi — "tidak ada korban jiwa" BUKAN tanda bahaya
     * (korban dinegasikan) → sedang, bukan tinggi.
     */
    public function test_negasi_tidak_ada_korban_jiwa_bukan_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jalan rusak, tidak ada korban jiwa',
            'description' => 'Jalan rusak parah tetapi tidak ada korban jiwa dalam kejadian ini, warga hanya khawatir.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('sedang', $hasil['urgency']);
    }

    /** H12-r03: negasi "tanpa korban" dan "bukan wabah" juga diabaikan. */
    public function test_negasi_tanpa_dan_bukan_diabaikan(): void
    {
        $tanpaKorban = $this->laporanBelumDisimpan([
            'title' => 'Kecelakaan lalu lintas tanpa korban',
            'description' => 'Tabrakan ringan di simpang desa tanpa korban luka, hanya kendaraan yang rusak.',
        ]);
        $this->assertSame('sedang', $this->assessor->assess($tanpaKorban)['urgency']);

        $bukanWabah = $this->laporanBelumDisimpan([
            'title' => 'Demam biasa bukan wabah',
            'description' => 'Beberapa warga demam biasa, ini bukan wabah penyakit menular.',
        ]);
        $this->assertSame('sedang', $this->assessor->assess($bukanWabah)['urgency']);
    }

    /**
     * H12-r03: negasi hanya berlaku untuk kata yang dinegasikan —
     * "tidak ada korban, tetapi banjir merendam rumah" tetap tinggi
     * karena banjir tidak dinegasikan.
     */
    public function test_negasi_satu_kata_tidak_membatalkan_kata_lain(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Banjir merendam rumah, tidak ada korban jiwa',
            'description' => 'Banjir merendam rumah warga sejak subuh, syukurlah tidak ada korban jiwa.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
        $this->assertStringContainsString('banjir', $hasil['alasan']);
    }

    /** H12-r02 (urgensi): "kebanjiran" dikenali sebagai bahaya. */
    public function test_kebanjiran_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Rumah kebanjiran',
            'description' => 'Rumah kami kebanjiran sampai setinggi lutut sejak tadi malam.',
        ]);

        $hasil = $this->assessor->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
    }

    /** Assessor TIDAK mengubah kolom urgency laporan. */
    public function test_tidak_mengubah_urgency_laporan(): void
    {
        $report = $this->createReport([
            'title' => 'Kebakaran lahan di pinggir desa',
            'description' => 'Kebakaran lahan makin meluas dan asapnya mengganggu warga sekitar.',
        ]);

        $this->assessor->assess($report);

        $this->assertNull($report->fresh()->urgency);
    }
}
