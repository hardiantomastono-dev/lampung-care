<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Grafik tren laporan di dasbor admin — ZIP #75.
 *
 * Periode: 12 minggu kalender terakhir (Senin–Minggu), minggu
 * berjalan ikut dihitung. Waktu dibekukan di Selasa 8 Des 2026
 * 10:00 WIB, jadi periodenya Senin 21 Sep 2026 – Minggu 13 Des 2026:
 * minggu pertama 21–27 Sep, minggu ke-11 30 Nov–6 Des, minggu
 * berjalan (ke-12) 7–13 Des.
 *
 * Angka NYATA dari database (bukan DATA DEMO seperti hero) dan
 * laporan tersembunyi (is_hidden) tidak ikut dihitung.
 */
class TrenLaporanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        // Selasa 8 Des 2026 — minggu berjalan 7–13 Des 2026.
        $this->travelTo(Carbon::create(2026, 12, 8, 10, 0, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        // H12-M6: EnsureAdmin menolak sesi admin tanpa stempel login
        // (admin_login_at) bila password_changed_at terisi — login
        // via form menulis stempel itu, actingAs tidak.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    /** Buat laporan lalu atur created_at-nya ke waktu tertentu. */
    private function laporanPada(string $waktu, array $overrides = []): Report
    {
        $report = $this->createReport($overrides);
        $report->forceFill([
            'created_at' => Carbon::parse($waktu),
            'updated_at' => Carbon::parse($waktu),
        ])->save();

        return $report->fresh();
    }

    public function test_angka_mingguan_benar_dan_batas_minggu_tepat(): void
    {
        // Minggu pertama periode (21–27 Sep): 3 laporan, termasuk
        // batas persis — Senin 00:00:00 dan Minggu 23:59:59.
        $this->laporanPada('2026-09-21 00:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-09-23 12:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-09-27 23:59:59', ['category_id' => $this->category->id]);
        // Minggu ke-11 (30 Nov–6 Des): 1 laporan.
        $this->laporanPada('2026-12-02 15:00:00', ['category_id' => $this->otherCategory->id]);
        // Minggu berjalan (7–13 Des): 2 laporan.
        $this->laporanPada('2026-12-07 09:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-12-08 09:30:00', ['category_id' => $this->category->id]);
        // Di luar periode (Minggu 20 Sep, minggu sebelum periode):
        // tidak ikut dihitung.
        $this->laporanPada('2026-09-20 10:00:00', ['category_id' => $this->category->id]);
        // Tersembunyi di minggu berjalan: tidak ikut dihitung.
        $tersembunyi = $this->laporanPada('2026-12-08 08:00:00', ['category_id' => $this->category->id]);
        $tersembunyi->forceFill(['is_hidden' => true])->save();

        $this->loginAdmin();

        $response = $this->get(route('admin.dashboard'))->assertOk();
        $tren = $response->viewData('tren');

        $this->assertCount(12, $tren['mingguan']);
        $this->assertSame(3, $tren['mingguan'][0]['jumlah']);
        $this->assertSame('21 Sep', $tren['mingguan'][0]['label']);
        $this->assertSame(0, $tren['mingguan'][1]['jumlah']);
        $this->assertSame(1, $tren['mingguan'][10]['jumlah']);
        $this->assertSame('30 Nov', $tren['mingguan'][10]['label']);
        $this->assertSame(2, $tren['mingguan'][11]['jumlah']);
        $this->assertSame('7 Des', $tren['mingguan'][11]['label']);
        $this->assertSame(6, $tren['total']);
        $this->assertSame('2026-09-21', $tren['mulai']->toDateString());
        $this->assertSame('2026-12-13', $tren['akhir']->toDateString());

        // Tinggi batang = persen dari batang tertinggi (3 → 120px
        // penuh di viewBox 0 0 36 120).
        $response
            ->assertSee('Tren Laporan')
            ->assertSee('total 6 laporan')
            ->assertSee('21 Sep 2026')
            ->assertSee('13 Des 2026')
            ->assertSee('height="120"', false)
            ->assertSee('height="80"', false)
            ->assertSee('height="40"', false)
            ->assertSee('height="0"', false);

        // H19-r13 (ZIP #92): angka hero hitungan asli, bukan demo.
        $response->assertViewHas('statsIsDemo', false);
    }

    public function test_rincian_per_kategori_benar_urut_terbanyak(): void
    {
        $this->laporanPada('2026-09-21 10:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-09-23 10:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-12-07 10:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-12-02 10:00:00', ['category_id' => $this->otherCategory->id]);
        // Tersembunyi: tidak masuk rincian kategori.
        $tersembunyi = $this->laporanPada('2026-12-08 08:00:00', ['category_id' => $this->otherCategory->id]);
        $tersembunyi->forceFill(['is_hidden' => true])->save();

        $this->loginAdmin();

        $response = $this->get(route('admin.dashboard'))->assertOk();
        $tren = $response->viewData('tren');

        $this->assertSame([
            ['nama' => $this->category->name, 'jumlah' => 3],
            ['nama' => $this->otherCategory->name, 'jumlah' => 1],
        ], $tren['perKategori']);

        // Lebar bar kategori = persen dari kategori terbanyak.
        $response
            ->assertSee($this->category->name)
            ->assertSee($this->otherCategory->name)
            ->assertSee('width="100"', false)
            ->assertSee('width="33"', false);
    }

    public function test_periode_kosong_menampilkan_nol_dengan_benar(): void
    {
        $this->loginAdmin();

        $response = $this->get(route('admin.dashboard'))->assertOk();
        $tren = $response->viewData('tren');

        $this->assertCount(12, $tren['mingguan']);
        $this->assertSame(0, $tren['total']);
        $this->assertSame([], $tren['perKategori']);
        foreach ($tren['mingguan'] as $minggu) {
            $this->assertSame(0, $minggu['jumlah']);
        }

        $response
            ->assertSee('Tren Laporan')
            ->assertSee('total 0 laporan')
            ->assertSee('height="0"', false)
            ->assertSee('Belum ada laporan yang tampil dalam 12 minggu terakhir');
    }

    public function test_tamu_dialihkan_dari_dashboard(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }
}
