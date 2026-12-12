<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #139 (koreksi user 11 Des 2026 20:03 WIB): tautan "Butuh
 * panduan? Bantuan" di halaman Masuk JUGA membuka halaman khusus
 * buat akun (/bantuan/buat-akun) — orang yang butuh bantuan di
 * situ adalah orang yang belum punya akun. Bantuan umum tetap
 * bisa dicapai dari tautan balik di halaman buat akun, dan halaman
 * auth lain (Lupa Kata Sandi, Kode Masuk, Verifikasi Email) tetap
 * ke Bantuan umum lewat partial auth-tautan-tamu.
 */
class Zip139BantuanMasukBuatAkunTest extends TestCase
{
    use RefreshDatabase;

    public function test_masuk_menaut_ke_bantuan_buat_akun(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('Butuh panduan?', false)
            ->assertSee('href="'.route('bantuan.buat-akun').'"', false)
            ->assertDontSee('href="'.route('bantuan.index').'"', false);
    }

    public function test_daftar_tetap_menaut_ke_bantuan_buat_akun(): void
    {
        $this->get('/daftar')
            ->assertOk()
            ->assertSee('href="'.route('bantuan.buat-akun').'"', false);
    }

    public function test_halaman_buat_akun_punya_tautan_balik_ke_bantuan_umum(): void
    {
        $this->get('/bantuan/buat-akun')
            ->assertOk()
            ->assertSee('href="'.route('bantuan.index').'"', false)
            ->assertSee('Bantuan umum', false);
    }

    public function test_halaman_auth_lain_tetap_ke_bantuan_umum(): void
    {
        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('href="'.route('bantuan.index').'"', false);
    }
}
