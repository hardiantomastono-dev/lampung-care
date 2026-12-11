<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ZIP #127: penjelasan keamanan visual di halaman Bantuan.
 * Bagian "Bagaimana Data Anda Dijaga" tampil untuk tamu (Bantuan
 * memang terbuka tanpa masuk), berisi hanya perlindungan yang
 * benar-benar ada, TANPA detail yang membantu penyerang, dan
 * tanpa inline style/script baru (CSP utuh).
 */
class Zip127KeamananBantuanTest extends TestCase
{
    public function test_bagian_keamanan_tampil_di_bantuan_untuk_tamu(): void
    {
        $this->get('/bantuan')
            ->assertOk()
            ->assertSee('Bagaimana Data Anda Dijaga')
            ->assertSee('Kata sandi diblender (hash)')
            ->assertSee('Server tidak tahu kata sandi asli')
            ->assertSee('Lupa kata sandi? Buat yang baru')
            ->assertSee('Data warga terenkripsi')
            ->assertSee('Kode masuk sekali pakai')
            ->assertSee('Peran admin berjenjang')
            ->assertSee('Diblender jadi hash')
            ->assertSee('id="keamanan"', false)
            ->assertSee('aria-labelledby="keamanan-judul"', false);
    }

    public function test_tidak_ada_detail_sensitif_di_bagian_keamanan(): void
    {
        $html = $this->get('/bantuan')->assertOk()->getContent();

        // Nama tabel/kolom persis, algoritma, berkas rahasia, dan
        // nilai peran mentah tidak boleh bocor ke halaman publik.
        foreach ([
            'reporter_name',
            'reporter_wa',
            'is_super_admin',
            'petugas_lapangan',
            'APP_KEY',
            'bcrypt',
            'database.sqlite',
            '.env',
            'GEMINI',
        ] as $sensitif) {
            $this->assertStringNotContainsString($sensitif, $html, "Detail sensitif bocor di /bantuan: {$sensitif}");
        }
    }

    public function test_csp_utuh_dan_tanpa_inline_style_script_baru(): void
    {
        $response = $this->get('/bantuan')->assertOk();

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp, 'Header Content-Security-Policy tidak ada.');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'/", $csp);
        $this->assertStringNotContainsString("'unsafe-inline'", $csp);

        // Bagian keamanan tidak membawa atribut style= / <script>
        // sendiri; gayanya dari bundle public.css (partial
        // 08-keamanan.css) yang menghormati prefers-reduced-motion.
        $html = $response->getContent();
        $mulai = strpos($html, 'id="keamanan"');
        $akhir = strpos($html, 'id="bantuan"');
        $this->assertNotFalse($mulai);
        $this->assertNotFalse($akhir);
        $bagian = substr($html, $mulai, $akhir - $mulai);
        $this->assertStringNotContainsString('style=', $bagian);
        $this->assertStringNotContainsString('<script', $bagian);

        $css = file_get_contents(public_path('css/public/08-keamanan.css'));
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $bundle = file_get_contents(public_path('css/public.css'));
        $this->assertStringContainsString('.amansec', $bundle, 'Bundle public.css belum dibangun ulang.');
    }
}
