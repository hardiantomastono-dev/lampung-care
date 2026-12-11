<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Models\User;
use App\Services\KodeMasukService;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * ZIP #106 (keputusan user 9 Des 2026): kode verifikasi 6 digit
 * KHUSUS warga. Admin masuk tanpa kode (email + kata sandi +
 * bukti manusia langsung Dashboard); akun demo juri (is_demo)
 * juga tanpa kode; warga umum tetap wajib kode. Halaman Masuk
 * tersendiri gaya Masuk Admin dengan tautan Daftar yang jelas.
 */
class Zip106KodeKhususWargaTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    private function warga(array $tambahan = []): User
    {
        $warga = User::factory()->create(array_merge([
            'email' => 'warga@contoh.id',
            'password' => Hash::make(self::SANDI),
        ], $tambahan));

        return $warga;
    }

    private function demo(): User
    {
        $demo = $this->warga(['email' => 'demo@lampungcare.local']);
        $demo->is_demo = true;
        $demo->save();

        return $demo;
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email' => 'admin@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
    }

    public function test_demo_masuk_tanpa_kode(): void
    {
        Mail::fake();
        $demo = $this->demo();

        $this->post('/masuk', [
            'email' => 'demo@lampungcare.local',
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($demo);
        Mail::assertNothingSent();
        $this->assertNull(session('masuk_pending'));
        $this->get('/')->assertOk();
    }

    public function test_warga_biasa_tetap_diminta_kode(): void
    {
        Mail::fake();
        $this->warga();

        $this->post('/masuk', [
            'email' => 'warga@contoh.id',
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('auth.login.code'));

        $this->assertGuest();
        Mail::assertSent(LoginVerificationCodeMail::class);
    }

    public function test_admin_masuk_tanpa_kode_langsung_dashboard(): void
    {
        Mail::fake();
        $admin = $this->admin();

        // Halaman Masuk Admin tidak lagi menyebut kode.
        $this->get('/admin/login')->assertOk()
            ->assertDontSee('kode verifikasi 6 digit')
            ->assertDontSee('kode masuk dikirim');

        $this->post('/admin/login', [
            'email' => 'admin@contoh.id',
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin, 'admin');
        Mail::assertNothingSent();
        $this->assertNull(session('masuk_pending'));
        $this->get('/admin')->assertOk();
    }

    public function test_pending_admin_tidak_bisa_ditebus(): void
    {
        Mail::fake();
        $admin = $this->admin();
        // Kode lama untuk email admin + pending admin dibuat paksa
        // (sisa sesi sebelum ZIP #106) tidak boleh memberi sesi.
        app(KodeMasukService::class)->kirimDenganHasil($admin);
        $kode = Mail::sent(LoginVerificationCodeMail::class)->last()->kode;

        $this->withSession([
            'masuk_pending' => ['admin' => KodeMasukService::buatPending($admin, 'admin')],
        ])->post('/masuk/kode', ['kode' => $kode, 'guard' => 'admin'])
            ->assertRedirect(route('auth.login'));

        $this->assertGuest('admin');
        $this->assertGuest();

        // Pending admin juga tidak bisa dibuat lewat service.
        $this->expectException(\InvalidArgumentException::class);
        KodeMasukService::simpanPending(request(), $admin, 'admin');
    }

    public function test_halaman_masuk_tautan_daftar_dan_gaya_admin(): void
    {
        $this->get('/masuk')->assertOk()
            ->assertSee('Lampung')
            ->assertSee('lc-lock-card', false)
            ->assertDontSee('curved-shape', false)
            ->assertDontSee('auth-card', false)
            ->assertSee('Belum punya akun?')
            ->assertSee('href="'.route('auth.register').'"', false)
            ->assertSee('>Daftar</a>', false);

        $this->get('/daftar')->assertOk()
            ->assertSee('lc-lock-card', false)
            ->assertSee('Sudah punya akun?')
            ->assertSee('href="'.route('auth.login').'"', false)
            ->assertSee('>Masuk</a>', false);

        $this->get('/email/verifikasi')->assertOk()
            ->assertSee('lc-lock-card', false)
            ->assertDontSee('curved-shape', false);
    }

    public function test_is_demo_tidak_bisa_diset_lewat_form_daftar(): void
    {
        Mail::fake();

        $this->post('/daftar', [
            'name' => 'Warga Uji',
            'email' => 'baru@contoh.id',
            'whatsapp' => '081234567890',
            'password' => 'KuatSekali123!x',
            'password_confirmation' => 'KuatSekali123!x',
            'is_demo' => '1',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirect(route('verification.notice'));

        $user = User::where('email', 'baru@contoh.id')->firstOrFail();
        $this->assertFalse((bool) $user->is_demo);

        // Mass assignment langsung pun tidak bisa.
        $mentah = new User(['name' => 'X', 'email' => 'x@contoh.id', 'password' => 'rahasia', 'is_demo' => true]);
        $this->assertEmpty($mentah->is_demo);
    }

    public function test_seeder_demo_dari_env_dan_gagal_bila_kosong(): void
    {
        $lama = $_SERVER['DEMO_USER_PASSWORD'] ?? null;
        try {
            $_SERVER['DEMO_USER_PASSWORD'] = $_ENV['DEMO_USER_PASSWORD'] = 'DemoJuri-Kuat-123!';
            putenv('DEMO_USER_PASSWORD=DemoJuri-Kuat-123!');

            $this->seed(DemoUserSeeder::class);

            $demo = User::where('email', DemoUserSeeder::EMAIL)->firstOrFail();
            $this->assertTrue((bool) $demo->is_demo);
            $this->assertFalse($demo->isAdmin());
            $this->assertTrue($demo->hasVerifiedEmail());

            // Akun hasil seeder benar-benar masuk tanpa kode.
            Mail::fake();
            $this->post('/masuk', [
                'email' => DemoUserSeeder::EMAIL,
                'password' => 'DemoJuri-Kuat-123!',
                'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
            ])->assertRedirect(route('home'));
            $this->assertAuthenticatedAs($demo);
            Mail::assertNothingSent();

            // Env kosong = gagal fail-closed (bawaan aman).
            $_SERVER['DEMO_USER_PASSWORD'] = $_ENV['DEMO_USER_PASSWORD'] = '';
            putenv('DEMO_USER_PASSWORD=');
            $this->expectException(\RuntimeException::class);
            (new DemoUserSeeder)->run();
        } finally {
            if ($lama === null) {
                unset($_SERVER['DEMO_USER_PASSWORD'], $_ENV['DEMO_USER_PASSWORD']);
                putenv('DEMO_USER_PASSWORD');
            } else {
                $_SERVER['DEMO_USER_PASSWORD'] = $_ENV['DEMO_USER_PASSWORD'] = $lama;
                putenv('DEMO_USER_PASSWORD='.$lama);
            }
        }
    }
}
