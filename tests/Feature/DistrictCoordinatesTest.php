<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tes regresi koordinat peta (Hunt 13, ZIP #69): 5 titik pesisir
 * yang nilai lamanya jatuh di laut sudah diperbaiki dan diverifikasi
 * reverse-geocode Nominatim 2026-12-07 ke daratan Lampung Timur;
 * 19 titik lainnya terverifikasi di daratan dan tidak diubah.
 *
 * Tes ini mengunci nilai yang sudah dikoreksi (supaya tidak kembali
 * ke nilai lama) dan memastikan semua 24 titik berada dalam rentang
 * wajar Lampung Timur (sama seperti MapController::titikValid).
 */
class DistrictCoordinatesTest extends TestCase
{
    public function test_lima_titik_pesisir_sudah_dikoreksi(): void
    {
        $koordinat = config('district-coordinates');

        $this->assertSame(-5.34, $koordinat['Labuhan Maringgai']['latitude']);
        $this->assertSame(105.76528, $koordinat['Labuhan Maringgai']['longitude']);

        $this->assertSame(-5.36438, $koordinat['Melinting']['latitude']);
        $this->assertSame(105.74982, $koordinat['Melinting']['longitude']);

        $this->assertSame(-5.50598, $koordinat['Pasir Sakti']['latitude']);
        $this->assertSame(105.7767, $koordinat['Pasir Sakti']['longitude']);

        $this->assertSame(-5.42722, $koordinat['Waway Karya']['latitude']);
        $this->assertSame(105.58581, $koordinat['Waway Karya']['longitude']);

        $this->assertSame(-5.17111, $koordinat['Way Jepara']['latitude']);
        $this->assertSame(105.72111, $koordinat['Way Jepara']['longitude']);
    }

    public function test_nilai_lama_yang_jatuh_di_laut_tidak_kembali(): void
    {
        $koordinat = config('district-coordinates');

        // Nilai lama (semua jatuh di laut / jauh dari daratan).
        $nilaiLama = [
            'Labuhan Maringgai' => [-5.35, 105.95],
            'Melinting' => [-5.30, 106.05],
            'Pasir Sakti' => [-5.45, 106.05],
            'Waway Karya' => [-5.20, 105.95],
            'Way Jepara' => [-5.25, 105.90],
        ];

        foreach ($nilaiLama as $kecamatan => [$lat, $lng]) {
            $this->assertNotSame($lat, $koordinat[$kecamatan]['latitude'], "{$kecamatan}: latitude lama kembali.");
            $this->assertNotSame($lng, $koordinat[$kecamatan]['longitude'], "{$kecamatan}: longitude lama kembali.");
        }
    }

    public function test_semua_24_titik_dalam_rentang_lampung_timur(): void
    {
        $koordinat = config('district-coordinates');

        $this->assertCount(24, $koordinat, 'Jumlah kecamatan harus 24.');

        foreach ($koordinat as $kecamatan => $titik) {
            $this->assertGreaterThanOrEqual(-5.6, $titik['latitude'], "{$kecamatan}: latitude di bawah rentang.");
            $this->assertLessThanOrEqual(-4.4, $titik['latitude'], "{$kecamatan}: latitude di atas rentang.");
            $this->assertGreaterThanOrEqual(105.25, $titik['longitude'], "{$kecamatan}: longitude di bawah rentang.");
            $this->assertLessThanOrEqual(106.3, $titik['longitude'], "{$kecamatan}: longitude di atas rentang.");
        }
    }
}
