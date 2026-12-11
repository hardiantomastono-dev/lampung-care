<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

// ZIP #130, 7 poin permintaan user 10 Des 17:48–17:58:
// 1 peta 50/50 teks kecil peta besar, 2 Masuk Admin gaya lama,
// 3 pin sesuai kecamatan, 4 tanpa tombol Dashboard di website,
// 5 detail normal, 6 data demo tampil, 7 sesi terpisah.
class Zip130PetaLimaPuluhTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    public function test_css_beranda_lima_puluh_lima_puluh(): void
    {
        $css = file_get_contents(public_path('css/public.css'));

        $this->assertStringContainsString('.main{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}', $css);
        $this->assertStringContainsString('.main>.map.dm{max-width:none;width:auto}', $css);
        $this->assertStringContainsString('.main>.map.dm h3{padding:9px 14px;font-size:13px}', $css);
        $this->assertStringContainsString('.main>.map.dm .msub{font-size:11px;line-height:1.4;padding:6px 14px 4px;max-width:none}', $css);
        $this->assertStringContainsString('.main>.map.dm .mp{flex:1 1 auto;min-height:340px}', $css);
        // Detail permasalahan tidak melebar penuh.
        $this->assertStringContainsString('#v-detail>*{width:min(960px,100%)}', $css);
    }

    public function test_masuk_admin_tanpa_sidebar(): void
    {
        $this->get('/admin/login')->assertOk()
            ->assertSee('Masuk Admin')
            ->assertSee('Ingat saya')
            ->assertDontSee('lc-admin-side', false)
            ->assertDontSee('lc-admin-menu', false)
            ->assertDontSee('Cerita Warga');
    }

    public function test_pin_mataram_baru_di_kecamatannya(): void
    {
        $peta = config('district-coordinates');

        $this->assertSame(-5.30233, $peta['Mataram Baru']['latitude']);
        $this->assertSame(105.76369, $peta['Mataram Baru']['longitude']);
        $this->assertCount(24, $peta);
    }

    public function test_website_tanpa_tombol_dashboard_dan_sesi_terpisah(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_super_admin' => true]);
        $warga = User::factory()->create();

        $this->actingAs($admin, 'admin');
        $this->actingAs($warga, 'web');
        $this->get('/')->assertOk()->assertDontSee('· Dashboard')
            ->assertSee('action="'.route('auth.logout').'"', false)
            ->assertDontSee('action="'.route('admin.logout').'"', false);

        // Keluar website: dashboard tetap masuk.
        $this->post('/keluar');
        $this->assertGuest('web');
        $this->assertAuthenticatedAs($admin, 'admin');

        // Keluar dashboard: website tetap masuk.
        $this->actingAs($warga, 'web');
        $this->post('/admin/logout');
        $this->assertGuest('admin');
        $this->assertAuthenticatedAs($warga, 'web');
    }

    public function test_data_demo_tetap_tampil(): void
    {
        $demo = $this->createReport(['is_demo' => true, 'status' => 'diteruskan']);
        $this->createReport(['status' => 'diteruskan']);

        $this->actingAs(User::factory()->create());
        $respons = $this->get('/')->assertOk();
        $this->assertTrue($respons->viewData('statsIsDemo'));
        $this->assertTrue($respons->viewData('latestReports')->contains('id', $demo->id));
    }
}
