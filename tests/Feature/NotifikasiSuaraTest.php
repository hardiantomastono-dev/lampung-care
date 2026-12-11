<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #79: suara notifikasi dasbor (WebAudio, tanpa file audio /
 * CDN / dependensi baru) + tombol bisu/nyala di samping chip
 * laporan baru.
 *
 * Logika JS "bunyi HANYA bila count NAIK" TIDAK bisa dites di
 * phpunit (tidak ada browser di sini) — seperti halnya JS polling
 * ZIP #68; yang dikunci tes adalah sisi server + markup yang
 * dipakai JS: tombol toggle di dasbor admin (id, aria-pressed,
 * aria-label, label), tamu dialihkan, dan endpoint
 * /admin/notifikasi-baru tetap seperti semula.
 */
class NotifikasiSuaraTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_tamu_dialihkan_dari_dashboard(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_dashboard_admin_memuat_tombol_toggle_suara(): void
    {
        $this->createReport(['status' => 'baru_masuk', 'title' => 'Jalan rusak di desa kami']);
        $this->loginAdmin();

        $this->get('/admin')
            ->assertOk()
            // Tombol toggle suara: id + keadaan awal Nyala (default
            // localStorage 'lc-notif-sound' = '1'; JS menyelaraskan
            // dengan nilai tersimpan saat muat).
            ->assertSee('id="lc-notif-sound-toggle"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertSee('aria-label="Suara notifikasi: Nyala (bunyi sesudah interaksi pertama di halaman)"', false)
            ->assertSee('Suara notifikasi: Nyala')
            ->assertSee('id="lc-notif-sound-label"', false)
            // Tombol di samping chip laporan baru (bukan di toast).
            ->assertSee('id="lc-baru-chip"', false)
            ->assertSee('lc-baru-row', false);
    }

    public function test_dashboard_tanpa_laporan_baru_tetap_memuat_tombol_suara(): void
    {
        $this->loginAdmin();

        $this->get('/admin')
            ->assertOk()
            ->assertSee('id="lc-notif-sound-toggle"', false)
            ->assertSee('Suara notifikasi: Nyala');
    }

    public function test_endpoint_notifikasi_baru_tetap_seperti_semula(): void
    {
        $this->createReport(['status' => 'baru_masuk', 'title' => 'Jalan rusak di desa kami']);
        $this->loginAdmin();

        $response = $this->getJson('/admin/notifikasi-baru')->assertOk();
        $data = $response->json();

        $this->assertSame(1, $data['antrean']);
        $this->assertCount(1, $data['terbaru']);
        $this->assertSame('Jalan rusak di desa kami', $data['terbaru'][0]['judul']);
        // TIDAK ada data pelapor di respons (nama/WA tidak bocor).
        $this->assertStringNotContainsString('Budi Santoso', $response->getContent());
        $this->assertStringNotContainsString('081234567890', $response->getContent());
        $this->assertStringNotContainsString('reporter', $response->getContent());
    }
}
