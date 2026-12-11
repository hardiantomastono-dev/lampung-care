<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R11-02 (hunt putaran 11): hash CSP untuk atribut style="...".
 *
 * Kebenaran yang ditegakkan tes ini: hash di style-src HANYA
 * mengesahkan elemen <style>; untuk atribut style="..." hash hanya
 * berlaku bila tercantum di style-src-attr BERSAMA 'unsafe-hashes'
 * (Chromium mengabaikan hash style-src untuk atribut). Karena itu
 * header WAJIB memuat direktif style-src-attr eksplisit dengan
 * hash yang sama, dan daftar hash WAJIB sama persis dengan nilai
 * style="..." statis yang masih dipakai di Blade (tidak lebih —
 * hash yatim — dan tidak kurang — gaya terblokir diam-diam).
 *
 * Template email (resources/views/emails/) DIKECUALIKAN: email
 * tidak disajikan lewat HTTP sehingga header CSP tidak berlaku.
 */
class CspStyleSrcAttrTest extends TestCase
{
    use RefreshDatabase;

    /** Hash yatim yang dihapus di R11-02 (14 hash, bukan 15). */
    private const HASH_YATIM = [
        // 6 warna latar legenda (dulu style="background:...", kini class .lg-dot--*).
        'sha256-U7QGnX3+W9591oSb2pNOEhIOXF7UH4SDaR4a3fCIFu0=', // background:#16a34a
        'sha256-bASgZ39jXYMyQ0nnUix3LSlYCB0XOt5NzlcWhqLoVvA=', // background:#2563eb
        'sha256-/YwlC1pREIzT9ae18+7apzHfJHfl9aS5MfJ1PbrNstg=', // background:#ea580c
        'sha256-6Yrf8y/lyEvT+bk7HaNQydA5dm3t79AoC13BTRwPMOc=', // background:#dc2626
        'sha256-4nLFSTp1UoZQ6vdq+4+4vkB4HijBAsah5KW4GulpZ1A=', // background:#eab308
        'sha256-CgWa8diOOyzTYGR7T5aV/AtguzeOBj6XMkgYn3LiS5w=', // background:#6b7280
        // 7 nilai --swatch: preset aksen (kini class .sw--*).
        'sha256-q7WrNH14B56tADMNKEljJIMoq0BSOn/V5CeimjRDcWQ=', // --swatch:#1B4332
        'sha256-AMwmnAaEYM3l/XIps+r/TsEkKzxgM93k4fgU0e6PXiU=', // --swatch:#C2185B
        'sha256-NTCXMOo+HEQa8QVfPe1kaYax1K8Kg/Gc9Rnn0U64Jho=', // --swatch:#E67E22
        'sha256-cP47Svsg1E3tU62T5Vp38q8Gymi3t+cqZu1c4zAaKc0=', // --swatch:#2E8B74
        'sha256-nYSSUFdViu6LHGG9zrXzyMGKbaN8pgYk8BHQX2OIwJ8=', // --swatch:#2563EB
        'sha256-SoCL+dF6C6gSSSr6Y8ookQNU02rEBTtHh73paIDNXzU=', // --swatch:#C9A227
        'sha256-HLe58QVf65kdfRSBRmIUpgsblI6uVkN4Yn7hNQOT8MA=', // --swatch:#7C3AED
        // 1 sr-only (kini class .sr-only di CSS).
        'sha256-CWn35lb5TRkhXKwubFUo2GwbpJpYAjn0LxTMMMDwD68=', // position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)
    ];

    private function headerCsp(): string
    {
        $response = $this->get('/');
        $response->assertOk();

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotEmpty($csp, 'Header Content-Security-Policy tidak ada.');

        return $csp;
    }

    /** Potongan direktif style-src-attr dari header CSP. */
    private function direktifStyleSrcAttr(string $csp): string
    {
        $this->assertMatchesRegularExpression(
            '/style-src-attr[^;]+/',
            $csp,
            'Header CSP harus memuat direktif style-src-attr eksplisit (R11-02) — tanpa itu Chromium memblokir atribut style="..." meski hash-nya ada di style-src.'
        );

        preg_match('/style-src-attr[^;]+/', $csp, $m);

        return $m[0];
    }

    /** Semua nilai style="..." statis di Blade (kecuali email + komentar Blade). */
    private function nilaiStyleBlade(): array
    {
        $nilai = [];
        $dir = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($dir as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Template email tidak disajikan lewat HTTP — CSP tidak berlaku.
            if (str_contains($file->getPath(), DIRECTORY_SEPARATOR.'emails')) {
                continue;
            }
            $isi = (string) file_get_contents($file->getPathname());
            $isi = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $isi);
            preg_match_all('/style="([^"]*)"/', $isi, $m);
            foreach ($m[1] as $v) {
                $nilai[$v] = $file->getPathname();
            }
        }

        return $nilai;
    }

    public function test_header_memuat_style_src_attr_dengan_unsafe_hashes(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $csp = $this->headerCsp();

        $this->assertStringContainsString(
            "style-src-attr 'unsafe-hashes'",
            $csp,
            "style-src-attr harus membawa 'unsafe-hashes' — tanpa itu hash tidak berlaku untuk atribut style (R11-02)."
        );
    }

    public function test_hash_r11_01_ada_di_style_src_attr(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $attr = $this->direktifStyleSrcAttr($this->headerCsp());

        foreach (['margin:14px 0 0', 'display:inline', 'margin-bottom:18px', 'display:inline;margin-left:8px'] as $style) {
            $hash = 'sha256-'.base64_encode(hash('sha256', $style, true));
            $this->assertStringContainsString($hash, $attr, "Hash CSP untuk style \"{$style}\" (R11-01) tidak ada di style-src-attr.");
        }
    }

    public function test_semua_style_inline_blade_hashnya_ada_di_style_src_attr(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $attr = $this->direktifStyleSrcAttr($this->headerCsp());

        foreach ($this->nilaiStyleBlade() as $style => $file) {
            $hash = 'sha256-'.base64_encode(hash('sha256', $style, true));
            $this->assertStringContainsString(
                $hash,
                $attr,
                "Hash CSP untuk style \"{$style}\" ({$file}) tidak ada di style-src-attr — gaya itu akan diblokir diam-diam di Chromium."
            );
        }
    }

    public function test_hash_yatim_r11_02_tidak_ada_di_header(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $csp = $this->headerCsp();

        foreach (self::HASH_YATIM as $hash) {
            $this->assertStringNotContainsString($hash, $csp, "Hash yatim {$hash} masih ada di header CSP (R11-02).");
        }
    }
}
