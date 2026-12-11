<?php

namespace Tests\Feature;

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
 * ZIP #103 — istilah "Dashboard" (perintah user 9 Des 10:12:
 * "ini ko dasbor, pake dashboard").
 *
 * Semua teks yang terlihat user memakai "Dashboard": menu
 * sidebar, judul "Dashboard Lampung Timur", subjudul sidebar,
 * judul tab, breadcrumb, halaman login admin, Pengaturan, dan
 * pesan flash. Bukti render: HTML halaman admin + publik utama
 * tidak memuat kata "dasbor" sama sekali (case-insensitive;
 * "Dashboard" bukan mengandung "dasbor").
 */
class Zip103DashboardTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        $this->seed(AdminSeeder::class);

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('AdminUtama#2026Kuat')]);
    }

    private function loginAdminUtama(): void
    {
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_dashboard_admin_memakai_istilah_dashboard(): void
    {
        $this->loginAdminUtama();

        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('<title>Dashboard Admin — Lampung Care</title>', $html);
        $this->assertStringContainsString('Lampung Timur · Dashboard Admin', $html);
        $this->assertStringContainsString('<span>Dashboard</span>', $html);
        $this->assertStringContainsString('Dashboard <em>Lampung Timur</em>', $html);
        $this->assertStringNotContainsStringIgnoringCase('dasbor', $html);
    }

    public function test_halaman_admin_dan_publik_tanpa_kata_dasbor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Publik utama + login admin (tamu).
        foreach (['/', route('admin.login')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsStringIgnoringCase('dasbor', $html, $url);
        }
        $this->get(route('admin.login'))->assertSee('DASHBOARD ADMIN');

        // Halaman admin utama sebagai Admin Utama.
        $this->loginAdminUtama();
        foreach ([
            route('admin.reports.index'),
            route('admin.settings'),
            route('admin.admins.index'),
            route('admin.audit-log'),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('Dashboard', $html, $url);
            $this->assertStringNotContainsStringIgnoringCase('dasbor', $html, $url);
        }
    }
}
