<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Beranda brief: hero foto background + statistik dari database + menu baru. */
class HomeTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    public function test_home_tampil_200_dengan_hero_dan_menu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')
            ->assertOk()
            // r15 (kembali ke referensi user, desain r12): headline
            // huruf BESAR "SUARA MASYARAKAT, LANGKAH NYATA UNTUK
            // PERUBAHAN." — "UNTUK" di dalam span accent (emas),
            // jadi dicek terpisah.
            ->assertSee('SUARA MASYARAKAT,')
            ->assertSee('LANGKAH NYATA')
            ->assertSee('UNTUK')
            ->assertSee('Peduli Lingkungan, Suarakan Perubahan.')
            // r16 (2026-12-05): teks script "Lampung Lebih Baik"
            // KEMBALI sebagai hiasan hero (aria-hidden, preview .tag)
            // — 'Lampung' tetap terlihat di halaman.
            ->assertSee('Lampung')
            ->assertSee('Generasi Muda')
            ->assertSee('Cari laporan...')
            // CTA hero persis preview (2026-12-05): "Lapor Masalah",
            // bukan "Sampaikan Aspirasi".
            ->assertSee('Lapor Masalah')
            ->assertSee('Jelajahi Permasalahan')
            // Menu utama lengkap (brief Bab 3).
            ->assertSee('Beranda')
            ->assertSee('Permasalahan')
            ->assertSee('Peta Infrastruktur')
            ->assertSee('Solusi')
            ->assertSee('Tentang Kami')
            ->assertSee('Keluar') // ZIP #104: beranda hanya untuk yang sudah masuk
            ->assertSee('Laporkan Masalah')
            // Statistik menampilkan HITUNGAN ASLI (H17-r13, keputusan
            // user 2026-12-08 15:20): keempat kartu tampil dengan
            // label aslinya — tanpa angka demo (248+/136+/140+),
            // tanpa tren persentase karangan, tanpa label "DATA DEMO"
            // di bar statistik.
            ->assertSee('Total Laporan')
            ->assertSee('Permasalahan Aktif')
            ->assertSee('Wilayah Terdampak')
            ->assertSee('Disetujui/Diteruskan')
            ->assertDontSee('DATA DEMO')
            ->assertDontSee('248+')
            ->assertDontSee('136+')
            ->assertDontSee('15+')
            ->assertDontSee('140+')
            ->assertDontSee('+12%')
            ->assertDontSee('+8%')
            ->assertDontSee('+5%')
            ->assertDontSee('+10%')
            ->assertDontSee('Data per')
            ->assertDontSee('Data simulasi');
    }

    public function test_home_menampilkan_hitungan_asli_yang_bertambah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H17-r13 (keputusan user 2026-12-08 15:20, "dibuat bertambah,
        // karna itu fitur"): angka beranda adalah hitungan asli
        // database — total 2 (1 selesai + 1 diteruskan di kecamatan
        // lain); teridentifikasi 1 (hanya diteruskan); wilayah 2;
        // ditindaklanjuti 2. Tanpa angka demo dan tanpa tren karangan.
        $this->createReport(['status' => 'selesai']);
        $this->createReport([
            'status' => 'diteruskan',
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
        ]);

        $response = $this->get('/')->assertOk();
        $stats = $response->viewData('stats');
        $this->assertSame(2, $stats['total']['nilai']);
        $this->assertSame(1, $stats['teridentifikasi']['nilai']);
        $this->assertSame(2, $stats['wilayah']['nilai']);
        $this->assertSame(2, $stats['ditindaklanjuti']['nilai']);
        $this->assertSame('+100%', $stats['total']['tren']); // ZIP #132: tren persen mingguan
        $response->assertSee('Total Laporan')
            ->assertSee('Permasalahan Aktif')
            ->assertSee('Wilayah Terdampak')
            ->assertSee('Disetujui/Diteruskan')
            ->assertDontSee('DATA DEMO')
            ->assertDontSee('248+')
            ->assertDontSee('136+')
            ->assertDontSee('15+')
            ->assertDontSee('140+')
            ->assertDontSee('+12%')
            ->assertDontSee('+8%')
            ->assertDontSee('+5%')
            ->assertDontSee('+10%')
            ->assertDontSee('Data per')
            ->assertDontSee('Data simulasi');
    }

    public function test_home_menampilkan_tiga_laporan_terbaru_tanpa_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Referensi homepage final (2026-12-04): beranda MENAMPILKAN 3
        // laporan terbaru (judul, kecamatan, tanggal, status) — test lama
        // "home tidak menampilkan daftar laporan" sudah tidak berlaku
        // dan diganti test ini. Yang tetap dilarang: data pelapor, kode
        // lacak, dan alamat detail.
        $this->createReport(['title' => 'Jalan Rusak Parah Sekali', 'status' => 'diteruskan']);
        $this->createReport([
            'title' => 'Jembatan Retak Di Desa',
            'status' => 'diteruskan',
            'reporter_name' => 'Nama Rahasia Pelapor',
            'reporter_wa' => '081299988877',
            'address_detail' => 'Alamat Rahasia RT 09',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Jalan Rusak Parah Sekali')
            ->assertSee('Jembatan Retak Di Desa')
            ->assertSee('Laporan Terverifikasi Terbaru')
            ->assertSee('Lihat Semua')
            ->assertDontSee('Nama Rahasia Pelapor')
            ->assertDontSee('081299988877')
            ->assertDontSee('Alamat Rahasia RT 09');
    }

    public function test_home_tidak_pernah_menampilkan_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'reporter_name' => 'Nama Rahasia Pelapor',
            'reporter_wa' => '081299988877',
            'address_detail' => 'Alamat Rahasia RT 09',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('Nama Rahasia Pelapor')
            ->assertDontSee('081299988877')
            ->assertDontSee('Alamat Rahasia RT 09');
    }

    public function test_home_tautan_lihat_laporan_menuju_daftar_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')->assertOk()->assertSee(route('reports.index'), false);
    }

    /** Perbaikan publik (2026-12-05): footer preview, strip darurat,
     * kotak cari Laporan Terbaru, dan seksi Cerita Warga. */
    public function test_home_memiliki_footer_strip_darurat_dan_cari_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Hunt 21 M9: kotak saring hanya tampil bila seksi
        // terverifikasi ada isinya — buat satu laporan diteruskan
        // berfoto dulu.
        $this->createReport(['status' => 'diteruskan']);
        $this->get('/')
            ->assertOk()
            ->assertSee('Tentang Kami')
            ->assertSee('Nomor Darurat')
            ->assertSee('Hak Cipta Dilindungi Undang-Undang')
            ->assertSee('Keadaan darurat?')
            ->assertSee('Polisi 110, Damkar 113, Ambulans 119, PLN 123, Darurat 112')
            ->assertSee('Saring laporan di bawah (kata utuh): judul, jenis masalah, atau desa')
            ->assertSee('Cerita Lampung Care');
    }

    /** Kartu Laporan Terbaru: "Dinas tujuan:", pelacak 6 tahap, WA.
     * Status 'diteruskan' = tahap 5 dari 6 ("Mendapatkan tindak
     * lanjut") — lihat Report::stageInfoForStatus(). */
    public function test_home_kartu_laporan_memiliki_instansi_progress_dan_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $institution = \App\Models\Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas PUPR',
        ]);
        $this->createReport([
            'title' => 'Jalan Rusak Parah Sekali',
            'status' => 'diteruskan',
            'institution_id' => $institution->id,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Jalan Rusak Parah Sekali')
            ->assertSee('Dinas tujuan:')
            ->assertSee('Dinas PUPR')
            ->assertSee('Tahap 5 dari 6')
            ->assertSee('Menunggu diteruskan ke instansi')
            ->assertSee('Bagikan ke WhatsApp')
            ->assertSee('wa.me/?text=', false);
    }

    /** Cerita Warga: empty state jujur bila 0 cerita terbit. */
    public function test_home_cerita_sukses_kosong_tampil_empty_state(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Belum ada cerita yang diterbitkan.');
    }

    /** Cerita Warga: cerita terbit tampil di beranda. */
    public function test_home_cerita_sukses_menampilkan_cerita_terbit(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        \App\Models\Story::create([
            'title' => 'Jembatan Kembali Kokoh',
            'body' => "Warga bergotong royong memperbaiki jembatan.\n\nKini anak-anak bisa menyeberang dengan aman.",
            'author_name' => 'Warga Way Bungur',
            'published_at' => now()->subDay(),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Jembatan Kembali Kokoh')
            ->assertSee('Warga Way Bungur')
            ->assertDontSee('Belum ada cerita yang diterbitkan.');
    }

    /** Cerita Warga: 2 kartu di beranda (permintaan user 8 Des 2026
     * malam, HomeController take(2) — dua cerita terbit terbaru),
     * bukan 1 dan bukan 3. Dua demo terbaru: "Berkilo-kilo Meter
     * Demi Satu Ruang Kelas" + "Jalan Pulang yang Makin Dalam
     * Lubangnya" (published_at paling baru di DemoStorySeeder). */
    public function test_home_cerita_sukses_menampilkan_dua_cerita_demo_terbaru(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->seed(\Database\Seeders\DemoStorySeeder::class);

        $this->get('/')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Berkilo-kilo Meter Demi Satu Ruang Kelas')
            ->assertSee('Jalan Pulang yang Makin Dalam Lubangnya')
            ->assertSee('DATA DEMO')
            ->assertDontSee('Menyeberang Jembatan Sebelum Matahari Terbit')
            ->assertDontSee('Belum ada cerita yang diterbitkan.');
    }
}
