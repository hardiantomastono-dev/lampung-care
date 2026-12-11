<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Warna badge "diteruskan" (S-02): pil badge--proses harus kuning
 * seperti pin peta #eab308 (Report::mapMarkerColor 'proses') — dicek
 * pada BUNDLE hasil build-css.py (public.css + app.css), bukan hanya
 * di partial sumber, supaya build yang basi langsung ketahuan.
 */
class BadgeProsesColorTest extends TestCase
{
    public function test_bundle_publik_badge_proses_kuning_terang_dan_gelap(): void
    {
        $css = file_get_contents(public_path('css/public.css'));
        $this->assertNotFalse($css);

        // Terang: kuning muda + teks cokelat gelap (kontras 7,28:1).
        $this->assertStringContainsString('.badge--proses{background:#fde68a;color:#78350f}', $css);
        // Gelap: cerminan terang (latar kuning gelap + teks kuning terang).
        $this->assertStringContainsString('html[data-theme="dark"] .badge--proses{background:#78350f;color:#fde68a}', $css);
        // Biru lama tidak boleh tersisa di aturan badge--proses.
        $this->assertStringNotContainsString('.badge--proses{background:#dbeafe', $css);
        $this->assertStringNotContainsString('.badge--proses{background:#1e3a5f', $css);
    }

    public function test_bundle_admin_badge_proses_kuning(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertNotFalse($css);

        $this->assertSame(1, preg_match('/\.badge--proses\s*\{[^}]*\}/', $css, $m), 'aturan .badge--proses harus ada tepat satu di app.css');
        $this->assertStringContainsString('#fde68a', $m[0]);
        $this->assertStringContainsString('#78350f', $m[0]);
        $this->assertStringNotContainsString('#dbeafe', $m[0]);
        $this->assertStringNotContainsString('#1d4ed8', $m[0]);
    }
}
