<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Institution;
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
 * Pengingat laporan menumpuk (SLA) — ZIP #74.
 *
 * Definisi (SATU sumber: Report::isMenumpuk() / scopeMenumpuk(),
 * ambang di config/sla.php): laporan berstatus baru_masuk /
 * diperiksa_ai / menunggu_admin yang umurnya mencapai ambang —
 * BIASA 7 hari, DARURAT (is_darurat ATAU urgency 'tinggi') 3 hari.
 * Laporan diteruskan / selesai / ditolak tidak pernah menumpuk.
 */
class SlaMenumpukTest extends TestCase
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
        // H12-M6: EnsureAdmin menolak sesi admin tanpa stempel login
        // (admin_login_at) bila password_changed_at terisi — login
        // via form menulis stempel itu, actingAs tidak.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    /** Buat laporan lalu mundurkan created_at-nya N hari. */
    private function laporanUmur(int $hari, array $overrides = []): Report
    {
        $report = $this->createReport($overrides);
        $report->forceFill(['created_at' => now()->subDays($hari)])->save();

        return $report->fresh();
    }

    public function test_laporan_lama_menunggu_menumpuk_laporan_baru_tidak(): void
    {
        $lama = $this->laporanUmur(8, ['status' => Report::STATUS_ADMIN]);
        $baru = $this->laporanUmur(2, ['status' => Report::STATUS_ADMIN]);

        $this->assertTrue($lama->isMenumpuk());
        $this->assertFalse($baru->isMenumpuk());
        $this->assertSame(7, $lama->ambangMenumpukHari());
        $this->assertSame(8, $lama->umurHari());
    }

    public function test_laporan_sudah_diteruskan_tidak_pernah_menumpuk(): void
    {
        $diteruskan = $this->laporanUmur(30, ['status' => Report::STATUS_TERUSKAN]);
        $selesai = $this->laporanUmur(30, ['status' => Report::STATUS_SELESAI]);
        $ditolak = $this->laporanUmur(30, ['status' => Report::STATUS_TOLAK]);

        $this->assertFalse($diteruskan->isMenumpuk());
        $this->assertFalse($selesai->isMenumpuk());
        $this->assertFalse($ditolak->isMenumpuk());
    }

    public function test_ambang_darurat_tiga_hari(): void
    {
        // Darurat umur 4 hari → menumpuk; biasa umur 4 hari → belum.
        $darurat = $this->laporanUmur(4, ['status' => Report::STATUS_ADMIN, 'is_darurat' => true]);
        $biasa = $this->laporanUmur(4, ['status' => Report::STATUS_ADMIN]);
        // Darurat umur 2 hari → belum menumpuk.
        $daruratMuda = $this->laporanUmur(2, ['status' => Report::STATUS_ADMIN, 'is_darurat' => true]);
        // Urgency 'tinggi' (tanpa is_darurat) ikut ambang darurat.
        $urgensiTinggi = $this->laporanUmur(4, ['status' => Report::STATUS_ADMIN, 'urgency' => Report::URGENSI_TINGGI]);

        $this->assertTrue($darurat->isMenumpuk());
        $this->assertSame(3, $darurat->ambangMenumpukHari());
        $this->assertFalse($biasa->isMenumpuk());
        $this->assertFalse($daruratMuda->isMenumpuk());
        $this->assertTrue($urgensiTinggi->isMenumpuk());
        $this->assertSame(3, $urgensiTinggi->ambangMenumpukHari());
    }

    public function test_scope_menumpuk_hanya_mengembalikan_yang_menumpuk(): void
    {
        $this->laporanUmur(8, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Lama Menunggu']);
        $this->laporanUmur(4, ['status' => Report::STATUS_BARU, 'is_darurat' => true, 'title' => 'Laporan Darurat Empat Hari']);
        $this->laporanUmur(2, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Baru Dua Hari']);
        $this->laporanUmur(30, ['status' => Report::STATUS_TERUSKAN, 'title' => 'Laporan Lama Diteruskan']);

        $menumpuk = Report::menumpuk()->pluck('title')->all();

        $this->assertContains('Laporan Lama Menunggu', $menumpuk);
        $this->assertContains('Laporan Darurat Empat Hari', $menumpuk);
        $this->assertNotContains('Laporan Baru Dua Hari', $menumpuk);
        $this->assertNotContains('Laporan Lama Diteruskan', $menumpuk);
        $this->assertCount(2, $menumpuk);
    }

    public function test_dashboard_menampilkan_kartu_menumpuk_dengan_lima_tertua(): void
    {
        $this->loginAdmin();

        // 6 laporan menumpuk (umur 13..8 hari) — hanya 5 tertua tampil.
        $tertua = $this->laporanUmur(13, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Tertua Tiga Belas Hari']);
        $this->laporanUmur(12, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Dua Belas Hari']);
        $this->laporanUmur(11, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Sebelas Hari']);
        $this->laporanUmur(10, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Sepuluh Hari']);
        $this->laporanUmur(9, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Sembilan Hari']);
        $termudaMenumpuk = $this->laporanUmur(8, ['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk Delapan Hari']);
        $this->laporanUmur(1, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Baru Satu Hari']);

        $response = $this->get(route('admin.dashboard'))->assertOk();

        $response
            ->assertSee('Laporan Menumpuk (6)')
            ->assertSee('Menumpuk Tertua Tiga Belas Hari')
            ->assertSee('Menumpuk Sembilan Hari')
            ->assertSee('Menunggu 13 hari')
            ->assertSee('Menunggu 9 hari')
            ->assertSee('/admin/laporan?menumpuk=1', false);

        // Kartu menumpuk menampilkan MAKS. 5 tertua — bedakan dari
        // daftar utama "Laporan Masuk" di halaman yang sama (yang
        // menampilkan SEMUA 7 laporan) dengan menghitung kemunculan
        // judul. H16-r18: judul JUGA muncul 1x di JSON marker
        // mini-map (pin dihitung dari jangkar kecamatan/desa) — jadi
        // 5 tertua muncul 3x (kartu menumpuk + daftar utama + marker),
        // yang ke-6 (termuda di antara yang menumpuk) 2x (daftar
        // utama + marker), begitu pula laporan baru.
        $html = $response->getContent();
        $this->assertSame(3, substr_count($html, 'Menumpuk Tertua Tiga Belas Hari'));
        $this->assertSame(3, substr_count($html, 'Menumpuk Sembilan Hari'));
        $this->assertSame(2, substr_count($html, 'Menumpuk Delapan Hari'));
        $this->assertSame(2, substr_count($html, 'Laporan Baru Satu Hari'));
    }

    public function test_dashboard_tanpa_menumpuk_tidak_menampilkan_kartu(): void
    {
        $this->loginAdmin();
        $this->laporanUmur(1, ['status' => Report::STATUS_ADMIN]);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Laporan Menumpuk (');
    }

    public function test_filter_menumpuk_hanya_menampilkan_yang_menumpuk(): void
    {
        $this->loginAdmin();

        $this->laporanUmur(8, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Lama Menunggu']);
        $this->laporanUmur(2, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Baru Dua Hari']);

        $this->get(route('admin.reports.index', ['menumpuk' => 1]))
            ->assertOk()
            ->assertSee('Laporan Lama Menunggu')
            ->assertDontSee('Laporan Baru Dua Hari');

        // Tanpa filter, keduanya tampil.
        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee('Laporan Lama Menunggu')
            ->assertSee('Laporan Baru Dua Hari');
    }

    public function test_lencana_menumpuk_muncul_pada_baris_menumpuk_saja(): void
    {
        $this->loginAdmin();

        $this->laporanUmur(8, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Lama Menunggu']);
        $this->laporanUmur(2, ['status' => Report::STATUS_ADMIN, 'title' => 'Laporan Baru Dua Hari']);

        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee('MENUMPUK');
    }

    public function test_daftar_tanpa_menumpuk_tidak_menampilkan_lencana(): void
    {
        $this->loginAdmin();
        $this->laporanUmur(1, ['status' => Report::STATUS_ADMIN]);

        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertDontSee('MENUMPUK');
    }

    public function test_tamu_dialihkan_dari_filter_menumpuk(): void
    {
        $this->get(route('admin.reports.index', ['menumpuk' => 1]))
            ->assertRedirect(route('admin.login'));
    }
}
