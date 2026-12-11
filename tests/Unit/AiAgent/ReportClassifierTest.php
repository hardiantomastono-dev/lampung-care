<?php

namespace Tests\Unit\AiAgent;

use App\Models\Category;
use App\Services\AiAgent\ReportClassifier;

/**
 * Tool 1 — ReportClassifier: saran kategori berbasis kata kunci.
 */
class ReportClassifierTest extends AiAgentTestCase
{
    private ReportClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new ReportClassifier();
    }

    /** Beberapa kata kunci cocok → infrastruktur, keyakinan tinggi. */
    public function test_beberapa_kata_kunci_cocok_infrastruktur_keyakinan_tinggi(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Aspal mengelupas dan drainase di pinggir jalan tidak berfungsi, air menggenang setiap hujan.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('infrastruktur', $hasil['category_slug']);
        $this->assertSame(Category::where('slug', 'infrastruktur')->first()->id, $hasil['category_id']);
        $this->assertSame('tinggi', $hasil['confidence']);
        $this->assertStringContainsString('jalan rusak', $hasil['alasan']);
    }

    /** Satu kata kunci cocok → keyakinan sedang. */
    public function test_satu_kata_kunci_cocok_keyakinan_sedang(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Listrik padam',
            'description' => 'Lampu di rumah saya mati sejak tadi malam dan tidak menyala lagi sampai sekarang.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('air-listrik', $hasil['category_slug']);
        $this->assertSame('sedang', $hasil['confidence']);
    }

    /** Frasa multi-kata cocok ('jembatan retak', 'demam berdarah'). */
    public function test_frasa_multi_kata_cocok(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jembatan retak di atas sungai',
            'description' => 'Retakan makin lebar setiap kali truk lewat, warga takut melintas.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('infrastruktur', $hasil['category_slug']);
        // Hunt 25 B-r2: satu frasa tidak lagi dihitung ganda bersama
        // kata penyusunnya ("jembatan"), jadi keyakinan sedang —
        // bukan tinggi dari satu frasa saja.
        $this->assertSame('sedang', $hasil['confidence']);
        $this->assertStringContainsString('jembatan retak', $hasil['alasan']);
    }

    /** Tidak ada kata kunci cocok → 'lainnya', keyakinan rendah. */
    public function test_tidak_ada_kata_kunci_ke_lainnya_keyakinan_rendah(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Permohonan bantuan umum',
            'description' => 'Saya ingin menyampaikan keluhan umum tentang pelayanan di kantor desa yang kurang ramah.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('lainnya', $hasil['category_slug']);
        $this->assertSame(Category::where('slug', 'lainnya')->first()->id, $hasil['category_id']);
        $this->assertSame('rendah', $hasil['confidence']);
    }

    /** Sadar batas kata: 'rondaan' TIDAK cocok dengan kata kunci 'ronda'. */
    public function test_batas_kata_rondaan_tidak_cocok_dengan_ronda(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Kegiatan rondaan warga',
            'description' => 'Warga mengadakan rondaan setiap malam di sekitar kampung kami tercinta.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('lainnya', $hasil['category_slug']);
        $this->assertSame('rendah', $hasil['confidence']);
    }

    /**
     * H12-r02: morfologi Indonesia — "jalannya rusak", "sampahnya
     * menumpuk", "kebanjiran" tetap dikenali (sufiks -nya dilepas,
     * varian kebanjiran ditambah).
     */
    public function test_morfologi_jalannya_sampahnya_kebanjiran(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jalannya rusak',
            'description' => 'Jalannya rusak parah, sampahnya menumpuk, kebanjiran di rt 03 setiap hujan deras.',
        ]);

        $hasil = $this->classifier->suggest($report);

        // 'jalan rusak' (infrastruktur) + 'sampah' (kebersihan) +
        // 'kebanjiran' (infrastruktur) → infrastruktur menang.
        $this->assertSame('infrastruktur', $hasil['category_slug']);
        $this->assertSame('tinggi', $hasil['confidence']);
    }

    /** H12-r02: singkatan "jln" dikenali sebagai jalan. */
    public function test_singkatan_jln_rusak(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Jln rusak di depan pasar',
            'description' => 'Jln berlubang besar dan membahayakan pengendara motor.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('infrastruktur', $hasil['category_slug']);
    }

    /**
     * H12-r02: normalisasi tidak merusak kata dasar pendek — "buku
     * pelajaran" tetap cocok (buku ≠ bu), "hanya" tidak terpotong.
     */
    public function test_normalisasi_tidak_merusak_kata_dasar_pendek(): void
    {
        $report = $this->laporanBelumDisimpan([
            'title' => 'Buku pelajaran hanya sedikit',
            'description' => 'Sekolah kami hanya punya sedikit buku pelajaran untuk murid kelas lima.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('pendidikan', $hasil['category_slug']);
        $this->assertStringContainsString('buku pelajaran', $hasil['alasan']);
    }

    /** Seri skor → pemenang ditentukan urutan daftar (deterministik). */
    public function test_skor_seri_pemenang_deterministik(): void
    {
        // 'sampah' (kebersihan) dan 'pdam' (air-listrik) masing-masing
        // 1 kata kunci — kebersihan lebih dulu di daftar, jadi menang.
        $report = $this->laporanBelumDisimpan([
            'title' => 'Sampah dan PDAM',
            'description' => 'Sampah menumpuk, dan petugas pdam belum datang memeriksa.',
        ]);

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('kebersihan-lingkungan', $hasil['category_slug']);
        $this->assertSame('sedang', $hasil['confidence']);
    }

    /** Classifier TIDAK PERNAH mengubah category_id laporan. */
    public function test_tidak_mengubah_category_id_laporan(): void
    {
        $report = $this->createReport([
            'title' => 'Demam berdarah di kampung kami',
            'description' => 'Banyak warga terkena demam berdarah dan harus dirawat di puskesmas.',
        ]);
        $kategoriAwal = $report->category_id;

        $hasil = $this->classifier->suggest($report);

        $this->assertSame('kesehatan', $hasil['category_slug']);
        $this->assertSame($kategoriAwal, $report->category_id);
        $this->assertSame($kategoriAwal, $report->fresh()->category_id);
    }
}
