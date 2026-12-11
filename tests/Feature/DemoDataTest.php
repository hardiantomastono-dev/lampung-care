<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoReportSeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_seeder_membuat_delapan_laporan_demo(): void
    {
        $this->seed(DemoReportSeeder::class);

        $this->assertSame(8, Report::where('is_demo', true)->count());
        $this->assertSame(8, Report::where('tracking_code', 'like', 'LC-DEMO%')->count());
        // Status bervariasi (8 demo, sesuai brief §7 + 4 tambahan
        // 2026-12-05): 2 selesai, 2 diteruskan, 2 diperiksa_ai,
        // 2 baru_masuk.
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'selesai')->count());
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'diteruskan')->count());
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'diperiksa_ai')->count());
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'baru_masuk')->count());
        // Semua punya foto.
        $this->assertSame(0, Report::where('is_demo', true)->whereNull('photo_path')->count());
    }

    public function test_seeder_idempotent_jalan_dua_kali_tetap_delapan(): void
    {
        $this->seed(DemoReportSeeder::class);
        $this->seed(DemoReportSeeder::class);

        $this->assertSame(8, Report::where('is_demo', true)->count());
    }

    public function test_daftar_menampilkan_demo_dengan_label_tanpa_statistik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Redesign r4: demo + statistik pindah dari beranda ke /permasalahan.
        // ZIP #34: controller daftar TIDAK lagi mengirim 'stats' —
        // statistik hidup di beranda. Yang dijaga: label DATA DEMO +
        // 8 laporan demo tampil + komposisi status di database.
        $this->seed(DemoReportSeeder::class);

        $response = $this->get('/permasalahan')->assertOk();
        $response->assertSee('Jembatan Gantung Membutuhkan Perbaikan');
        $response->assertSee('DATA DEMO');

        $this->assertArrayNotHasKey('stats', $response->viewData());
        $this->assertSame(8, $response->viewData('reports')->count());
        $this->assertSame(8, Report::where('is_demo', true)->count());
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'selesai')->count());
        $this->assertSame(2, Report::where('is_demo', true)->where('status', 'diteruskan')->count());
    }

    public function test_peta_menampilkan_delapan_marker_demo(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 4 laporan demo tambahan (2026-12-05) supaya pin peta
        // berjumlah 8 seperti preview — endpoint marker tidak
        // menyaring laporan demo (tanpa filter, limit 500).
        // A48 (ZIP #34): markerPublik() TANPA 'kode' (kode lacak
        // tidak boleh bocor lewat peta) — marker diidentifikasi
        // lewat 'judul' + 'id', dan ketiadaan 'kode' dijaga.
        $this->seed(DemoReportSeeder::class);

        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');

        $this->assertCount(8, $markers);
        $this->assertSame(8, collect($markers)->where('is_demo', true)->count());
        $this->assertArrayNotHasKey('kode', $markers[0]);
        $juduls = collect($markers)->pluck('judul')->all();
        // Judul laporan demo yang sudah disetujui tetap tampil.
        foreach (['Puskesmas Pembantu Rusak', 'Pohon Tumbang Menutup Jalan'] as $judul) {
            $this->assertContains($judul, $juduls);
        }
        // H10-10(a): judul laporan demo yang BELUM disetujui
        // (baru_masuk / diperiksa_ai) diganti teks pengganti.
        $this->assertContains(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $juduls);
        foreach (['Air Sumur Keruh dan Berbau', 'Lampu Jalan Mati Berbulan-bulan'] as $judul) {
            $this->assertNotContains($judul, $juduls);
        }
    }

    public function test_daftar_tidak_menampilkan_data_pelapor_demo(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->seed(DemoReportSeeder::class);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('Demo Warga 1')
            ->assertDontSee('081200000001');
    }

    public function test_label_publik_tanpa_kata_ai_status_internal_tetap(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Label tampilan publik untuk status internal 'diperiksa_ai'
        // adalah 'Menunggu Verifikasi' — tanpa kata "AI" (brief desain:
        // tracking "tanpa kata 'AI' di tampilan"). Status internal dan
        // label admin TIDAK berubah.
        $this->assertSame('Menunggu Verifikasi', Report::publicStatusLabels()[Report::STATUS_AI]);
        $this->assertSame('diperiksa_ai', Report::STATUS_AI);
        $this->assertSame('Diperiksa (Analisis)', Report::statusLabels()[Report::STATUS_AI]);
        foreach (Report::publicStatusLabels() as $label) {
            // Kata utuh "AI" (bukan substring seperti pada 'Selesai').
            $this->assertDoesNotMatchRegularExpression('/\bAI\b/i', $label);
        }

        $this->seed(DemoReportSeeder::class);

        // LC-DEMO0003 berstatus diperiksa_ai: badge + riwayat lacaknya
        // harus menampilkan label publik, bukan 'Diperiksa AI'.
        $this->get('/lacak/LC-DEMO0003')->assertOk()
            ->assertSee('Menunggu Verifikasi')
            ->assertDontSee('Diperiksa AI');
        // Daftar permasalahan (badge + opsi dropdown filter) juga.
        $this->get('/permasalahan')->assertOk()
            ->assertSee('Menunggu Verifikasi')
            ->assertDontSee('Diperiksa AI');
        // Marker peta (JSON) juga memakai label publik.
        $this->getJson('/api/peta/markers')->assertOk()
            ->assertDontSee('Diperiksa AI');
    }

    public function test_demo_clear_menghapus_demo_tapi_bukan_laporan_asli(): void
    {
        $this->seed(DemoReportSeeder::class);
        $this->createReport(['title' => 'Laporan Asli Warga', 'is_demo' => false]);

        $this->assertSame(0, Artisan::call('demo:clear'));

        $this->assertSame(0, Report::where('is_demo', true)->count());
        $this->assertSame(1, Report::where('is_demo', false)->count());
        $this->assertSame('Laporan Asli Warga', Report::first()->title);
    }

    public function test_demo_clear_tanpa_demo_tetap_sukses(): void
    {
        $this->assertSame(0, Artisan::call('demo:clear'));
    }
}
