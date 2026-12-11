<?php

namespace Tests\Unit\AiAgent;

use App\Services\AiAgent\CompletenessChecker;

/**
 * Tool 2 — CompletenessChecker: lima butir kelengkapan laporan.
 * Ambang: alamat >= 10 karakter, deskripsi >= 50 karakter.
 */
class CompletenessCheckerTest extends AiAgentTestCase
{
    private CompletenessChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checker = new CompletenessChecker();
    }

    /** Laporan lengkap (default createReport) → lengkap, kurang kosong. */
    public function test_laporan_lengkap_semua_item_ok(): void
    {
        $report = $this->createReport();

        $hasil = $this->checker->check($report);

        $this->assertTrue($hasil['lengkap']);
        $this->assertSame([], $hasil['kurang']);
        $this->assertCount(5, $hasil['items']);

        foreach ($hasil['items'] as $item) {
            $this->assertTrue($item['ok'], "Item '{$item['label']}' seharusnya ok.");
        }
    }

    /** Tanpa desa + alamat pendek → dua label itu masuk 'kurang'. */
    public function test_tanpa_desa_dan_alamat_pendek(): void
    {
        $report = $this->laporanBelumDisimpan([
            'village_id' => null,
            'address_detail' => 'RT 1',
        ]);

        $hasil = $this->checker->check($report);

        $this->assertFalse($hasil['lengkap']);
        $this->assertContains('Desa terisi', $hasil['kurang']);
        $this->assertContains('Detail alamat mendetail (≥10 karakter)', $hasil['kurang']);
        $this->assertNotContains('Kecamatan terisi', $hasil['kurang']);
    }

    /** Tanpa kecamatan → hanya label kecamatan yang gagal. */
    public function test_tanpa_kecamatan(): void
    {
        $report = $this->laporanBelumDisimpan(['district_id' => null]);

        $hasil = $this->checker->check($report);

        $this->assertFalse($hasil['lengkap']);
        $this->assertSame(['Kecamatan terisi'], $hasil['kurang']);
    }

    /** Tanpa foto + deskripsi pendek → dua label itu masuk 'kurang'. */
    public function test_tanpa_foto_dan_deskripsi_pendek(): void
    {
        $report = $this->laporanBelumDisimpan([
            'photo_path' => '',
            'description' => 'Jalan rusak.',
        ]);

        $hasil = $this->checker->check($report);

        $this->assertFalse($hasil['lengkap']);
        $this->assertContains('Foto bukti ada', $hasil['kurang']);
        $this->assertContains('Deskripsi mendetail (≥50 karakter)', $hasil['kurang']);
    }

    /** photo_path placeholder (isi otomatis boot) BUKAN foto bukti. */
    public function test_foto_placeholder_dianggap_tidak_ada(): void
    {
        $report = $this->laporanBelumDisimpan(['photo_path' => 'placeholder.jpg']);

        $hasil = $this->checker->check($report);

        $this->assertFalse($hasil['lengkap']);
        $this->assertContains('Foto bukti ada', $hasil['kurang']);
    }

    /** Batas ambang: alamat 10 karakter ok, 9 karakter gagal. */
    public function test_batas_ambang_panjang_alamat(): void
    {
        $pas = $this->laporanBelumDisimpan(['address_detail' => 'RT 03 RW 1']); // 10 karakter
        $this->assertSame(10, mb_strlen('RT 03 RW 1'));
        $this->assertNotContains('Detail alamat mendetail (≥10 karakter)', $this->checker->check($pas)['kurang']);

        $kurang = $this->laporanBelumDisimpan(['address_detail' => 'RT 03 RW ']); // 9 karakter
        $this->assertSame(9, mb_strlen('RT 03 RW '));
        $this->assertContains('Detail alamat mendetail (≥10 karakter)', $this->checker->check($kurang)['kurang']);
    }

    /** Batas ambang: deskripsi 50 karakter ok, 49 karakter gagal. */
    public function test_batas_ambang_panjang_deskripsi(): void
    {
        $pas = $this->laporanBelumDisimpan(['description' => str_repeat('x', 50)]);
        $this->assertNotContains('Deskripsi mendetail (≥50 karakter)', $this->checker->check($pas)['kurang']);

        $kurang = $this->laporanBelumDisimpan(['description' => str_repeat('x', 49)]);
        $this->assertContains('Deskripsi mendetail (≥50 karakter)', $this->checker->check($kurang)['kurang']);
    }
}
