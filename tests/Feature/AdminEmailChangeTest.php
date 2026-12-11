<?php

namespace Tests\Feature;

use App\Mail\AdminEmailChangeConfirmation;
use App\Mail\AdminEmailChangeRequested;
use App\Models\AdminAuditLog;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Ubah email admin (/admin/pengaturan, permintaan user 2026-12-06,
 * "mana ini ubah email blm ada"):
 * - hanya admin yang bisa mengubah (CSRF + middleware admin),
 * - wajib kata sandi saat ini (bukti identitas) + lockout,
 * - email baru harus valid, belum dipakai akun lain, dan berbeda
 *   dari email sekarang,
 * - S-2 (Hunt 17): POST hanya MEMINTA ganti email — pemberitahuan
 *   ke alamat lama + tautan konfirmasi ke alamat baru; email baru
 *   aktif sesudah tautan diklik (alur konfirmasi di
 *   Hunt17AuditKeamananTest); permintaan dicatat di audit log.
 */
class AdminEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
    }

    private function loginWarga(): void
    {
        $warga = User::factory()->create();
        $warga->role = 'warga';
        $warga->save();

        $this->actingAs($warga);
    }

    public function test_admin_bisa_mengubah_email_dengan_kata_sandi_benar(): void
    {
        // S-2 (Hunt 17): POST /pengaturan/email TIDAK langsung
        // mengubah email — ia mengirim tautan konfirmasi ke email
        // baru + pemberitahuan ke email lama; email baru aktif
        // sesudah tautan diklik (alur lengkapnya di
        // Hunt17AuditKeamananTest).
        Mail::fake();

        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'admin123',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        // Email BELUM berubah sebelum tautan diklik.
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
        $this->assertNull(User::where('email', 'admin.baru@lampungcare.local')->first());
        // Pemberitahuan ke alamat lama + konfirmasi ke alamat baru.
        Mail::assertSent(AdminEmailChangeRequested::class, fn ($mail) => $mail->hasTo('admin@lampungcare.local') && $mail->emailBaru === 'admin.baru@lampungcare.local');
        Mail::assertSent(AdminEmailChangeConfirmation::class, fn ($mail) => $mail->hasTo('admin.baru@lampungcare.local'));
        // Permintaan dicatat di audit log (lama → baru).
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'minta_ganti_email',
            'detail' => 'admin@lampungcare.local → admin.baru@lampungcare.local',
        ]);
        $this->assertDatabaseMissing('admin_audit_logs', [
            'aksi' => 'ganti_email',
        ]);
    }

    public function test_kata_sandi_salah_email_tidak_berubah(): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'salah123',
        ]);

        $response->assertSessionHasErrors('current_password');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
        $this->assertNull(User::where('email', 'admin.baru@lampungcare.local')->first());
    }

    public function test_email_sudah_dipakai_akun_lain_ditolak(): void
    {
        $warga = User::factory()->create(['email' => 'warga@contoh.id']);
        $warga->role = 'warga';
        $warga->save();

        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'warga@contoh.id',
            'current_password' => 'admin123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    public function test_email_sama_dengan_email_sekarang_ditolak(): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'admin@lampungcare.local',
            'current_password' => 'admin123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    public function test_email_tidak_valid_ditolak(): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'bukan-email',
            'current_password' => 'admin123',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    public function test_warga_tidak_bisa_mengubah_email_admin(): void
    {
        $this->loginWarga();

        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'admin123',
        ]);

        // Warga dialihkan ke beranda oleh EnsureAdmin.
        $response->assertRedirect('/admin/login'); // ZIP #129: sesi warga ke Masuk Admin
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    public function test_tamu_tidak_bisa_mengubah_email_admin(): void
    {
        $response = $this->post('/admin/pengaturan/email', [
            'email' => 'admin.baru@lampungcare.local',
            'current_password' => 'admin123',
        ]);

        // Tamu dialihkan ke login admin oleh middleware auth.
        $response->assertRedirect('/admin/login');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first());
    }

    public function test_halaman_pengaturan_menampilkan_form_ubah_email(): void
    {
        $this->loginAdmin();

        $response = $this->get('/admin/pengaturan');

        $response->assertOk();
        $response->assertSee('Ubah Email');
        $response->assertSee('admin@lampungcare.local');
    }
}
