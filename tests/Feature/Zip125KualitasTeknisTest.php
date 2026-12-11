<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #125: kualitas teknis terlihat — performa mobile,
 * aksesibilitas/UX, SEO/lazy loading.
 *
 * - Meta description + Open Graph + theme-color hadir di halaman
 *   Masuk, beranda (sesudah login), dan dashboard admin.
 * - Dashboard admin noindex; halaman publik tidak.
 * - Skip link + target #konten-utama hadir di kedua layout.
 * - Preload font utama + hero beranda; maskot Masuk fetchpriority.
 * - CSP tetap terpasang (header tidak rusak oleh meta/preload).
 * - Aset gambar kunci jauh lebih ringan dari sebelum ZIP #125
 *   (maskot dulu 259.344 byte @1600px untuk tampilan maks 168px).
 */
class Zip125KualitasTeknisTest extends TestCase
{
    use RefreshDatabase;

    public function test_halaman_masuk_punya_meta_deskripsi_og_dan_preload(): void
    {
        $res = $this->get('/masuk')->assertOk();

        $res->assertSee('<meta name="description"', false)
            ->assertSee('property="og:title"', false)
            ->assertSee('property="og:image"', false)
            ->assertSee('name="theme-color" content="#1B4332"', false)
            ->assertSee('rel="preload" href="'.asset('fonts/plus-jakarta-sans.woff2').'" as="font"', false)
            ->assertSee('lc-siger-atas', false) // ZIP #128: siger ganti maskot
            ->assertSee('<html lang="id">', false);
    }

    public function test_beranda_sesudah_login_punya_meta_skip_link_dan_preload_hero(): void
    {
        $user = User::factory()->create();

        $res = $this->actingAs($user)->get('/')->assertOk();

        $res->assertSee('<meta name="description"', false)
            ->assertSee('Laporkan jalan rusak', false)
            ->assertSee('property="og:locale" content="id_ID"', false)
            ->assertSee('class="lc-skip" href="#konten-utama"', false)
            ->assertSee('id="konten-utama"', false)
            ->assertSee('as="image" fetchpriority="high"', false)
            ->assertDontSee('name="robots" content="noindex', false);
    }

    public function test_dashboard_admin_noindex_dan_skip_link(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = User::where('email', 'admin@lampungcare.local')->first();

        $res = $this->actingAs($admin, 'admin')->get('/admin')->assertOk();

        $res->assertSee('name="robots" content="noindex, nofollow"', false)
            ->assertSee('<meta name="description"', false)
            ->assertSee('class="lc-skip" href="#konten-utama"', false)
            ->assertSee('id="konten-utama"', false);
    }

    public function test_csp_tetap_terpasang_di_halaman_masuk_dan_beranda(): void
    {
        $this->get('/masuk')->assertOk()
            ->assertHeader('Content-Security-Policy');

        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertOk()
            ->assertHeader('Content-Security-Policy');
    }

    public function test_kartu_laporan_lazy_dan_decoding_async(): void
    {
        $blade = file_get_contents(resource_path('views/partials/report-card.blade.php'));

        $this->assertStringContainsString('loading="lazy" decoding="async" width="800" height="600"', $blade);
    }

    public function test_css_aksesibilitas_ada_di_kedua_bundle(): void
    {
        foreach (['css/public.css', 'css/app.css'] as $bundle) {
            $css = file_get_contents(public_path($bundle));
            $this->assertStringContainsString('.lc-skip:focus', $css, $bundle);
            $this->assertStringContainsString(':focus-visible{outline:3px', $css, $bundle);
            $this->assertStringContainsString('@media (pointer:coarse)', $css, $bundle);
        }
    }

    public function test_gambar_kunci_jauh_lebih_ringan(): void
    {
        // Ambang longgar di atas hasil ZIP #125, jauh di bawah ukuran lama.
        $this->assertLessThan(60_000, filesize(public_path('images/maskot-gajah-melambai.webp'))); // lama 259.344
        $this->assertLessThan(150_000, filesize(public_path('images/pelajar-generasi-muda.webp'))); // lama 447.748
        $this->assertLessThan(220_000, filesize(public_path('images/hero-laptop-user.jpg'))); // lama 286.459

        [$w, $h] = getimagesize(public_path('images/maskot-gajah-melambai.webp'));
        $this->assertSame([512, 512], [$w, $h]);
        // Dimensi peta TIDAK berubah: kalibrasi posisi pin bergantung padanya.
        [$pw, $ph] = getimagesize(public_path('images/peta-satelit.jpg'));
        $this->assertSame([1275, 948], [$pw, $ph]);
    }
}
