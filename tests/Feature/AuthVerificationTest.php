<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Verifikasi email warga (OWASP #3, ZIP #34) + CAPTCHA di register
 * + normalisasi email (B1).
 *
 * ZIP #84: verifikasi memakai KODE 6 DIGIT (bukan lagi tautan
 * bertanda-tangan) — register mengirim EmailVerificationCodeMail,
 * warga memasukkan kodenya di /email/verifikasi.
 *
 * - User implements MustVerifyEmail; register mengirim kode
 *   verifikasi dan TETAP tidak auto-login;
 * - kode verifikasi yang benar menandai email terverifikasi; kode
 *   salah ditolak; kirim-ulang hanya untuk yang belum terverifikasi;
 * - register WAJIB lolos CAPTCHA hitung-hitungan (kunci 'daftar');
 * - email dinormalisasi huruf kecil di daftar/masuk — daftar ulang
 *   dengan kapitalisasi berbeda tidak membuat akun kedua, dan login
 *   dengan huruf besar tetap bisa.
 */
class AuthVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function daftarPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Warga Baru',
            'email' => 'baru@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            // CAPTCHA panel daftar (kunci 'daftar'): soal dibaca dari
            // form #registerForm di /daftar.
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ], $overrides);
    }

    /** Buat kode verifikasi langsung di DB dengan nilai yang diketahui. */
    private function buatKodeVerifikasi(string $email, string $kode = '123456'): EmailVerificationCode
    {
        return EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make($kode),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);
    }

    public function test_user_mengimplementasikan_must_verify_email(): void
    {
        $this->assertInstanceOf(\Illuminate\Contracts\Auth\MustVerifyEmail::class, new User);
    }

    public function test_register_mengirim_kode_verifikasi_email_dan_tidak_auto_login(): void
    {
        Mail::fake();

        $this->post('/daftar', $this->daftarPayload())->assertRedirectContains('/email/verifikasi');

        $user = User::where('email', 'baru@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo('baru@example.com'));
        $this->assertDatabaseHas('email_verification_codes', ['email' => 'baru@example.com']);
        $this->assertGuest();
    }

    public function test_register_tanpa_captcha_ditolak(): void
    {
        $payload = $this->daftarPayload();
        unset($payload['captcha']);

        $this->post('/daftar', $payload)->assertSessionHasErrors('captcha');
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);
    }

    public function test_register_captcha_salah_ditolak(): void
    {
        $payload = $this->daftarPayload();
        // captchaJawaban() hanya MEMBACA soal (tidak mengonsumsinya),
        // jadi jawaban benar soal yang sama + 1 adalah jawaban salah.
        $payload['captcha'] = (string) ((int) $this->captchaJawaban('/daftar', 'registerForm') + 1);

        $this->post('/daftar', $payload)->assertSessionHasErrors('captcha');
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);
    }

    public function test_kode_verifikasi_menandai_email_terverifikasi(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);
        $this->buatKodeVerifikasi('baru@example.com', '123456');

        $this->actingAs($user)->post('/email/verifikasi', ['email' => 'baru@example.com', 'kode' => '123456'])
            // Sesudah verifikasi berhasil, pengguna yang sudah login
            // mendarat di Riwayat Saya, bukan /masuk.
            ->assertRedirect('/')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi.');

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_kode_verifikasi_salah_ditolak(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);
        $this->buatKodeVerifikasi('baru@example.com', '123456');

        $this->actingAs($user)
            ->post('/email/verifikasi', ['email' => 'baru@example.com', 'kode' => '654321'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_tautan_verifikasi_lama_tidak_lagi_berlaku(): void
    {
        // ZIP #84: route tautan signed /email/verify/{id}/{hash}
        // DIHAPUS — tautan lama kini 404, bukan 403.
        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);

        $this->actingAs($user)
            ->get('/email/verify/'.$user->id.'/'.sha1($user->email))
            ->assertNotFound();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_kirim_ulang_kode_verifikasi(): void
    {
        Mail::fake();

        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);

        $this->actingAs($user)->post('/email/verification-notification')
            ->assertRedirect()
            ->assertSessionHas('status', 'Kode verifikasi baru telah dikirim ke alamat email Anda; kode sebelumnya tidak berlaku lagi.');

        Mail::assertSent(EmailVerificationCodeMail::class, fn ($mail) => $mail->hasTo('baru@example.com'));
    }

    public function test_kirim_ulang_untuk_yang_sudah_terverifikasi_dialihkan(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => 'baru@example.com']);

        $this->actingAs($user)->post('/email/verification-notification')
            ->assertRedirect('/');

        Mail::assertNothingSent();
    }

    public function test_form_kode_untuk_yang_belum_terverifikasi_tampil(): void
    {
        $user = User::factory()->unverified()->create();

        // ZIP #84: /email/verifikasi kini halaman form kode (bisa
        // dibuka tamu maupun yang masuk tapi belum terverifikasi),
        // bukan lagi redirect ke /masuk.
        $this->actingAs($user)->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Kode Verifikasi');
    }

    public function test_halaman_masuk_menampilkan_tombol_kirim_ulang_verifikasi(): void
    {
        // Warga yang masuk dan belum terverifikasi melihat tombol
        // kirim ulang kode verifikasi di /masuk.
        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);

        $this->actingAs($user)->get('/masuk')
            ->assertOk()
            ->assertSee('Kirim ulang kode verifikasi')
            ->assertSee(route('verification.send'), false);

        // Yang sudah terverifikasi tidak melihat tombolnya — mereka
        // langsung dialihkan ke Riwayat Saya (temuan hunt #26).
        $verified = User::factory()->create(['email' => 'sudah@example.com']);
        $this->actingAs($verified)->get('/masuk')
            ->assertRedirect('/');
    }

    public function test_masuk_dan_daftar_untuk_yang_sudah_login_dan_terverifikasi_ke_riwayat(): void
    {
        // Temuan hunt #26: pengguna login + terverifikasi tidak lagi
        // melihat form masuk/daftar.
        $verified = User::factory()->create(['email' => 'sudah@example.com']);

        $this->actingAs($verified)->get('/masuk')->assertRedirect('/');
        $this->actingAs($verified)->get('/daftar')->assertRedirect('/');
    }

    public function test_masuk_dan_daftar_tetap_tampil_untuk_yang_belum_terverifikasi(): void
    {
        // Temuan hunt #26: pengguna login tapi BELUM terverifikasi
        // tetap bisa membuka /masuk (tombol kirim ulang kode
        // verifikasi ada di sana) dan /daftar.
        $user = User::factory()->unverified()->create(['email' => 'baru@example.com']);

        $this->actingAs($user)->get('/masuk')
            ->assertOk()
            ->assertSee('Kirim ulang kode verifikasi');

        $this->actingAs($user)->get('/daftar')->assertOk();
    }

    public function test_kata_sandi_lebih_dari_72_karakter_ditolak(): void
    {
        // Temuan hunt #33: bcrypt memotong di 72 byte — kata sandi
        // 73 karakter ditolak, 72 karakter diterima.
        $sandi73 = str_repeat('Aa1!', 18).'A'; // 73 karakter
        $this->assertSame(73, strlen($sandi73));

        $this->post('/daftar', $this->daftarPayload([
            'password' => $sandi73,
            'password_confirmation' => $sandi73,
        ]))->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);

        $sandi72 = str_repeat('Aa1!', 18); // 72 karakter
        $this->assertSame(72, strlen($sandi72));

        $this->post('/daftar', $this->daftarPayload([
            'password' => $sandi72,
            'password_confirmation' => $sandi72,
        ]))->assertRedirectContains('/email/verifikasi');

        $this->assertDatabaseHas('users', ['email' => 'baru@example.com']);
    }

    public function test_kode_verifikasi_bisa_dimasukkan_saat_logout_lalu_login_berhasil(): void
    {
        // H16-M14 (ZIP #84: alur kode): warga yang belum terverifikasi
        // TIDAK BISA login (login diblokir), tapi bisa memasukkan
        // kode saat logout — tanpa login dulu (deadlock tautan lama
        // tidak lagi relevan: tidak ada tautan yang harus diklik).
        $user = User::factory()->unverified()->create([
            'email' => 'baru@example.com',
            'password' => Hash::make('Rahasia123!@#'),
        ]);
        $this->buatKodeVerifikasi('baru@example.com', '123456');

        // Masukkan kode saat logout: langsung terverifikasi, mendarat
        // di /masuk dengan pesan sukses.
        $this->post('/email/verifikasi', ['email' => 'baru@example.com', 'kode' => '123456'])
            ->assertRedirect('/masuk')
            ->assertSessionHas('status', 'Alamat email berhasil diverifikasi. Silakan masuk.');

        $this->assertNotNull($user->fresh()->email_verified_at);

        // Sesudah terverifikasi, login berhasil dan mendarat di
        // Riwayat Saya.
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => 'baru@example.com',
            'password' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect('/');

        $this->assertAuthenticated();
    }

    public function test_form_kode_untuk_yang_sudah_terverifikasi_ke_riwayat(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/email/verifikasi')->assertRedirect('/');
    }

    public function test_register_email_huruf_besar_disimpan_huruf_kecil(): void
    {
        $this->post('/daftar', $this->daftarPayload(['email' => 'Baru@Contoh.ID']))
            ->assertRedirectContains('/email/verifikasi');

        $user = User::where('email', 'baru@contoh.id')->firstOrFail();
        $this->assertSame('baru@contoh.id', $user->email);
    }

    public function test_register_duplikat_beda_kapitalisasi_tidak_membuat_akun_kedua(): void
    {
        User::factory()->create(['email' => 'warga@example.com']);

        $this->post('/daftar', $this->daftarPayload(['email' => 'WARGA@Example.COM']))
            ->assertRedirectContains('/email/verifikasi');

        $this->assertSame(1, User::where('email', 'warga@example.com')->count());
    }

    public function test_login_dengan_email_huruf_besar_tetap_bisa(): void
    {
        User::factory()->create([
            'email' => 'warga@example.com',
            'password' => Hash::make('Rahasia123!@#'),
        ]);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => 'WARGA@Example.COM',
            'password' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect('/');

        $this->assertAuthenticated();
    }
}
