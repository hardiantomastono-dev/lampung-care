<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Test ADMIN_EMAIL configurable (ZIP #35) — AdminSeeder membaca
 * email admin dari env, memperbarui email akun admin yang sudah ada
 * bila berbeda, dan gagal fail-closed bila formatnya salah.
 *
 * Catatan: ADMIN_EMAIL dan ADMIN_PASSWORD tidak ada di .env workspace
 * VM ini, jadi test menyetel keduanya di dalam test (putenv + $_ENV
 * + $_SERVER) dan mengembalikannya sesudahnya — deterministik di
 * mesin mana pun (pola yang sama seperti DeploySecurityTest).
 */
class AdminSeederEmailTest extends TestCase
{
    use RefreshDatabase;

    private string $adminPasswordKuat = 'Kuat-Sekali-99!';

    private string $adminPasswordKuatLain = 'Lain-Juga-Kuat-88!';

    /** Nilai env asli, disimpan per kunci. */
    private array $envAsli = [];

    protected function tearDown(): void
    {
        $this->kembalikanEnv('ADMIN_EMAIL');
        $this->kembalikanEnv('ADMIN_PASSWORD');

        parent::tearDown();
    }

    /** Setel satu env (putenv + $_ENV + $_SERVER), simpan nilai lama. */
    private function setEnv(string $key, ?string $value): void
    {
        if (! array_key_exists($key, $this->envAsli)) {
            $this->envAsli[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    private function kembalikanEnv(string $key): void
    {
        if (! array_key_exists($key, $this->envAsli)) {
            return;
        }

        $asli = $this->envAsli[$key];

        if ($asli['env'] === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $asli['env'];
        }

        if ($asli['server'] === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $asli['server'];
        }

        if ($asli['getenv'] === false) {
            putenv($key);
        } else {
            putenv($key.'='.$asli['getenv']);
        }

        unset($this->envAsli[$key]);
    }

    // ------------------------------------------------------------------
    // Seeder memakai ADMIN_EMAIL dari env
    // ------------------------------------------------------------------

    public function test_seeder_memakai_admin_email_dari_env(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', 'admin@contoh.id');

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@contoh.id')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
        // Tidak ada akun lain dengan email bawaan.
        $this->assertNull(User::where('email', 'admin@lampungcare.local')->first());
        $this->assertSame(1, User::where('role', 'admin')->count());
    }

    public function test_seeder_memakai_email_bawaan_bila_admin_email_tidak_diisi(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', null);

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
    }

    // ------------------------------------------------------------------
    // Seeder memperbarui email akun admin yang sudah ada
    // ------------------------------------------------------------------

    public function test_seeder_memperbarui_email_akun_admin_yang_sudah_ada(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', null);
        $this->seed(AdminSeeder::class);

        // Ganti email lewat env, seed ulang.
        $this->setEnv('ADMIN_EMAIL', 'admin-baru@contoh.id');
        $this->seed(AdminSeeder::class);

        // Email lama hilang, email baru dipakai — tetap SATU akun admin.
        $this->assertNull(User::where('email', 'admin@lampungcare.local')->first());
        $admin = User::where('email', 'admin-baru@contoh.id')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->isAdmin());
        $this->assertSame(1, User::where('role', 'admin')->count());
        // Kata sandi TIDAK berubah.
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
    }

    public function test_seeder_memperbarui_email_yang_sudah_pernah_diganti(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', 'pertama@contoh.id');
        $this->seed(AdminSeeder::class);

        // Ganti lagi ke email ketiga, seed ulang — akun yang sama yang
        // diperbarui (ditemukan lewat role 'admin'), bukan akun baru.
        $this->setEnv('ADMIN_EMAIL', 'kedua@contoh.id');
        $this->seed(AdminSeeder::class);

        $this->assertNull(User::where('email', 'pertama@contoh.id')->first());
        $admin = User::where('email', 'kedua@contoh.id')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->isAdmin());
        $this->assertSame(1, User::count());
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
    }

    public function test_seeder_tidak_mengubah_email_bila_sudah_sama(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', 'tetap@contoh.id');
        $this->seed(AdminSeeder::class);
        $adminId = User::where('email', 'tetap@contoh.id')->firstOrFail()->id;

        // Seed ulang dengan email yang sama — akun yang sama, tanpa duplikat.
        $this->seed(AdminSeeder::class);

        $this->assertSame(1, User::count());
        $this->assertSame($adminId, User::where('email', 'tetap@contoh.id')->firstOrFail()->id);
    }

    // ------------------------------------------------------------------
    // Seeder gagal bila format ADMIN_EMAIL salah
    // ------------------------------------------------------------------

    public function test_seeder_gagal_bila_format_admin_email_salah(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', 'bukan-email');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/ADMIN_EMAIL tidak sah/');

        $this->seed(AdminSeeder::class);
    }

    public function test_seeder_gagal_bila_admin_email_kosong(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/ADMIN_EMAIL tidak sah/');

        $this->seed(AdminSeeder::class);
    }

    // ------------------------------------------------------------------
    // Kata sandi akun yang sudah ada tidak berubah
    // ------------------------------------------------------------------

    public function test_seeder_tidak_mengubah_kata_sandi_akun_yang_sudah_ada(): void
    {
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuat);
        $this->setEnv('ADMIN_EMAIL', null);
        $this->seed(AdminSeeder::class);

        // Seed ulang dengan ADMIN_PASSWORD yang BERBEDA — kata sandi
        // lama harus tetap yang dipakai (aturan lama, dipertahankan).
        $this->setEnv('ADMIN_PASSWORD', $this->adminPasswordKuatLain);
        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->assertNotNull($admin);
        $this->assertTrue(Hash::check($this->adminPasswordKuat, $admin->password));
        $this->assertFalse(Hash::check($this->adminPasswordKuatLain, $admin->password));
    }
}
