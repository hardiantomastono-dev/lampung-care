<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * ZIP #90 — permintaan user 8 Des 16:40 ("buang aja"): blok
 * tautan/form verifikasi tamu di halaman Masuk dibuang (tautan
 * halaman Daftar terpisah, tautan memasukkan kode, dan formulir
 * kirim-ulang email untuk tamu). Yang tetap: baris "Belum punya
 * akun? Daftar". Sistem kode verifikasi 6 digit tidak berubah:
 * halaman kode dan route kirim-ulang tamu tetap berfungsi bila
 * diakses langsung.
 */
class Zip90HalamanMasukBersihTest extends TestCase
{
    use RefreshDatabase;

    public function test_halaman_masuk_tidak_menampilkan_blok_verifikasi_tamu(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertDontSee('Buka halaman Daftar')
            ->assertDontSee('Sudah menerima kode verifikasi?')
            ->assertDontSee('Masukkan kode verifikasi')
            ->assertDontSee('Belum menerima kode verifikasi?')
            ->assertDontSee('Email untuk kirim ulang kode')
            ->assertDontSee('guestResendEmail')
            ->assertDontSee(route('verification.send.guest'), false)
            // Yang TETAP: baris daftar (ZIP #106: tautan ke
            // halaman Daftar tersendiri).
            ->assertSee('Belum punya akun?')
            ->assertSee('href="'.route('auth.register').'"', false);
    }

    public function test_halaman_kode_verifikasi_tetap_berfungsi_untuk_tamu(): void
    {
        $this->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Verifikasi Email')
            ->assertSee('Kode Verifikasi')
            ->assertSee(route('verification.code.submit'), false)
            // Petunjuk lama menunjuk formulir kirim-ulang di halaman
            // Masuk yang sudah dibuang — tidak boleh tampil lagi.
            ->assertDontSee('Minta kode baru di halaman Masuk');
    }

    public function test_route_kirim_ulang_tamu_tetap_berfungsi(): void
    {
        Mail::fake();
        config(['otp.timing_delay_ms' => 100]);

        User::factory()->unverified()->create(['email' => 'baru@example.com']);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'baru@example.com'])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.');

        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo('baru@example.com'));
    }
}
