<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * ZIP #137: pesan galat captcha di kartu kunci gelap (Masuk, Daftar,
 * Lupa Kata Sandi, Masuk Admin) harus terbaca.
 *
 * Akar (laporan user 11 Des 18:53, /masuk live): jawaban captcha salah
 * dirender sebagai teks merah muda #ffb4ab di atas kolom KUNING —
 * .field-error global memakai latar var(--sand-soft) #f2cb70 + garis
 * kiri emas, sementara timpaan kartu kunci hanya mengganti warna teks,
 * bukan latarnya. Kontras merah muda di atas kuning nyaris nol.
 * Perbaikan: .lc-lock-card .captcha-field .field-error tanpa latar,
 * tanpa garis, teks merah muda saja (sama seperti .lc-lock-form >
 * .field-error); hint captcha boleh membungkus; isi-otomatis Chrome
 * di kolom jawaban (.captcha-row>input) ditutup hijau gelap karena
 * aturan autofill lama hanya menutup .captcha-field > input langsung
 * (usang sejak ZIP #132).
 */
class Zip137CaptchaErrorTerbacaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        User::factory()->create([
            'email' => 'warga@example.com',
            'password' => Hash::make('Rahasia123!@#'),
        ]);
    }

    public function test_gagal_captcha_di_masuk_menampilkan_pesan_galat(): void
    {
        $jawabanBenar = (int) $this->captchaJawaban('/masuk');

        $response = $this->followingRedirects()->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'Rahasia123!@#',
            'captcha' => (string) ($jawabanBenar + 1),
        ]);

        $response->assertOk();
        $response->assertSee('Jawaban hitungan salah. Coba lagi.', false);
        $response->assertSee('Bukti manusia', false);
    }

    public function test_css_kartu_kunci_tanpa_latar_kuning_pada_galat_captcha(): void
    {
        $css = file_get_contents(public_path('css/app.css'));

        // Timpaan kartu kunci: tanpa latar + tanpa garis kiri emas.
        $this->assertMatchesRegularExpression(
            '/\.lc-lock-card \.captcha-field \.field-error\s*\{[^}]*background:\s*none;[^}]*border-left:\s*none;/',
            $css,
            'galat captcha di kartu kunci wajib tanpa latar kuning'
        );
        $this->assertMatchesRegularExpression(
            '/\.lc-lock-admin \.lc-lock-card \.captcha-field \.field-error\s*\{[^}]*background:\s*none;/',
            $css,
            'galat captcha di Masuk Admin wajib tanpa latar kuning'
        );
        // Warna teks galat tetap merah muda terbaca di kartu gelap.
        $this->assertStringContainsString('#ffb4ab', $css);
        // Hint boleh membungkus, tidak terpotong di tepi kartu.
        $this->assertMatchesRegularExpression(
            '/\.lc-lock-card \.captcha-field \.hint\s*\{[^}]*overflow-wrap:\s*break-word;/',
            $css,
            'hint captcha wajib boleh membungkus'
        );
        // Isi-otomatis Chrome di kolom jawaban captcha ditutup hijau gelap.
        $this->assertStringContainsString('.lc-lock-card .captcha-row>input:-webkit-autofill', $css);
        $this->assertStringContainsString('.lc-lock-admin .lc-lock-card .captcha-row>input:-webkit-autofill', $css);
    }

    public function test_halaman_kunci_memuat_hint_captcha(): void
    {
        foreach (['/masuk', '/daftar', '/lupa-kata-sandi'] as $url) {
            $response = $this->get($url);
            $response->assertOk();
            $response->assertSee('Bukti manusia', false);
            $response->assertSee('captcha-field', false);
        }

        $response = $this->get('/admin/login');
        $response->assertOk();
        $response->assertSee('Bukti manusia', false);
    }
}
