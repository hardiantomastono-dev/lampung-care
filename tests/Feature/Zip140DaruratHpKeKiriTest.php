<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #140 (koreksi user 12 Des 2026 10:12 WIB, screenshot HP
 * /darurat: "ini nomor daruratnya kurang ke kiri dikit"): di HP
 * kolom teks kartu nomor darurat terlalu ke kanan dan sempit.
 * Aturan HP di bundle CSS publik kini mengecilkan padding/jarak
 * kartu, melepas min-width kolom angka, dan membuat tombol
 * Telepon lebih ringkas — kolom teks geser ke kiri dan lebih
 * lebar. Warna, teks, nomor, dan fungsi tel: tidak berubah.
 */
class Zip140DaruratHpKeKiriTest extends TestCase
{
    use RefreshDatabase;

    public function test_halaman_darurat_tetap_utuh(): void
    {
        $this->get('/darurat')
            ->assertOk()
            ->assertSee('href="tel:112"', false)
            ->assertSee('Darurat Nasional', false)
            ->assertSee('href="tel:110"', false)
            ->assertSee('Nomor Lokal Lampung Timur', false);
    }

    public function test_bundle_css_memuat_aturan_kartu_darurat_hp(): void
    {
        $css = file_get_contents(public_path('css/public.css'));

        $this->assertStringContainsString('.emg-card{gap:10px;padding:16px 14px}', $css);
        $this->assertStringContainsString('.emg-num{font-size:28px;min-width:0}', $css);
        $this->assertStringContainsString('.emg-call{padding:9px 12px;font-size:12.5px}', $css);
        // Aturan lama yang membuat kolom teks sempit sudah tidak ada.
        $this->assertStringNotContainsString('.emg-num{font-size:30px;min-width:74px}', $css);
    }
}
