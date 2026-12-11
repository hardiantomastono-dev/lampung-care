<?php

namespace Tests\Unit;

use App\Services\QrCode\QrCodeGenerator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QrCodeGeneratorTest extends TestCase
{
    private QrCodeGenerator $gen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gen = new QrCodeGenerator();
    }

    public function test_versi_dipilih_dari_panjang_teks(): void
    {
        $this->assertCount(21, $this->gen->matrix('A')); // v1
        $this->assertCount(25, $this->gen->matrix(str_repeat('x', 26))); // v2
        $this->assertCount(29, $this->gen->matrix('http://localhost:8000/lacak/LC-AB12CD34')); // v3, 39 byte
        $this->assertCount(33, $this->gen->matrix(str_repeat('x', 51))); // v4
        $this->assertCount(37, $this->gen->matrix(str_repeat('x', 84))); // v5
        $this->assertCount(41, $this->gen->matrix(str_repeat('x', 106))); // v6
    }

    public function test_pola_finder_di_tiga_sudut_dan_modul_gelap(): void
    {
        $m = $this->gen->matrix('A');

        // Finder kiri-atas: sudut gelap, tengah gelap, cincin terang, separator terang.
        $this->assertTrue($m[0][0]);
        $this->assertTrue($m[3][3]);
        $this->assertFalse($m[1][1]);
        $this->assertFalse($m[0][7]);
        $this->assertFalse($m[7][0]);
        // Finder kanan-atas + kiri-bawah.
        $this->assertTrue($m[0][20]);
        $this->assertTrue($m[20][0]);
        // Modul gelap (v1: baris 13, kolom 8).
        $this->assertTrue($m[13][8]);
    }

    public function test_png_valid_dan_berdimensi_benar(): void
    {
        $png = $this->gen->png('A');
        $this->assertSame("\x89PNG", substr($png, 0, 4));

        $size = getimagesizefromstring($png);
        $this->assertSame(174, $size[0]); // (21 modul + 2*4 quiet zone) * skala 6
        $this->assertSame(174, $size[1]);
        $this->assertSame('image/png', $size['mime']);
    }

    public function test_data_uri_dan_deterministik(): void
    {
        $uri = $this->gen->dataUri('http://localhost:8000/lacak/LC-AB12CD34');
        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $this->assertSame($uri, $this->gen->dataUri('http://localhost:8000/lacak/LC-AB12CD34'));

        $png = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);
        $this->assertSame("\x89PNG", substr((string) $png, 0, 4));
    }

    public function test_teks_terlalu_panjang_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->gen->png(str_repeat('x', 107));
    }

    public function test_teks_kosong_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->gen->png('');
    }
}
