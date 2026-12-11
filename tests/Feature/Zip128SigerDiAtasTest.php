<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ZIP #128: ikon siger emas di atas tulisan Lampung Care —
 * header publik (desktop + HP) dan halaman Masuk/Daftar/kode/
 * verifikasi/login admin. Urutan di HTML: siger dulu, baru
 * tulisan, supaya tampilannya siger di atas teks.
 */
class Zip128SigerDiAtasTest extends TestCase
{
    public function test_siger_di_atas_tulisan_di_halaman_masuk_dan_daftar(): void
    {
        foreach (['/masuk', '/daftar'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $posisiSiger = strpos($html, 'lc-siger-atas');
            $posisiNama = strpos($html, 'lc-lock-name');

            $this->assertNotFalse($posisiSiger, "Siger tidak ada di {$url}");
            $this->assertNotFalse($posisiNama, "Tulisan Lampung Care tidak ada di {$url}");
            $this->assertLessThan($posisiNama, $posisiSiger, "Siger harus di atas tulisan di {$url}");
            $this->assertStringContainsString('viewBox="0 0 48 32"', $html);
        }
    }

    public function test_siger_di_atas_tulisan_di_header_publik(): void
    {
        // /darurat terbuka untuk tamu dan memakai layout publik
        // (Bantuan kini tanpa header, ZIP #129).
        $html = $this->get('/darurat')->assertOk()->getContent();

        // Logo desktop + HP: dua-duanya siger lalu LAMPUNG CARE.
        $this->assertSame(2, substr_count($html, '<span>LAMPUNG CARE</span>'));
        $this->assertStringNotContainsString('LAMPUNG<br>CARE', $html);

        $css = file_get_contents(public_path('css/public.css'));
        $this->assertStringContainsString('flex-direction:column', $css);
    }

    public function test_fokus_kotak_isian_hijau_bukan_kuning_dan_tanpa_tautan_darurat(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('/\.lc-lock-field:focus-within\s*\{[^}]*border-color:\s*#7fd6a4/', $css);

        foreach (['/masuk', '/daftar', '/lupa-kata-sandi'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('Keadaan darurat?')
                ->assertSee('Butuh panduan?')
                ->assertSee('Bantuan');
        }
    }

    public function test_lupa_kata_sandi_gaya_masuk_tanpa_header_publik(): void
    {
        $html = $this->get('/lupa-kata-sandi')->assertOk()->getContent();

        $this->assertStringContainsString('lc-lock', $html);
        $this->assertStringContainsString('lc-siger-atas', $html);
        $this->assertStringContainsString('LUPA KATA SANDI', $html);
        $this->assertStringNotContainsString('nav class="top"', $html);
        $this->assertStringNotContainsString('id="v-lupa-sandi"', $html);
    }

    public function test_teks_kode_dihapus_dari_masuk_dan_admin_gaya_dashboard(): void
    {
        $this->get('/masuk')->assertOk()
            ->assertDontSee('Sesudah email dan kata sandi benar');

        // Masuk Admin: kartu tengah warna dashboard, tanpa sidebar
        // menu (ZIP #130), tanpa tautan darurat/panduan.
        $this->get('/admin/login')->assertOk()
            ->assertSee('lc-lock-admin', false)
            ->assertDontSee('lc-admin-side', false)
            ->assertDontSee('lc-admin-menu', false)
            ->assertSee('DASHBOARD ADMIN')
            ->assertDontSee('Keadaan darurat?')
            ->assertDontSee('Butuh panduan?');
    }
}
