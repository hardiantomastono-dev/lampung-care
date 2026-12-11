<?php

namespace Tests\Feature;

use App\Services\SimpleCaptcha;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Hunt putaran 8 — VIEW AUTH + HALAMAN STATIS + MASKOT.
 *
 * #27  Lupa kata sandi: error tampil per-field (bukan $errors->first()
 *       di banner) dan error captcha tampil SEKALI (bukan banner +
 *       partial). Pola yang sama diterapkan di login admin.
 * #28  Validasi klien: login admin memuat admin-login-validate.js +
 *       form novalidate; lupa kata sandi dilengkapi pesan inline
 *       captcha (form .fm-nya sudah divalidasi app.js).
 * #30  Error captcha tampil sekali di form yang di-submit.
 * #35  "Cara Melapor" menyebut 3 field wajib (WA, detail alamat,
 *       judul min. 10 karakter); nama disebut opsional.
 * #37  FAQ ke-4 menyebut "bila lolos verifikasi".
 * #38  Sapaan halaman Bantuan diseragamkan ke "Anda".
 * Maskot: ZIP #106 halaman tersendiri gaya Masuk Admin — satu
 *       maskot, tanpa panel diagonal.
 */
class AuthViewHunt8Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
    }

    public function test_lupa_sandi_kosong_error_per_field_dan_captcha_sekali(): void
    {
        $this->get('/lupa-kata-sandi?ulang=1')->assertOk();

        $this->post('/lupa-kata-sandi/minta-kode', [])
            ->assertSessionHasErrors([
                'email' => 'Alamat email wajib diisi.',
                'whatsapp' => 'Nomor WhatsApp wajib diisi.',
                'captcha' => SimpleCaptcha::PESAN_WAJIB,
            ]);

        $html = $this->followingRedirects()
            ->post('/lupa-kata-sandi/minta-kode', [])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Alamat email wajib diisi.', $html);
        $this->assertStringContainsString('Nomor WhatsApp wajib diisi.', $html);
        // Banner $errors->first() sudah dihapus — tidak ada lagi
        // .flash-rejected di halaman ini.
        $this->assertStringNotContainsString('flash-rejected', $html);
        // Error captcha tampil SEKALI (hanya @error di partial).
        $this->assertSame(1, substr_count($html, SimpleCaptcha::PESAN_WAJIB));
    }

    public function test_login_captcha_salah_tampil_sekali(): void
    {
        $benar = (int) $this->captchaJawaban('/masuk');

        $this->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'apapun123',
            'captcha' => (string) ($benar + 1),
        ])->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_SALAH]);

        // Tantangan captcha sekali pakai: POST pertama mengonsumsinya,
        // jadi ambil soal segar untuk POST kedua.
        $benar = (int) $this->captchaJawaban('/masuk');

        $html = $this->followingRedirects()->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'apapun123',
            'captcha' => (string) ($benar + 1),
        ])->assertOk()->getContent();

        // Error captcha muncul SEKALI di halaman Masuk.
        $this->assertSame(1, substr_count($html, SimpleCaptcha::PESAN_SALAH));
    }

    public function test_register_captcha_salah_tampil_sekali(): void
    {
        $benar = (int) $this->captchaJawaban('/daftar', 'registerForm');

        $payload = [
            'name' => 'Warga Uji',
            'email' => 'warga@example.com',
            'whatsapp' => '081234567890',
            'password' => 'KuatSekali123!x',
            'password_confirmation' => 'KuatSekali123!x',
            'captcha' => (string) ($benar + 1),
        ];

        $this->post('/daftar', $payload)
            ->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_SALAH]);

        // Tantangan captcha sekali pakai: POST pertama mengonsumsinya,
        // jadi ambil soal segar untuk POST kedua.
        $benar = (int) $this->captchaJawaban('/daftar', 'registerForm');
        $payload['captcha'] = (string) ($benar + 1);

        $html = $this->followingRedirects()->post('/daftar', $payload)
            ->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, SimpleCaptcha::PESAN_SALAH));
    }

    public function test_admin_login_memuat_validasi_klien_dan_error_per_field(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            // Skrip validasi klien + form novalidate (tanpa ini tooltip
            // bawaan browser muncul duluan dan handler JS tak jalan).
            ->assertSee('admin-login-validate.js', false)
            ->assertSee('id="lcLockForm"', false)
            ->assertSee('novalidate', false);

        $this->post('/admin/login', [])
            ->assertSessionHasErrors([
                'email' => 'Alamat email wajib diisi.',
                'password' => 'Kata sandi wajib diisi.',
                'captcha' => SimpleCaptcha::PESAN_WAJIB,
            ]);

        $html = $this->followingRedirects()->post('/admin/login', [])
            ->assertOk()->getContent();

        $this->assertStringContainsString('Alamat email wajib diisi.', $html);
        $this->assertStringContainsString('Kata sandi wajib diisi.', $html);
        $this->assertSame(1, substr_count($html, SimpleCaptcha::PESAN_WAJIB));
    }

    public function test_bantuan_teks_akurat_dan_sapaan_anda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $html = $this->get('/bantuan')->assertOk()->getContent();

        // #35 — tiga field wajib disebut; nama disebut opsional.
        $this->assertStringContainsString('nomor WhatsApp', $html);
        $this->assertStringContainsString('detail alamat', $html);
        $this->assertStringContainsString('judul laporan', $html);
        $this->assertStringContainsString('minimal 10 karakter', $html);
        $this->assertStringContainsString('Nama boleh dikosongkan', $html);
        $this->assertStringNotContainsString('Isi nama Anda', $html);
        // #37 — kemungkinan ditolak tidak lagi dihilangkan.
        $this->assertStringContainsString('bila lolos verifikasi', $html);
        // #38 — sapaan diseragamkan ke "Anda".
        $this->assertStringContainsString('Riwayat laporan Anda', $html);
        $this->assertStringNotContainsString('Riwayat laporanmu', $html);
        $this->assertStringNotContainsString('Kamu bisa', $html);
        $this->assertStringNotContainsString('laporanmu', $html);
        $this->assertStringNotContainsString('keperluanmu', $html);
        $this->assertStringNotContainsString('kode lacakmu', $html);
    }

    public function test_siger_satu_dan_tanpa_panel_diagonal(): void
    {
        // ZIP #128: siger di atas judul, maskot badak tidak lagi
        // di Masuk/Daftar, tanpa tirai diagonal/panel info.
        foreach (['/masuk', '/daftar'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame(0, substr_count($html, 'lc-lock-mascot'), $url);
            $this->assertSame(1, substr_count($html, 'lc-siger-atas'), $url);
            $this->assertStringContainsString('Lampung <span>Care</span>', $html);
            $this->assertStringNotContainsString('curved-shape', $html);
            $this->assertStringNotContainsString('info-mascot', $html);
        }

        // Bundle yang dimuat halaman auth warga = app.css (.lc-lock).
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString('body.lc-lock', $css);
        $this->assertStringContainsString('.lc-lock-card--wide', $css);
    }
}
