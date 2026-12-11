<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Item 12 (S-03): tautan bagikan WhatsApp (wa.me/?text=...) yang
 * sudah tersebar mengarah ke halaman detail publik laporan. Bila
 * laporan itu DITOLAK, halaman detail publik sebelumnya 404
 * sehingga tautan yang sudah dibagikan rusak. Perilaku baru: BUKAN
 * 404 — halaman ramah (200) yang menjelaskan laporan ditolak /
 * tidak dapat ditampilkan, TANPA membocorkan isi laporan apa pun.
 * Laporan baru_masuk / diperiksa_ai tetap menampilkan placeholder
 * "Menunggu verifikasi." seperti sebelumnya.
 * /lacak (butuh kode lacak rahasia — jalur pemilik) TIDAK berubah:
 * pemilik tetap bisa melihat status penolakan laporannya sendiri.
 */
class LaporanDitolakTautanPublikTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    private function buatLaporanDitolak(): Report
    {
        return $this->createReport([
            'title' => 'JUDUL-DITOLAK-RAHASIA-12345',
            'description' => 'DESKRIPSI-DITOLAK-RAHASIA-12345',
            'status' => Report::STATUS_TOLAK,
            'photo_path' => 'reports/foto-ditolak-rahasia.jpg',
            'reporter_name' => 'NamaPelaporRahasia-12345',
            'reporter_wa' => '081299887766',
            'kronologi' => 'KRONOLOGI-DITOLAK-RAHASIA-12345',
            'dampak' => 'DAMPAK-DITOLAK-RAHASIA-12345',
            'aspirasi' => 'ASPIRASI-DITOLAK-RAHASIA-12345',
        ]);
    }

    public function test_detail_publik_laporan_ditolak_200_ramah_tanpa_bocor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->buatLaporanDitolak();

        $this->get('/permasalahan/'.$ditolak->public_id)
            ->assertOk()
            ->assertSee('Laporan Tidak Dapat Ditampilkan')
            ->assertSee('sudah ditolak')
            ->assertSee('tidak dapat ditampilkan')
            // TIDAK BOLEH bocor: judul, deskripsi, foto, narasi,
            // nama pelapor, nomor WA (bentuk apa pun), kode lacak.
            ->assertDontSee('JUDUL-DITOLAK-RAHASIA-12345')
            ->assertDontSee('DESKRIPSI-DITOLAK-RAHASIA-12345')
            ->assertDontSee('KRONOLOGI-DITOLAK-RAHASIA-12345')
            ->assertDontSee('DAMPAK-DITOLAK-RAHASIA-12345')
            ->assertDontSee('ASPIRASI-DITOLAK-RAHASIA-12345')
            ->assertDontSee('foto-ditolak-rahasia.jpg')
            ->assertDontSee('NamaPelaporRahasia-12345')
            ->assertDontSee('081299887766')
            ->assertDontSee('6281299887766')
            ->assertDontSee('wa.me/6281299887766')
            ->assertDontSee($ditolak->tracking_code)
            // Tidak ada tombol bagikan / dukung untuk laporan ditolak.
            ->assertDontSee('Bagikan ke WhatsApp')
            ->assertDontSee('Dukung Aspirasi');
    }

    public function test_detail_publik_laporan_ditolak_tidak_muncul_di_daftar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->buatLaporanDitolak();

        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('JUDUL-DITOLAK-RAHASIA-12345')
            ->assertDontSee('DESKRIPSI-DITOLAK-RAHASIA-12345');
    }

    public function test_detail_publik_laporan_baru_masuk_tetap_placeholder(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->createReport([
            'title' => 'JUDUL-BARU-TERSEMBUNYI-12345',
            'description' => 'DESKRIPSI-BARU-TERSEMBUNYI-12345',
            'status' => Report::STATUS_BARU,
        ]);

        $this->get('/permasalahan/'.$baru->public_id)
            ->assertOk()
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('JUDUL-BARU-TERSEMBUNYI-12345')
            ->assertDontSee('DESKRIPSI-BARU-TERSEMBUNYI-12345');
    }

    public function test_lacak_laporan_ditolak_tetap_bisa_dilihat_pemilik_kode(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // /lacak butuh kode lacak rahasia (hanya pemilik yang tahu)
        // — jalur ini memang untuk pemilik, jadi status penolakan
        // tetap tampil di sini; yang diubah hanya tautan publik.
        $ditolak = $this->buatLaporanDitolak();

        $this->get('/lacak/'.$ditolak->tracking_code)
            ->assertOk()
            ->assertSee('Ditolak')
            ->assertSee('Laporan ini ditolak setelah diperiksa');
    }

    public function test_detail_publik_tidak_ada_tetap_404(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // public_id yang tidak ada di DB tetap 404 — hanya laporan
        // ditolak yang berubah jadi halaman ramah 200.
        $this->get('/permasalahan/ZZZZZZZZZZZZZZZZ')->assertNotFound();
    }
}
