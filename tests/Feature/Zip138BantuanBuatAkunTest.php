<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bantuan khusus buat akun (ZIP #138, dikoreksi ZIP #139): halaman
 * /bantuan/buat-akun berisi langkah daftar yang sebenarnya
 * (nama/email/WA, kata sandi min 12 campuran, captcha hitungan,
 * kode verifikasi 6 digit 10 menit), bisa dibuka tamu, dan ditaut
 * dari /daftar DAN /masuk — orang yang butuh bantuan di Masuk
 * adalah orang yang belum punya akun.
 */
class Zip138BantuanBuatAkunTest extends TestCase
{
    use RefreshDatabase;

    public function test_bantuan_buat_akun_bisa_dibuka_tamu(): void
    {
        $this->get('/bantuan/buat-akun')
            ->assertOk()
            ->assertSee('Cara Buat Akun')
            ->assertSee('Kembali ke Daftar');
    }

    public function test_bantuan_buat_akun_memuat_langkah_daftar_yang_benar(): void
    {
        $this->get('/bantuan/buat-akun')
            ->assertOk()
            // Langkah 1: isian form Daftar yang sebenarnya.
            ->assertSee('nama lengkap')
            ->assertSee('nomor WhatsApp')
            // Langkah 2: kata sandi min 12 campuran.
            ->assertSee('minimal 12 karakter')
            ->assertSee('huruf besar, huruf kecil, angka, dan simbol')
            // Langkah 3: captcha hitungan + Ganti Soal.
            ->assertSee('hitungan di gambar')
            ->assertSee('Ganti Soal')
            // Langkah 4: kode verifikasi 6 digit, 10 menit, 5 kali salah.
            ->assertSee('kode 6 digit')
            ->assertSee('10 menit')
            ->assertSee('5 kali salah')
            // Langkah 5: kode masuk kedua sesudah verifikasi.
            ->assertSee('kode masuk')
            // Kode tidak masuk + akun belum terverifikasi.
            ->assertSee('Kode tidak masuk?')
            ->assertSee('Spam')
            ->assertSee('Kirim Ulang Kode Verifikasi')
            ->assertSee('Akun belum terverifikasi?')
            ->assertSee('belum bisa masuk');
    }

    public function test_daftar_menaut_ke_bantuan_buat_akun(): void
    {
        $this->get('/daftar')
            ->assertOk()
            ->assertSee('Butuh panduan?', false)
            ->assertSee(route('bantuan.buat-akun'), false);
    }

    public function test_masuk_juga_menaut_ke_bantuan_buat_akun(): void
    {
        // ZIP #139 (koreksi user 11 Des 20:03 WIB): tautan Bantuan
        // di /masuk JUGA membuka halaman khusus buat akun, bukan
        // Bantuan umum lagi.
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('Butuh panduan?', false)
            ->assertSee(route('bantuan.buat-akun'), false)
            ->assertDontSee('href="'.route('bantuan.index').'"', false);
    }

    public function test_bantuan_umum_tetap_jalan(): void
    {
        $this->get('/bantuan')
            ->assertOk()
            ->assertSee('Cara Melapor')
            ->assertSee('Bantuan &amp; Tanya Jawab', false);
    }
}
