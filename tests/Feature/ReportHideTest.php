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
 * Tombol X sembunyikan laporan dari daftar admin (2026-12-06, "biar
 * clean look"; DITOLAK ditambah 2026-12-07). ZIP #88 (X dua tahap):
 * SEMUA status kini bisa disembunyikan ke tab Tersembunyi; X di tab
 * Tersembunyi menghapus permanen (Zip88Test). Laporan tidak dihapus
 * di tahap ini — hanya is_hidden=true dan hilang dari daftar dasbor,
 * /admin/laporan, dan Laporan Hari Ini; tetap tampil publik.
 */
class ReportHideTest extends TestCase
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
    }

    public function test_admin_bisa_sembunyikan_laporan_selesai(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->loginAdmin();
        $response = $this->post(route('admin.reports.hide', ['report' => $report->id]));

        $response->assertRedirect();
        $this->assertTrue($report->fresh()->is_hidden);
    }

    public function test_laporan_tersembunyi_tidak_tampil_di_daftar_admin(): void
    {
        // is_hidden tidak ada di $fillable (bukan mass assignment) —
        // tulis lewat forceFill seperti kolom internal lain.
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $report->forceFill(['is_hidden' => true])->save();

        $this->loginAdmin();
        $response = $this->get(route('admin.reports.index'));

        $response->assertOk();
        $response->assertDontSee($report->tracking_code);
    }

    public function test_admin_bisa_sembunyikan_laporan_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TOLAK]);

        $this->loginAdmin();
        $response = $this->post(route('admin.reports.hide', ['report' => $report->id]));

        $response->assertRedirect();
        $this->assertTrue($report->fresh()->is_hidden);
    }

    public function test_laporan_ditolak_tersembunyi_tampil_di_tab_tersembunyi_dan_bisa_ditampilkan_lagi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TOLAK]);

        $this->loginAdmin();
        $this->post(route('admin.reports.hide', ['report' => $report->id]));
        $this->assertTrue($report->fresh()->is_hidden);

        // Tab Tersembunyi (?hidden=1) tidak memfilter status — laporan
        // ditolak yang disembunyikan tampil di sana beserta tombol
        // "Tampilkan lagi".
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee($report->tracking_code)
            ->assertSee('Tampilkan lagi');

        $this->post(route('admin.reports.unhide', ['report' => $report->id]))
            ->assertRedirect();
        $this->assertFalse($report->fresh()->is_hidden);
    }

    public function test_tombol_x_tampil_untuk_semua_status_termasuk_laporan_baru(): void
    {
        // ZIP #88: X tahap 1 berlaku semua status (sebelumnya hanya
        // selesai/ditolak).
        $ditolak = $this->createReport(['status' => Report::STATUS_TOLAK]);
        $baru = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->loginAdmin();
        $response = $this->get(route('admin.reports.index'));

        $response->assertOk();
        $response->assertSee('/admin/laporan/'.$ditolak->id.'/sembunyikan', false);
        $response->assertSee('/admin/laporan/'.$baru->id.'/sembunyikan', false);
    }

    public function test_laporan_belum_selesai_bisa_disembunyikan(): void
    {
        // ZIP #88: laporan yang masih diproses pun bisa masuk tab
        // Tersembunyi (mis. laporan uji coba) lalu dihapus permanen
        // dari sana.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->loginAdmin();
        $response = $this->post(route('admin.reports.hide', ['report' => $report->id]));

        $response->assertRedirect();
        $this->assertTrue($report->fresh()->is_hidden);
    }

    public function test_tamu_tidak_bisa_sembunyikan_laporan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);

        $this->post(route('admin.reports.hide', ['report' => $report->id]))
            ->assertRedirect(route('admin.login'));

        $this->assertFalse($report->fresh()->is_hidden);
    }
}
