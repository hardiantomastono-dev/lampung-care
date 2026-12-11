<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Halaman Tentang Kami (brief Bab 1 + Bab 10) — pengganti HowItWorksTest:
 * halaman Cara Kerja sudah tidak ada; /cara-kerja redirect ke /tentang.
 */
class AboutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
    }

    public function test_tentang_tampil_200_dengan_teks_preview(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Perbaikan publik (2026-12-05): teks Tentang dikembalikan
        // PERSIS preview (v-tentang) + tombol Lihat Bantuan. Konten
        // lama ("Platform Digital Inisiatif Siswa", Generasi Muda
        // Observe/Document/Advocate) dihapus karena tidak ada di preview.
        // Tugas 3 (2026-12-05): seksi Bantuan & Tanya Jawab PINDAH ke
        // halaman /bantuan sendiri — /tentang hanya menyisakan tombol
        // "Lihat Bantuan" yang menaut ke sana.
        $this->get('/tentang')
            ->assertOk()
            ->assertSee('Tentang Lampung Care')
            ->assertSee('Lampung Care adalah platform aspirasi warga Lampung')
            ->assertSee('Setiap laporan yang masuk akan dibaca dan diverifikasi')
            ->assertSee('Laporan yang bersifat darurat')
            ->assertSee('Lihat Bantuan')
            ->assertSee(route('bantuan.index'), false)
            ->assertDontSee('Bantuan & Tanya Jawab')
            ->assertDontSee('Platform Digital Inisiatif Siswa')
            ->assertDontSee('BUKAN website resmi pemerintah');
    }

    public function test_halaman_bantuan_tampil_200_dengan_faq_pindahan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tugas 3: isi #bantuan + #faqTanya yang dulu di /tentang kini
        // di /bantuan — dengan dua perbaikan (langkah Aspirasi usang,
        // FAQ akun). Hunt 21 M11: akun kini WAJIB (daftar +
        // verifikasi email + masuk berkode), bukan lagi opsional.
        $this->get('/bantuan')
            ->assertOk()
            ->assertSee('Bantuan & Tanya Jawab')
            ->assertSee('Cara Melapor')
            ->assertSee('Cara Melacak Laporan')
            ->assertSee('Riwayat laporan Anda')
            ->assertSee('Pertanyaan yang Sering Diajukan')
            ->assertSee('Ya, wajib. Seluruh website Lampung Care hanya bisa dibuka sesudah Anda daftar')
            ->assertDontSee('Membuat akun bersifat opsional')
            ->assertSee(route('riwayat.index'), false)
            ->assertDontSee('Tekan menu Aspirasi di bagian bawah layar');
    }

    public function test_halaman_darurat_tampil_200_dengan_nomor_lengkap(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tugas 3: panel nomor darurat yang dulu di beranda (:target)
        // kini halaman sendiri — 6 nasional + 7 lokal.
        // S-05: nomor BPBD lama (0725) 625097 diganti dua nomor HP
        // resmi + kartu Satgas Damkar BPBD dan BNPB (117) + RSUD KH
        // Ahmad Hanafiah: telepon utama/IGD (0725) 625326, narahubung
        // 0822-7978-8250, layanan pengaduan 0821-8461-4700 (dari
        // screenshot resmi user 2026-12-07); PDAM (0725) 625399
        // terverifikasi resmi (sama dengan yang tampil).
        $this->get('/darurat')
            ->assertOk()
            ->assertSee('Nomor Darurat')
            ->assertSee('tel:112', false)
            ->assertSee('tel:110', false)
            ->assertSee('tel:113', false)
            ->assertSee('tel:119', false)
            ->assertSee('tel:123', false)
            ->assertSee('tel:117', false)
            ->assertSee('Call Center Kebencanaan Nasional (BNPB)')
            ->assertSee('tel:081273712746', false)
            ->assertSee('0812-7371-2746')
            ->assertSee('tel:082196616840', false)
            ->assertSee('0821-9661-6840')
            ->assertSee('BPBD Lampung Timur')
            ->assertDontSee('tel:0725625097', false)
            ->assertDontSee('(0725) 625097')
            ->assertSee('tel:0725625399', false)
            ->assertSee('tel:081367777112', false)
            ->assertSee('0813-6777-7112')
            ->assertSee('Satgas Damkar BPBD Lampung Timur')
            ->assertSee('RSUD KH Ahmad Hanafiah (RSUD Sukadana)')
            ->assertSee('tel:0725625326', false)
            ->assertSee('(0725) 625326')
            ->assertSee('tel:082279788250', false)
            ->assertSee('0822-7978-8250')
            ->assertSee('tel:082184614700', false)
            ->assertSee('0821-8461-4700')
            ->assertSee('Layanan Pengaduan')
            ->assertDontSee('Nomor menyusul');
    }

    public function test_beranda_hanya_strip_darurat_panel_pindah_ke_darurat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tugas 3: beranda menyisakan strip; panel #darurat-nomor
        // tidak lagi di sana (tidak ada duplikasi nomor darurat).
        $this->get('/')
            ->assertOk()
            ->assertSee('Keadaan darurat?')
            ->assertSee(route('darurat.index'), false)
            ->assertDontSee('id="darurat-nomor"', false);
    }

    public function test_url_lama_cara_kerja_redirect_ke_tentang(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/cara-kerja')->assertRedirect('/tentang');
        $this->assertSame(301, $this->get('/cara-kerja')->getStatusCode());
    }

    public function test_route_name_how_it_works_tetap_mengarah_ke_cara_kerja(): void
    {
        // Nama route dipertahankan pada redirect demi tautan/bookmark lama.
        $this->assertSame('/cara-kerja', parse_url(route('how-it-works'), PHP_URL_PATH));
        $this->assertSame('/permasalahan', parse_url(route('reports.index'), PHP_URL_PATH));
    }

    public function test_halaman_solusi_dihapus_404(): void
    {
        // Halaman /solusi DIHAPUS (A31, 2026-12-06): isinya (3 langkah
        // Amati–Dokumentasikan–Suarakan) kini di seksi "Generasi Muda"
        // beranda, bukan halaman sendiri.
        $this->get('/solusi')->assertNotFound();
    }

    public function test_halaman_peta_dihapus_404(): void
    {
        // Halaman /peta DIHAPUS (A31, 2026-12-06): peta + legenda kini
        // tinggal di beranda; endpoint /api/peta/markers tetap ada.
        $this->get('/peta')->assertNotFound();
    }
}
