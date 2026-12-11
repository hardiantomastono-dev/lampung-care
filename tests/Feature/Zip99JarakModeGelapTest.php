<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #99 — JARAK + MODE GELAP (laporan user 8 Des malam; item ZIP #93
 * tidak terbukti di laptop user):
 *
 * 1. Masuk: jarak "Lupa kata sandi?" -> blok Bukti manusia
 *    (ZIP #106: .lc-lock-forgot margin-bottom 18px di app.css).
 * 2. Lacak: "Punya nomor WhatsApp..." 28px di bawah tombol
 *    (#v-lacak>.form-followup).
 * 3. Riwayat Saya: "Belum punya kode lacak?" 28px di bawah tombol
 *    (#v-riwayat>.form-followup).
 * 4. Tombol "+ Laporkan Masalah" (.btn.y) mode gelap: latar #263d35,
 *    border #e5a900, teks terang #f2cb70; hover #2b5a3c/#ffe9a8.
 *    Akar masalah lama: html[data-theme="dark"] .btn:hover
 *    (spesifisitas 0,3,1) mengalahkan .btn.y:hover (0,3,0) sehingga
 *    latar emas hilang dan teks #2a2000 hitam di atas gelap.
 *
 * Verifikasi render: HTML halaman hasil GET + isi bundle public.css
 * yang benar-benar dimuat layout, termasuk urutan cascade (aturan
 * #99 harus muncul SESUDAH aturan lama yang dikalahkannya).
 */
class Zip99JarakModeGelapTest extends TestCase
{
    use RefreshDatabase;

    public function test_halaman_masuk_lacak_riwayat_memuat_elemen_yang_diberi_jarak(): void
    {
        $this->get(route('auth.login'))
            ->assertOk()
            ->assertSee('class="lc-lock-forgot"', false)
            ->assertSee('Lupa kata sandi?')
            ->assertSee('Bukti manusia');

        $this->masukSebagaiWarga(); // ZIP #104: Lacak/Riwayat wajib masuk dulu
        $this->get(route('track.index'))
            ->assertOk()
            ->assertSee('class="hint form-followup"', false)
            ->assertSee('Punya nomor WhatsApp yang dipakai saat melapor?');

        $this->get(route('riwayat.index'))
            ->assertOk()
            ->assertSee('class="hint form-followup"', false)
            ->assertSee('Belum punya kode lacak?');
    }

    public function test_css_jarak_28px_dan_menang_cascade_di_bundle(): void
    {
        $public = file_get_contents(public_path('css/public.css'));

        // Jarak Lacak/Riwayat: selektor ID + 28px, sesudah aturan #93.
        $baru = '#v-lacak>.form-followup,#v-riwayat>.form-followup{margin-top:28px}';
        $lama = '.form-followup{margin-top:18px}';
        $this->assertStringContainsString($baru, $public);
        $this->assertGreaterThan(strpos($public, $lama), strpos($public, $baru));

        // Jarak Masuk (ZIP #106): .lc-lock-forgot di bundle app.css
        // yang dimuat halaman Masuk tersendiri.
        $app = file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString(
            ".lc-lock-forgot {\n    margin: -4px 0 18px;",
            $app
        );
        // Panel diagonal lama tidak lagi ada di bundle publik.
        $this->assertStringNotContainsString('.auth-page .curved-shape {', $public);
    }

    public function test_tombol_laporkan_masalah_terbaca_di_mode_gelap(): void
    {
        $public = file_get_contents(public_path('css/public.css'));

        $gelap = 'html[data-theme="dark"] .btn.y{background:#263d35;border-color:#e5a900;color:#f2cb70}';
        $gelapHover = 'html[data-theme="dark"] .btn.y:hover{background:#2b5a3c;border-color:#f2cb70;color:#ffe9a8}';
        $this->assertStringContainsString($gelap, $public);
        $this->assertStringContainsString($gelapHover, $public);

        // Aturan gelap #99 harus sesudah aturan hover gelap lama yang
        // dulu menghilangkan latar emas tombol ini.
        $hoverLama = 'html[data-theme="dark"] .btn:hover{background:rgba(255,255,255,.09)}';
        $this->assertGreaterThan(strpos($public, $hoverLama), strpos($public, $gelapHover));

        // Mode terang tidak berubah: emas + teks gelap dari preview.
        $this->assertStringContainsString('.btn.y{background:var(--y);border-color:var(--y);color:#2a2000}', $public);
        $this->assertStringContainsString(':root{--y:#e5a900}', $public);
    }
}
