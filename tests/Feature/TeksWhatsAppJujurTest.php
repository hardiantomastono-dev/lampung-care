<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #79 — perbaikan teks (temuan ZIP #78): dua kalimat LAMA
 * mengklaim nomor WA "dipakai untuk mengirim notifikasi status
 * laporan" — SALAH, karena WA gateway hanya OTP dan TIDAK ADA
 * notifikasi WA ke pelapor. Hunt 21 M7/M13 memperbarui kalimat
 * jujurnya: laporan akun tampil di Riwayat Saya, nomor WA jadi
 * kunci verifikasi laporan LAMA, dan admin pemeriksa DAPAT
 * menghubungi pelapor via WhatsApp untuk tindak lanjut (kontak
 * manual admin — BUKAN notifikasi otomatis sistem). Tes ini
 * mengunci supaya klaim notifikasi itu tidak kembali.
 */
class TeksWhatsAppJujurTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
    }

    public function test_bantuan_tidak_lagi_mengklaim_notifikasi_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/bantuan')
            ->assertOk()
            ->assertDontSee('mengirim notifikasi status laporan')
            ->assertDontSee('notifikasi status laporan via WhatsApp')
            ->assertDontSee('notifikasi')
            ->assertSee('dipakai admin pemeriksa untuk tindak lanjut dan sebagai kunci verifikasi laporan lama');
    }

    public function test_form_lapor_tidak_lagi_mengklaim_notifikasi_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/lapor')
            ->assertOk()
            ->assertDontSee('notifikasi status laporan via WhatsApp')
            ->assertDontSee('mengirim notifikasi status laporan')
            ->assertDontSee('notifikasi')
            ->assertSee('Nomor terenkripsi, tidak tampil ke publik')
            ->assertSee('hanya untuk tindak lanjut laporan.');
    }
}
