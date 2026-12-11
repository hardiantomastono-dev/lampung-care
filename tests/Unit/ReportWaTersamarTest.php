<?php

namespace Tests\Unit;

use App\Models\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Test ini memakai Tests\TestCase (bukan PHPUnit murni) sejak
// 2026-12-07: cast 'encrypted' pada reporter_wa butuh encrypter
// aplikasi (APP_KEY) — tanpa aplikasi yang di-bootstrap, set
// atribut melempar "Call to a member function encrypt() on null".
// Test tidak menyentuh database (hanya `new Report`), jadi tanpa
// RefreshDatabase.
class ReportWaTersamarTest extends TestCase
{
    /**
     * Penyamaran nomor WA ala Nia Cake: 5 digit awal + **** + 5 digit
     * akhir. Nomor lengkap tidak boleh dirender di layar mana pun.
     */
    #[DataProvider('penyamaranProvider')]
    public function test_wa_tersamar(?string $wa, string $expected): void
    {
        $report = new Report(['reporter_wa' => $wa]);

        $this->assertSame($expected, $report->waTersamar());
    }

    public static function penyamaranProvider(): array
    {
        return [
            'format 08 persis contoh' => ['0857123451324', '08571****51324'],
            'format +62 dinormalisasi ke 08' => ['+62857123451324', '08571****51324'],
            'format 62 dinormalisasi ke 08' => ['62857123451324', '08571****51324'],
            'nomor valid pendek' => ['081234567890', '08123****67890'],
            'null (baris demo lama) tampil strip' => [null, '—'],
            'string kosong tampil strip' => ['', '—'],
            'terlalu pendek tidak membocorkan digit' => ['08123', '****'],
            '10 digit (awal+akhir akan tumpang tindih) tampil ****' => ['0812345678', '****'],
        ];
    }
}
