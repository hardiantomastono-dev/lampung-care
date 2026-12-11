<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Daftar laporan publik — pindahan dari HomeTest (redesign r4):
 * daftar, filter, pencarian, dan statistik sekarang hidup di /permasalahan.
 */
class ReportsIndexTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    public function test_daftar_kosong_tampil_200_dan_pesan_belum_ada_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/permasalahan')->assertOk()->assertSee('Belum ada laporan.');
    }

    public function test_url_lama_laporan_redirect_ke_permasalahan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Kompatibilitas URL lama: /laporan 301 ke /permasalahan.
        $this->get('/laporan')->assertRedirect('/permasalahan');
        $this->assertSame(301, $this->get('/laporan')->getStatusCode());
    }

    public function test_daftar_menampilkan_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H10-10(a): judul laporan baru_masuk disembunyikan di publik —
        // fixture daftar memakai laporan yang sudah disetujui
        // (diteruskan — opsi 1, 2026-12-07: menunggu_admin ikut
        // tersembunyi) supaya judulnya memang tampil.
        $report = $this->createReport(['title' => 'Jalan Rusak Parah Sekali', 'status' => 'diteruskan']);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Jalan Rusak Parah Sekali')
            ->assertSee($this->category->name)
            ->assertSee($this->district->name)
            // DIUBAH (B9, 2026-12-06): judul kartu kini menaut ke halaman
            // Detail Permasalahan (/permasalahan/{public_id}) — slug
            // publiknya public_id, BUKAN kode lacak (kode lacak itu
            // rahasia, hanya pelapor yang tahu). Yang tetap dijaga:
            // data pelapor (nama/WA/alamat) TIDAK PERNAH tampil di
            // daftar publik, dan halaman detail juga tidak
            // menampilkannya.
            ->assertSee('/permasalahan/'.$report->public_id, false)
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee('RT 03 RW 01')
            ->assertDontSee('Belum ada laporan.');
    }

    public function test_daftar_menampilkan_laporan_demo_dengan_label(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Keputusan user (redesign r2): laporan demo TAMPIL di daftar publik
        // dengan label "DATA DEMO" yang jelas, supaya halaman kelihatan hidup.
        $this->createReport(['title' => 'Laporan Demo Tampil', 'is_demo' => true, 'status' => 'diteruskan']);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Laporan Demo Tampil')
            ->assertSee('DATA DEMO')
            ->assertDontSee('Belum ada laporan.');
    }

    public function test_daftar_menampilkan_laporan_tanpa_data_statistik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Statistik TIDAK lagi dikirim controller daftar (ZIP #34):
        // angka statistik hidup di beranda (HomeController), bukan di
        // /permasalahan. Yang dijaga di sini: laporan tampil + tidak
        // ada key 'stats' di data view.
        $this->createReport(['title' => 'Laporan Selesai Satu', 'status' => 'selesai']);
        $this->createReport(['title' => 'Laporan Diteruskan Satu', 'status' => 'diteruskan']);

        $response = $this->get('/permasalahan')->assertOk();
        $this->assertSame(2, $response->viewData('reports')->count());
        $this->assertArrayNotHasKey('stats', $response->viewData());
        $response->assertSee('Laporan Selesai Satu')
            ->assertSee('Laporan Diteruskan Satu')
            // Strip statistik di halaman ini DIHAPUS (preview tidak
            // memilikinya) — angkanya tidak lagi ditampilkan di sini.
            ->assertDontSee('Laporan masuk');
    }

    public function test_daftar_laporan_diteruskan_memakai_badge_proses(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // S-02: laporan "diteruskan" dirender dengan pil badge--proses
        // (kuning, sama dengan pin peta #eab308) di daftar /permasalahan.
        $this->createReport(['title' => 'Laporan Diteruskan Badge', 'status' => 'diteruskan']);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Laporan Diteruskan Badge')
            ->assertSee('badge--proses', false)
            ->assertSee('Diteruskan');
    }

    public function test_daftar_filter_kategori(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Laporan Kategori Satu', 'category_id' => $this->category->id, 'status' => 'diteruskan']);
        $this->createReport(['title' => 'Laporan Kategori Dua', 'category_id' => $this->otherCategory->id, 'status' => 'diteruskan']);

        $this->get('/permasalahan?category_id='.$this->category->id)
            ->assertOk()
            ->assertSee('Laporan Kategori Satu')
            ->assertDontSee('Laporan Kategori Dua');
    }

    public function test_daftar_filter_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Laporan Kecamatan Satu', 'district_id' => $this->district->id, 'village_id' => $this->village->id, 'status' => 'diteruskan']);
        $this->createReport(['title' => 'Laporan Kecamatan Dua', 'district_id' => $this->otherDistrict->id, 'village_id' => $this->otherVillage->id, 'status' => 'diteruskan']);

        $this->get('/permasalahan?district_id='.$this->district->id)
            ->assertOk()
            ->assertSee('Laporan Kecamatan Satu')
            ->assertDontSee('Laporan Kecamatan Dua');
    }

    public function test_daftar_filter_status(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Laporan Baru Masuk', 'status' => 'baru_masuk']);
        $this->createReport(['title' => 'Laporan Sudah Selesai', 'status' => 'selesai']);

        $this->get('/permasalahan?status=selesai')
            ->assertOk()
            ->assertSee('Laporan Sudah Selesai')
            ->assertDontSee('Laporan Baru Masuk');
    }

    public function test_daftar_filter_status_ditolak_diabaikan_bukan_daftar_kosong(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Laporan Masih Berproses', 'status' => 'diteruskan']);
        $this->createReport(['title' => 'Laporan Ditolak Rahasia', 'status' => 'ditolak']);

        // ?status=ditolak diperlakukan sebagai tanpa filter status:
        // laporan berproses tetap tampil, laporan ditolak tetap
        // tidak tampil, dan bukan daftar kosong yang menyesatkan.
        $this->get('/permasalahan?status=ditolak')
            ->assertOk()
            ->assertSee('Laporan Masih Berproses')
            ->assertDontSee('Laporan Ditolak Rahasia')
            ->assertDontSee('Belum ada laporan.');
    }

    public function test_daftar_cari_q_ketemu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Jembatan Ambruk di Sungai', 'description' => 'Jembatan penghubung desa ambruk setelah banjir.', 'status' => 'diteruskan']);
        $this->createReport(['title' => 'Lampu Jalan Mati Total', 'status' => 'diteruskan']);

        $this->get('/permasalahan?q='.urlencode('Jembatan Ambruk'))
            ->assertOk()
            ->assertSee('Jembatan Ambruk di Sungai')
            ->assertDontSee('Lampu Jalan Mati Total');
    }

    public function test_daftar_cari_q_di_deskripsi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H10-01: deskripsi laporan baru_masuk TIDAK dicocokkan
        // pencarian — fixture memakai laporan disetujui supaya
        // pencarian deskripsi memang jalan.
        $this->createReport(['description' => 'Air sumur warga berubah warna menjadi keruh kecoklatan.', 'status' => 'diteruskan']);

        $this->get('/permasalahan?q='.urlencode('keruh kecoklatan'))->assertOk()->assertSee('Jalan rusak parah');
    }

    public function test_daftar_cari_q_tidak_ketemu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali']);

        $this->get('/permasalahan?q='.urlencode('zzzz-tidak-ada-zzzz'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.')
            ->assertDontSee('Jalan Rusak Parah Sekali');
    }

    public function test_daftar_paginasi_12_per_halaman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 1; $i <= 13; $i++) {
            $this->createReport(['title' => "Laporan Paginasi {$i}", 'status' => 'diteruskan']);
        }

        $page1 = $this->get('/permasalahan')->assertOk();
        $this->assertCount(12, $page1->viewData('reports'));

        $page2 = $this->get('/permasalahan?page=2')->assertOk();
        $this->assertCount(1, $page2->viewData('reports'));
        $page2->assertSee('Laporan Paginasi 1');
    }

    public function test_daftar_filter_tidak_valid_diabaikan_tampil_semua(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Perbaikan hunt: filter GET yang tidak valid tidak boleh 302/422.
        // ID yang tidak dikenal DIABAIKAN (Report::filterId) — bukan
        // daftar kosong: filter yang tidak cocok dengan data apa pun
        // menampilkan semua laporan.
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali', 'status' => 'diteruskan']);

        $this->get('/permasalahan?category_id=99999')->assertOk()->assertSee('Jalan Rusak Parah Sekali')->assertDontSee('Belum ada laporan.');
        $this->get('/permasalahan?district_id=99999')->assertOk()->assertSee('Jalan Rusak Parah Sekali')->assertDontSee('Belum ada laporan.');
        // Status di luar enum diabaikan (tampilkan semua), bukan error.
        $this->get('/permasalahan?status=ngawur')->assertOk()->assertSee('Jalan Rusak Parah Sekali');
        $this->get('/permasalahan?category_id=abc')->assertOk()->assertSee('Jalan Rusak Parah Sekali');
    }

    public function test_daftar_cari_tanda_persen_tidak_mengembalikan_semua(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Perbaikan hunt: wildcard LIKE di-escape — q='%' bersifat literal.
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali']);
        $this->createReport(['title' => 'Lampu Jalan Mati Total']);

        $this->get('/permasalahan?q='.urlencode('%'))->assertOk()->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');
        $this->get('/permasalahan?q='.urlencode('_'))->assertOk()->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');
    }

    public function test_daftar_cari_q_lebih_dari_100_karakter_tetap_200(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali']);

        $this->get('/permasalahan?q='.str_repeat('a', 101))->assertOk();
    }

    public function test_daftar_tidak_pernah_menampilkan_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'reporter_name' => 'Nama Rahasia Pelapor',
            'reporter_wa' => '081299988877',
            'address_detail' => 'Alamat Rahasia RT 09',
        ]);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('Nama Rahasia Pelapor')
            ->assertDontSee('081299988877')
            ->assertDontSee('Alamat Rahasia RT 09');
    }

    /** Perbaikan publik (2026-12-05): kartu daftar menampilkan
     * "Dinas tujuan:", pelacak 6 tahap, dan tombol WA (persis preview). */
    public function test_daftar_kartu_memiliki_instansi_progress_dan_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $institution = \App\Models\Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas PUPR',
        ]);
        $this->createReport([
            'title' => 'Jalan Rusak Parah Sekali',
            'status' => 'diperiksa_ai',
            'institution_id' => $institution->id,
        ]);

        $this->get('/permasalahan')
            ->assertOk()
            // H10-10(a): laporan diperiksa_ai judulnya disembunyikan —
            // kartu menampilkan teks pengganti, bukan judul aslinya
            // (tahap 2 + instansi + WA tetap tampil seperti dulu).
            ->assertSee(\App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('Jalan Rusak Parah Sekali')
            ->assertSee('Dinas tujuan:')
            // H20-M11: sebelum diteruskan, dinas tujuan belum
            // ditampilkan ke publik (label netral).
            ->assertSee('Ditentukan sesudah verifikasi')
            ->assertSee('Tahap 2 dari 6')
            ->assertSee('Menunggu verifikasi')
            ->assertSee('Bagikan ke WhatsApp')
            ->assertSee('wa.me/?text=', false);
    }
}
