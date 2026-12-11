<?php

namespace Tests\Feature;

use App\Models\Story;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Bottom navigation HP + seksi Cerita Warga di beranda + perbaikan
 * kredit foto footer (cacat verifikasi homepage final).
 */
class BottomNavAndStoriesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    /** Kredit footer harus menyebut foto hero yang benar (Menara Siger).
     * Sejak r13 foto hero adalah foto kiriman user (Prof. Ihsan yang
     * generate — menggantikan foto asli travelspromo.com r12). */
    public function test_kredit_foto_footer_menara_siger(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Kredit foto hero DIHAPUS atas perintah user (06:36, "hilangi teks
        // ini") — beranda TIDAK BOLEH lagi menampilkan teks kredit itu.
        $this->get('/')
            ->assertOk()
            ->assertDontSee('Foto hero (Menara Siger): foto kiriman pengguna.')
            ->assertDontSee('travelspromo.com')
            ->assertDontSee('hasil generate AI')
            ->assertDontSee('buitenzorg812')
            ->assertDontSee('Fajrul Fala');
    }

    /** Bottom nav ada di HTML beranda: HANYA 3 item (Beranda, Lapor,
     * Lacak) + label + ikon SVG. Peta/Permasalahan/Cerita/Tentang
     * TIDAK ada di nav bawah. Peta + Cerita + Solusi DIHAPUS sebagai
     * halaman (A31, 2026-12-06); Permasalahan + Tentang tetap ada
     * sebagai route, hanya tidak di nav bawah.
     * Diperiksa di dalam blok <nav class="bottom-nav"> saja, karena
     * nav desktop tetap memuat tautan-tautan itu. */
    public function test_bottom_nav_ada_di_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $block = $this->bottomNavBlock('/');

        $this->assertStringContainsString('href="' . url('/') . '"', $block);
        $this->assertStringContainsString('href="' . url('/lapor') . '"', $block);
        $this->assertStringContainsString('href="' . url('/lacak') . '"', $block);
        $this->assertStringNotContainsString('href="' . url('/peta') . '"', $block);
        $this->assertStringNotContainsString('href="' . url('/permasalahan') . '"', $block);
        $this->assertStringNotContainsString('href="' . url('/cerita') . '"', $block);
        $this->assertStringNotContainsString('href="' . url('/tentang') . '"', $block);
        $this->assertSame(3, substr_count($block, '<a '), 'Bottom nav harus berisi tepat 3 tautan.');
    }

    /**
     * Item aktif mengikuti halaman yang dibuka — 3 item (Beranda,
     * Lapor, Lacak). Diperiksa di dalam blok bottom-nav saja: nav
     * desktop juga memakai class "active", jadi helper lama yang
     * memindai seluruh halaman bisa salah baca.
     */
    public function test_bottom_nav_item_aktif_sesuai_halaman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Beranda: Beranda aktif, Lapor + Lacak tidak.
        $this->assertBottomNavActive('/', '/');
        $this->assertBottomNavNotActive('/', '/lapor');
        $this->assertBottomNavNotActive('/', '/lacak');

        // Lapor (/lapor): Lapor aktif, Beranda + Lacak tidak.
        $this->assertBottomNavActive('/lapor', '/lapor');
        $this->assertBottomNavNotActive('/lapor', '/');
        $this->assertBottomNavNotActive('/lapor', '/lacak');

        // Lacak (/lacak dan hasil /lacak/{kode}): Lacak aktif,
        // Beranda + Lapor tidak.
        $this->assertBottomNavActive('/lacak', '/lacak');
        $this->assertBottomNavNotActive('/lacak', '/');
        $this->assertBottomNavNotActive('/lacak', '/lapor');
        $report = $this->createReport();
        $this->assertBottomNavActive('/lacak/' . $report->tracking_code, '/lacak');
        $this->assertBottomNavNotActive('/lacak/' . $report->tracking_code, '/');
        $this->assertBottomNavNotActive('/lacak/' . $report->tracking_code, '/lapor');
    }

    /** Bantu: isi blok <nav class="bottom-nav"> di halaman $path. */
    protected function bottomNavBlock(string $path): string
    {
        $content = $this->get($path)->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '#<nav class="bottom-nav"[^>]*>(.*?)</nav>#s',
            $content,
            "Blok bottom nav tidak ditemukan di halaman {$path}."
        );

        preg_match('#<nav class="bottom-nav"[^>]*>(.*?)</nav>#s', $content, $m);

        return $m[1];
    }

    /** Bantu: tautan $linkHref membawa class active di bottom nav
     * halaman $path. Regex longgar soal urutan/kelas lain (item Lapor
     * memakai class="mid active"). */
    protected function assertBottomNavActive(string $path, string $linkHref): void
    {
        $block = $this->bottomNavBlock($path);
        $href = preg_quote(url($linkHref), '#');

        $this->assertMatchesRegularExpression(
            '#<a href="' . $href . '"[^>]*class="[^"]*\bactive\b[^"]*"[^>]*>#',
            $block,
            "Tautan {$linkHref} seharusnya aktif di bottom nav halaman {$path}."
        );
    }

    /** Bantu: tautan $linkHref TIDAK membawa class active di bottom nav
     * halaman $path. */
    protected function assertBottomNavNotActive(string $path, string $linkHref): void
    {
        $block = $this->bottomNavBlock($path);
        $href = preg_quote(url($linkHref), '#');

        $this->assertDoesNotMatchRegularExpression(
            '#<a href="' . $href . '"[^>]*class="[^"]*\bactive\b[^"]*"#',
            $block,
            "Tautan {$linkHref} seharusnya TIDAK aktif di bottom nav halaman {$path}."
        );
    }

    /** Seksi "Cerita Warga" di beranda: empty state jujur bila belum
     * ada cerita. Halaman /cerita DIHAPUS (A31, 2026-12-06) — cerita
     * kini hanya tampil di beranda + detail /cerita/{story}. */
    public function test_cerita_kosong_tampil_empty_state(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Belum ada cerita yang diterbitkan.');
    }

    /** Hanya cerita terbit yang tampil di seksi beranda; draf + jadwal
     * masa depan disembunyikan. */
    public function test_cerita_hanya_yang_terbit_yang_tampil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Story::create([
            'title' => 'Menyeberang Jembatan Setiap Pagi',
            'body' => 'Setiap pagi anak-anak menyeberang jembatan gantung menuju sekolah.',
            'author_name' => 'Warga Way Bungur',
            'published_at' => now()->subDay(),
        ]);
        Story::create([
            'title' => 'Draf Belum Terbit',
            'body' => 'Cerita ini masih draf.',
            'published_at' => null,
        ]);
        Story::create([
            'title' => 'Cerita Masa Depan',
            'body' => 'Cerita ini dijadwalkan besok.',
            'published_at' => now()->addDay(),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Menyeberang Jembatan Setiap Pagi')
            ->assertSee('Warga Way Bungur')
            ->assertDontSee('Draf Belum Terbit')
            ->assertDontSee('Cerita Masa Depan')
            ->assertDontSee('Belum ada cerita yang diterbitkan.');
    }

    /** CSS: bottom nav sembunyi total secara default (desktop). */
    public function test_css_bottom_nav_sembunyi_di_desktop(): void
    {
        $css = file_get_contents(public_path('css/app.css'));

        $this->assertStringContainsString('.bottom-nav {', $css);
        $this->assertStringContainsString('display: none;', $css);
    }
}
