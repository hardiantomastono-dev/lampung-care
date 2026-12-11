<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Register: Nomor WhatsApp WAJIB (2026-12-06).
 *
 * Kolom Nomor WhatsApp di formulir Lapor Masalah wajib diisi, jadi
 * akun warga harus punya WA sejak daftar — validasi register diubah
 * dari 'nullable' menjadi 'required' (regex Indonesia tetap:
 * 08... atau 62..., 10–15 digit).
 */
class AuthWhatsappRequiredTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Warga Baru',
            'email' => 'baru@example.com',
            'whatsapp' => '081234567890',
            // Kata sandi harus memenuhi Password::defaults() (min 12 +
            // huruf besar-kecil + angka + simbol) — 'rahasia123' lama
            // tidak lolos lagi sejak A16.
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            // CAPTCHA panel daftar (OWASP #3, ZIP #34, kunci 'daftar'):
            // soal dibaca dari form #registerForm di /daftar.
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ], $overrides);
    }

    public function test_daftar_tanpa_whatsapp_ditolak(): void
    {
        $payload = $this->payload();
        unset($payload['whatsapp']);

        $this->post('/daftar', $payload)
            ->assertSessionHasErrors('whatsapp');

        $this->assertSame(
            'Nomor WhatsApp wajib diisi.',
            session('errors')->get('whatsapp')[0]
        );
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);
    }

    public function test_daftar_whatsapp_format_salah_ditolak(): void
    {
        // +62 kini VALID (bukan format salah) — lihat
        // test_daftar_whatsapp_plus62_diterima di bawah.
        foreach (['123', '0812abc', '0812 3456 7890'] as $waSalah) {
            $this->post('/daftar', $this->payload([
                'email' => 'wa-'.md5($waSalah).'@example.com',
                'whatsapp' => $waSalah,
            ]))->assertSessionHasErrors('whatsapp');

            $this->assertGuest();
        }

        $this->assertSame(0, User::count());
    }

    public function test_daftar_whatsapp_plus62_diterima(): void
    {
        $this->post('/daftar', $this->payload([
            'email' => 'plus62@example.com',
            'whatsapp' => '+6281234567890',
        ]))->assertRedirectContains('/email/verifikasi');

        $user = User::where('email', 'plus62@example.com')->firstOrFail();
        // Temuan hunt #34: +62... dinormalisasi ke 08... saat daftar.
        $this->assertSame('081234567890', $user->whatsapp);
    }

    public function test_daftar_whatsapp_valid_berhasil_dan_tersimpan(): void
    {
        // Perilaku baru (2026-12-06): register sukses TIDAK auto-login
        // — redirect ke /masuk dengan pesan status.
        $this->post('/daftar', $this->payload())
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');

        $this->assertGuest();
        $user = User::where('email', 'baru@example.com')->firstOrFail();
        $this->assertSame('081234567890', $user->whatsapp);
        $this->assertSame('warga', $user->role);
    }

    public function test_daftar_whatsapp_format_62_diterima(): void
    {
        $this->post('/daftar', $this->payload(['whatsapp' => '6281234567890']))
            ->assertRedirectContains('/email/verifikasi');

        $this->assertGuest();
        // Temuan hunt #34: 62... dinormalisasi ke 08... saat daftar.
        $this->assertSame(
            '081234567890',
            User::where('email', 'baru@example.com')->firstOrFail()->whatsapp
        );
    }
}
