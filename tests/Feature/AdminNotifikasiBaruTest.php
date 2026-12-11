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
 * ZIP #68 (Item 1): notifikasi laporan baru tanpa websocket —
 * endpoint GET /admin/notifikasi-baru, badge sidebar yang selalu
 * dirender, chip data asli di dasbor, dan wadah toast + URL polling.
 *
 * JS polling-nya TIDAK bisa dites di phpunit (tidak ada browser di
 * sini) — yang dikunci tes adalah sisi server + markup yang dipakai
 * JS: endpoint, badge, chip, toast, dan URL polling.
 */
class AdminNotifikasiBaruTest extends TestCase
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

    public function test_tamu_dialihkan_ke_login_admin(): void
    {
        $this->get('/admin/notifikasi-baru')->assertRedirect('/admin/login');
        // Permintaan JSON dari tamu dijawab 401 oleh middleware auth
        // (perilaku bawaan Laravel), bukan redirect.
        $this->getJson('/admin/notifikasi-baru')->assertUnauthorized();
    }

    public function test_admin_mendapat_json_count_dan_terbaru_tanpa_data_pelapor(): void
    {
        $baru1 = $this->createReport(['status' => 'baru_masuk', 'title' => 'Jalan rusak di desa kami']);
        $baru2 = $this->createReport(['status' => 'baru_masuk', 'title' => 'Saluran air mampet total']);
        $this->createReport(['status' => 'menunggu_admin', 'title' => 'Sudah diperiksa AI']);

        $this->loginAdmin();

        $response = $this->getJson('/admin/notifikasi-baru')->assertOk();
        $data = $response->json();

        // ZIP #96: hitungan = ANTREAN (baru_masuk + diperiksa_ai +
        // menunggu_admin) — laporan menunggu_admin ikut terhitung
        // dan ikut daftar terbaru, supaya tanda tidak hilang
        // ditelan proses Agen AI.
        $this->assertSame(3, $data['antrean']);
        $this->assertCount(3, $data['terbaru']);
        // Terbaru dulu (laporan menunggu_admin dibuat paling akhir).
        $this->assertSame('Sudah diperiksa AI', $data['terbaru'][0]['judul']);
        $this->assertSame($baru2->public_id, $data['terbaru'][1]['public_id']);
        $this->assertSame('Saluran air mampet total', $data['terbaru'][1]['judul']);
        $this->assertArrayHasKey('dibuat', $data['terbaru'][1]);
        $this->assertSame($baru1->public_id, $data['terbaru'][2]['public_id']);
        // TIDAK ada data pelapor di respons (nama/WA tidak bocor).
        $this->assertStringNotContainsString('Budi Santoso', $response->getContent());
        $this->assertStringNotContainsString('081234567890', $response->getContent());
        $this->assertStringNotContainsString('reporter', $response->getContent());
    }

    public function test_count_naik_sesudah_laporan_baru_masuk_dan_terbaru_dibatasi_tiga(): void
    {
        $this->loginAdmin();

        $this->getJson('/admin/notifikasi-baru')->assertOk()->assertJsonPath('antrean', 0);

        for ($i = 1; $i <= 4; $i++) {
            $this->createReport(['status' => 'baru_masuk', 'title' => 'Laporan baru nomor '.$i]);
        }

        $data = $this->getJson('/admin/notifikasi-baru')->assertOk()->json();
        $this->assertSame(4, $data['antrean']);
        $this->assertCount(3, $data['terbaru']);
        $this->assertSame('Laporan baru nomor 4', $data['terbaru'][0]['judul']);
    }

    public function test_dasbor_memuat_badge_chip_dan_toast_dengan_url_polling(): void
    {
        $this->createReport(['status' => 'baru_masuk', 'title' => 'Jalan rusak di desa kami']);
        $this->loginAdmin();

        $this->get('/admin')
            ->assertOk()
            // Badge SELALU dirender (id + data-count dengan angka).
            ->assertSee('id="lc-nav-badge"', false)
            ->assertSee('data-count="1"', false)
            // Chip data asli (bukan DATA DEMO hero).
            ->assertSee('id="lc-baru-chip"', false)
            ->assertSee('1 laporan menunggu pemeriksaan')
            ->assertSee('Lihat antrean')
            // Wadah toast + URL polling lewat atribut data (route()
            // menghasilkan URL absolut, jadi yang dikunci adalah
            // atributnya + path-nya).
            ->assertSee('id="lc-notif-toast"', false)
            ->assertSee('data-poll-url=', false)
            ->assertSee('/admin/notifikasi-baru', false);
    }

    public function test_dasbor_tanpa_laporan_baru_badge_tersembunyi_dan_chip_tenang(): void
    {
        $this->loginAdmin();

        $this->get('/admin')
            ->assertOk()
            // Badge tetap dirender, tapi hidden (data-count 0).
            ->assertSee('id="lc-nav-badge"', false)
            ->assertSee('data-count="0"', false)
            ->assertSee('Tidak ada laporan yang menunggu pemeriksaan.')
            ->assertDontSee('laporan menunggu pemeriksaan</strong>', false);
    }

    public function test_badge_muncul_di_halaman_admin_lain_lewat_composer(): void
    {
        // Halaman Pengaturan: controller-nya melempar badgeBaru sendiri.
        // Halaman detail laporan juga. Yang diuji di sini adalah halaman
        // yang controller-nya TIDAK melempar badgeBaru — composer
        // AppServiceProvider yang mengisinya (ZIP #68).
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('id="lc-nav-badge"', false)
            ->assertSee('data-count="1"', false);
    }
}
