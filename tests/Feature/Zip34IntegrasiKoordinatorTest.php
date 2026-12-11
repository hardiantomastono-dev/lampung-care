<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Test integrasi perubahan koordinator ZIP #34 (bukan kelompok A–E):
 * route GET /admin/audit-log yang nyata di routes/web.php, pengecualian
 * redirectGuestsTo untuk /email/verifikasi* → /masuk, dan view 429 yang
 * menampilkan pesan exception kustom (sisa waktu lockout).
 * ZIP #84: tautan verifikasi signed DIHAPUS — tamu membuka form kode
 * /email/verifikasi (bukan lagi mengklik tautan).
 */
class Zip34IntegrasiKoordinatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    private function loginAdmin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    public function test_admin_login_bisa_buka_audit_log_lewat_route_asli(): void
    {
        // Route nyata di routes/web.php — bukan route yang didaftarkan
        // di dalam test (seperti AdminAuditLogTest).
        $this->loginAdmin();

        $this->get('/admin/audit-log')
            ->assertOk()
            ->assertSee('Riwayat Audit')
            ->assertSee('Belum ada entri audit');
    }

    public function test_tamu_tidak_bisa_buka_audit_log(): void
    {
        $this->get('/admin/audit-log')->assertRedirect('/admin/login');
    }

    public function test_tamu_bisa_buka_form_kode_verifikasi_bukan_login_admin(): void
    {
        // ZIP #84: tamu membuka /email/verifikasi (form kode, tanpa
        // auth) harus melihat form — bukan dilempar ke /admin/login
        // (redirectGuestsTo) dan bukan ke /masuk. Tautan signed lama
        // /email/verify/{id}/{hash} sudah tidak ada (404).
        $this->get('/email/verifikasi')
            ->assertOk()
            ->assertSee('Kode Verifikasi');

        $warga = User::factory()->create(['email_verified_at' => null]);
        $this->get('/email/verify/'.$warga->id.'/'.sha1($warga->email))
            ->assertNotFound();
    }

    public function test_halaman_429_lacak_menampilkan_pesan_lockout_kustom(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 5 percobaan lacak gagal pada kode berformat valid tapi tidak
        // ada: tetap dialihkan ke form lacak dengan pesan (kunci baru
        // aktif untuk percobaan berikutnya).
        // Percobaan ke-6: 429 dengan pesan lockout kustom berisi sisa
        // waktu ("Coba lagi setelah 15 menit"), bukan pesan umum 429.
        for ($i = 0; $i < 5; $i++) {
            $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
        }

        $this->get('/lacak/LC-AAAAAAAA')
            ->assertStatus(429)
            ->assertSee('Terlalu Banyak Percobaan')
            ->assertSee('Coba lagi setelah 15 menit.');
    }
}
