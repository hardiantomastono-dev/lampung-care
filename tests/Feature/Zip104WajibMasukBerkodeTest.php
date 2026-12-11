<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Models\LoginVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * ZIP #104 (keputusan user 9 Des 2026 opsi 1): seluruh website
 * wajib masuk/daftar dulu; masuk wajib kode verifikasi email.
 */
class Zip104WajibMasukBerkodeTest extends TestCase
{
    use RefreshDatabase;

    private function warga(): User
    {
        return User::factory()->create([
            'email' => 'warga@contoh.id',
            'password' => Hash::make('KataSandi-Kuat-123!'),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email' => 'admin@contoh.id',
            'password' => Hash::make('KataSandi-Kuat-123!'),
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
    }

    private function kodeTerkirim(): string
    {
        $kode = null;
        Mail::assertSent(LoginVerificationCodeMail::class, function ($mail) use (&$kode) {
            $kode = $mail->kode;

            return true;
        });

        return (string) $kode;
    }

    public function test_tamu_diarahkan_ke_masuk_untuk_halaman_publik(): void
    {
        foreach (['/', '/lapor', '/cerita', '/lacak', '/riwayat', '/tentang', '/permasalahan'] as $url) {
            $this->get($url)->assertRedirect(route('auth.login'));
        }

        // Hunt 21 M8: API dibalas 401 JSON, bukan HTML Masuk.
        $this->getJson('/api/peta/markers')->assertStatus(401);

        // Hunt 21 M6 (keputusan user): Nomor Darurat terbuka untuk
        // tamu — isinya nomor publik.
        $this->get('/darurat')->assertOk();

        // Hunt 22 M6: Bantuan juga terbuka untuk tamu seperti Darurat.
        $this->get('/bantuan')->assertOk();
    }

    public function test_halaman_masuk_menjelaskan_kode_email_dan_gaya_yang_sama(): void
    {
        // ZIP #106: gaya tersendiri Masuk Admin (.lc-lock).
        $this->get('/masuk')->assertOk()
            ->assertDontSee('Sesudah email dan kata sandi benar') // ZIP #128: teks dihapus user
            ->assertSee('lc-lock-card', false)
            ->assertSee('Belum punya akun?');
        $this->get('/daftar')->assertOk();
        $this->get('/lupa-kata-sandi')->assertOk();
        $this->get('/email/verifikasi')->assertOk();
    }

    public function test_login_tanpa_kode_belum_bisa_akses_beranda_lalu_kode_benar_membuka(): void
    {
        Mail::fake();
        $warga = $this->warga();

        $this->post('/masuk', [
            'email' => 'warga@contoh.id',
            'password' => 'KataSandi-Kuat-123!',
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('auth.login.code'));

        // Belum login penuh: beranda tetap tertutup.
        $this->assertGuest();
        $this->get('/')->assertRedirect(route('auth.login'));

        // Halaman kode bergaya Masuk yang sama.
        $this->get('/masuk/kode')->assertOk()
            ->assertSee('Kode Masuk')
            ->assertSee('lc-lock-card', false)
            ->assertSee('dikirim ke email Anda');

        $kode = $this->kodeTerkirim();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $kode);
        // Hanya hash di DB.
        $record = LoginVerificationCode::where('email', 'warga@contoh.id')->first();
        $this->assertNotNull($record);
        $this->assertNotSame($kode, $record->code_hash);

        // Hunt 21 M4: membuka beranda SAAT pending tidak lagi
        // menimpa intended — tanpa intended sebelum kata sandi,
        // pendaratan bawaan warga adalah Riwayat Saya.
        $this->post('/masuk/kode', ['kode' => $kode])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($warga);
        $this->get('/')->assertOk();

        // Kode sekali pakai.
        $this->assertDatabaseMissing('login_verification_codes', ['email' => 'warga@contoh.id']);
    }

    public function test_kode_salah_dan_kedaluwarsa_ditolak(): void
    {
        Mail::fake();
        $this->warga();

        $this->post('/masuk', [
            'email' => 'warga@contoh.id',
            'password' => 'KataSandi-Kuat-123!',
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('auth.login.code'));

        $kode = $this->kodeTerkirim();
        $salah = $kode === '000000' ? '111111' : '000000';

        $this->post('/masuk/kode', ['kode' => $salah])
            ->assertSessionHasErrors('kode');
        $this->assertGuest();

        // Kedaluwarsakan kode: kode benar pun ditolak.
        LoginVerificationCode::where('email', 'warga@contoh.id')
            ->update(['expires_at' => now()->subMinute()]);
        $this->post('/masuk/kode', ['kode' => $kode])
            ->assertSessionHasErrors('kode');
        $this->assertGuest();
    }

    public function test_warga_login_diarahkan_ke_masuk_admin(): void
    {
        $this->actingAs($this->warga())->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_admin_login_tanpa_kode_bisa_masuk_dashboard(): void
    {
        // ZIP #106: kode khusus warga — admin langsung Dashboard.
        Mail::fake();
        $admin = $this->admin();

        $this->post('/admin/login', [
            'email' => 'admin@contoh.id',
            'password' => 'KataSandi-Kuat-123!',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertRedirect(route('admin.dashboard'));

        Mail::assertNothingSent();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->get('/admin')->assertOk();
        // Admin juga boleh membuka halaman publik.
        $this->get('/')->assertOk();
    }
}
