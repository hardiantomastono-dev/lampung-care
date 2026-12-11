<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * H17-r13 (keputusan user 2026-12-08 15:20, "dibuat bertambah, karna
 * itu fitur"): angka beranda adalah HITUNGAN ASLI dari database
 * (HomeController::statistikNyata()) — bertambah saat laporan
 * non-demo masuk; laporan demo dikecualikan; tanpa angka demo
 * 136/140/248+ dan tanpa tren persentase karangan.
 */
class Hunt17R13HitunganAsliBerandaTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    public function test_laporan_non_demo_menaikkan_angka_total_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $stats = $this->get('/')->assertOk()->viewData('stats');
        $this->assertSame(0, $stats['total']['nilai']);

        $this->createReport(['status' => 'baru_masuk']);

        $stats = $this->get('/')->assertOk()->viewData('stats');
        $this->assertSame(1, $stats['total']['nilai']);
        $this->assertSame(1, $stats['teridentifikasi']['nilai']);
        $this->assertSame(1, $stats['wilayah']['nilai']);
        $this->assertSame(0, $stats['ditindaklanjuti']['nilai']);
    }

    public function test_laporan_demo_tidak_mengubah_angka_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #98 (keputusan user 9 Des 08:15, opsi 2 — MENGGANTI
        // aturan lama tes ini): selama BELUM ada laporan asli
        // yang diteruskan, statistik ikut menghitung demo DAN
        // berlabel DATA DEMO. Hunt 21 M10: laporan asli yang baru
        // masuk BELUM mematikan demo; peralihan dipicu laporan
        // asli pertama yang diteruskan.
        $this->createReport(['is_demo' => true, 'status' => 'baru_masuk']);

        $response = $this->get('/')->assertOk();
        $stats = $response->viewData('stats');
        $this->assertTrue($response->viewData('statsIsDemo'));
        $this->assertSame(1, $stats['total']['nilai']);
        $this->assertSame(1, $stats['teridentifikasi']['nilai']);
        $this->assertSame(1, $stats['wilayah']['nilai']);
        $this->assertSame(0, $stats['ditindaklanjuti']['nilai']);

        // Laporan asli baru masuk: demo MASIH tampil berlabel.
        $this->createReport(['status' => 'baru_masuk']);

        $response = $this->get('/')->assertOk();
        $this->assertTrue($response->viewData('statsIsDemo'));

        // ZIP #130: laporan asli diteruskan, demo tetap tampil.
        $this->createReport(['status' => 'diteruskan']);

        $response = $this->get('/')->assertOk();
        $stats = $response->viewData('stats');
        $this->assertTrue($response->viewData('statsIsDemo'));
        $this->assertSame(1, $stats['total']['nilai']);
    }

    public function test_beranda_tidak_menampilkan_angka_demo_atau_tren_karangan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')
            ->assertOk()
            ->assertSee('Total Laporan')
            ->assertSee('Permasalahan Aktif')
            ->assertSee('Wilayah Terdampak')
            ->assertSee('Disetujui/Diteruskan')
            ->assertDontSee('DATA DEMO')
            ->assertDontSee('248+')
            ->assertDontSee('136+')
            ->assertDontSee('140+')
            ->assertDontSee('+12%')
            ->assertDontSee('+8%')
            ->assertDontSee('+5%')
            ->assertDontSee('+10%');
    }
}
