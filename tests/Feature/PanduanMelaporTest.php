<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Panduan cara melapor bergambar (ZIP #78): seksi #cara-melapor di
 * /bantuan (4 langkah sesuai alur nyata aplikasi, ilustrasi SVG
 * inline, tanpa janji balasan WA / waktu selesai) + tautan dari
 * form Lapor. Tamu bisa membuka /bantuan tanpa login.
 */
class PanduanMelaporTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
    }

    public function test_panduan_tampil_di_bantuan_untuk_tamu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/bantuan')
            ->assertOk()
            ->assertSee('id="cara-melapor"', false)
            ->assertSee('Cara Melapor')
            ->assertSee('Isi form Lapor')
            ->assertSee('Simpan kode lacak')
            ->assertSee('Cek status di Lacak atau Riwayat Saya')
            ->assertSee('Tunggu diteruskan ke instansi');
    }

    public function test_panduan_menyebut_langkah_kunci_dan_status(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/bantuan')
            ->assertOk()
            // Langkah 1: isi form yang sebenarnya (nama opsional, WA wajib, foto wajib).
            ->assertSee('nama boleh dikosongkan')
            ->assertSee('nomor WhatsApp wajib')
            ->assertSee('foto bukti')
            // Langkah 2: kode lacak + kode QR di banner sukses.
            ->assertSee('kode lacak')
            ->assertSee('Kode QR')
            ->assertSee('LC-AB12CD34')
            // Langkah 3: Lacak (kode saja) dan Riwayat Saya (kode + WA).
            ->assertSee('Riwayat Saya')
            // Langkah 4: 6 tahap status yang sama dengan halaman Lacak.
            ->assertSee('Laporan diterima')
            ->assertSee('Menunggu verifikasi')
            ->assertSee('Disetujui admin untuk diteruskan')
            ->assertSee('Menunggu diteruskan ke instansi')
            ->assertSee('Selesai')
            ->assertSee('Ditolak')
            // Ilustrasi SVG inline, tanpa gambar eksternal.
            ->assertSee('panduan-illus', false)
            ->assertSee('<svg', false);
    }

    public function test_panduan_tidak_menjanjikan_balasan_wa_atau_waktu_selesai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // WA gateway hanya OTP — tidak ada notifikasi WA ke pelapor;
        // panduan jujur menyebut tidak ada janji waktu selesai.
        $this->get('/bantuan')
            ->assertOk()
            ->assertSee('Tidak ada janji waktu selesai')
            ->assertDontSee('notifikasi status laporan via WhatsApp');
    }

    public function test_lapor_menaut_ke_panduan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/lapor')
            ->assertOk()
            ->assertSee('Lihat panduan cara melapor')
            ->assertSee(route('bantuan.index').'#cara-melapor', false);
    }
}
