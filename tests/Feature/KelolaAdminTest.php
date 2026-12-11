<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Kelola Admin khusus Admin Utama (ZIP #89, permintaan user
 * 8 Des 16:40–16:41): Admin Utama bisa membuat akun admin untuk
 * orang lain (nama bebas, email langsung terverifikasi, bisa
 * langsung login) dan menghapus admin lain (tidak bisa login
 * lagi + sesi aktif ditendang). Admin biasa tidak bisa membuka
 * halaman ini, membuat admin, atau menghapus admin.
 */
class KelolaAdminTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI_BARU = 'AdminBaru#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function buatAdminBiasa(string $email = 'biasa@lampungcare.local'): User
    {
        $admin = new User([
            'name' => 'Admin Biasa',
            'email' => $email,
            'password' => Hash::make(self::SANDI_BARU),
        ]);
        $admin->role = 'admin';
        $admin->is_super_admin = false;
        $admin->email_verified_at = now();
        $admin->save();

        return $admin;
    }

    private function loginSebagai(User $user): void
    {
        $this->actingAs($user, 'admin');
        // EnsureAdmin menolak sesi admin tanpa stempel login
        // (admin_login_at) — actingAs tidak mengisinya.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_admin_seed_adalah_admin_utama_dan_menu_tampil(): void
    {
        $this->assertTrue($this->adminUtama()->isSuperAdmin());

        $this->loginSebagai($this->adminUtama());

        $this->get(route('admin.admins.index'))
            ->assertOk()
            ->assertSee('Kelola Admin')
            ->assertSee('Ihsan Sanjaya')
            ->assertSee('Admin Utama');
    }

    public function test_admin_utama_buat_admin_baru_bisa_langsung_login(): void
    {
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.admins.store'), [
            'name' => 'Budi Santoso',
            'email' => 'Budi@Contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            // H19-M1: konfirmasi kata sandi Admin Utama.
            'current_password' => 'admin123',
        ])->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('success');

        $baru = User::where('email', 'budi@contoh.id')->first();
        $this->assertNotNull($baru);
        $this->assertTrue($baru->isAdmin());
        $this->assertFalse($baru->isSuperAdmin());
        // Email langsung terverifikasi, tanpa kode verifikasi.
        $this->assertNotNull($baru->email_verified_at);

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $this->adminUtama()->id,
            'aksi' => 'buat_admin',
        ]);
        $this->assertSame('Buat Admin', AdminAuditLog::labelAksi('buat_admin'));

        // Bisa langsung login lewat form login admin.
        auth('admin')->logout();
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => 'budi@contoh.id',
            'password' => self::SANDI_BARU,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]));
        $this->assertAuthenticatedAs($baru, 'admin');
    }

    public function test_admin_biasa_ditolak_halaman_buat_dan_hapus(): void
    {
        $biasa = $this->buatAdminBiasa();
        $korban = $this->buatAdminBiasa('korban@lampungcare.local');

        $this->loginSebagai($biasa);

        // Menu Kelola Admin tidak tampil untuk admin biasa.
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Kelola Admin');

        // ZIP #94: akses URL langsung di luar peran = 403
        // (sebelumnya redirect ke dasbor).
        $this->get(route('admin.admins.index'))
            ->assertForbidden();

        $this->post(route('admin.admins.store'), [
            'name' => 'Penyusup',
            'email' => 'penyusup@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'penyusup@contoh.id']);

        $this->delete(route('admin.admins.destroy', ['user' => $korban->id]))
            ->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $korban->id]);
    }

    public function test_tamu_diarahkan_ke_login_admin(): void
    {
        $this->get(route('admin.admins.index'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_hapus_admin_login_gagal_dan_sesi_ditendang(): void
    {
        $biasa = $this->buatAdminBiasa();

        // Sesi aktif milik admin biasa (driver database) —
        // H19-r01: bentuk REALISTIS sesi guard admin: user_id
        // NULL, pemiliknya di payload kunci login_admin_*.
        DB::table('sessions')->insert([
            'id' => 'sesi-admin-biasa',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'tes',
            'payload' => base64_encode(json_encode([
                'login_admin_'.sha1(\Illuminate\Auth\SessionGuard::class) => $biasa->id,
                'sesi_admin' => true,
            ])),
            'last_activity' => now()->timestamp,
        ]);
        // Sesi tamu (tanpa penanda admin) tidak boleh ikut terhapus.
        DB::table('sessions')->insert([
            'id' => 'sesi-tamu',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'tes',
            'payload' => base64_encode(json_encode(['riwayat_terverifikasi' => true])),
            'last_activity' => now()->timestamp,
        ]);

        $this->loginSebagai($this->adminUtama());

        $this->delete(route('admin.admins.destroy', ['user' => $biasa->id]), [
            'current_password' => 'admin123',
        ])
            ->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $biasa->id]);
        // Sesi aktifnya ditendang; sesi tamu utuh (H19-r01).
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-admin-biasa']);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-tamu']);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $this->adminUtama()->id,
            'aksi' => 'hapus_admin',
        ]);
        $this->assertSame('Hapus Admin', AdminAuditLog::labelAksi('hapus_admin'));

        // Email terdaftarnya tidak bisa dipakai masuk lagi.
        auth('admin')->logout();
        $this->post('/admin/login', [
            'email' => 'biasa@lampungcare.local',
            'password' => self::SANDI_BARU,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    public function test_tidak_bisa_hapus_diri_sendiri_atau_admin_utama(): void
    {
        $utama = $this->adminUtama();

        // Admin Utama kedua (mis. hasil migrasi manual) — tetap
        // tidak boleh dihapus lewat Kelola Admin.
        $utamaLain = $this->buatAdminBiasa('utama2@lampungcare.local');
        $utamaLain->is_super_admin = true;
        $utamaLain->save();

        $this->loginSebagai($utama);

        $this->delete(route('admin.admins.destroy', ['user' => $utama->id]))
            ->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('users', ['id' => $utama->id]);

        $this->delete(route('admin.admins.destroy', ['user' => $utamaLain->id]))
            ->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('users', ['id' => $utamaLain->id]);
    }

    public function test_validasi_buat_admin(): void
    {
        $this->loginSebagai($this->adminUtama());

        // Email sudah terdaftar (kapitalisasi berbeda pun ditolak).
        $this->post(route('admin.admins.store'), [
            'name' => 'Duplikat',
            'email' => 'Admin@LampungCare.local',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('email');

        // Kata sandi lemah ditolak aturan standar aplikasi.
        $this->post(route('admin.admins.store'), [
            'name' => 'Lemah',
            'email' => 'lemah@contoh.id',
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'lemah@contoh.id']);

        // Nama terlalu pendek ditolak.
        $this->post(route('admin.admins.store'), [
            'name' => 'A',
            'email' => 'a@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('name');
    }
}
