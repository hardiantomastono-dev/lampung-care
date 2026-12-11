<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZIP #135 — Pengaturan bagian Agen AI (laporan user 11 Des 13:46):
 * status mode tidak terlihat. Tambah status jelas: "Mode Gemini"
 * bila GEMINI_API_KEY ada, "Mode Aturan" bila tidak ada, plus
 * keterangan kapan mode berubah (isi/hapus kunci di .env lalu
 * restart serve). Kunci TIDAK pernah ditampilkan.
 */
class Zip135StatusAgenAiTest extends TestCase
{
    use RefreshDatabase;

    private function masukSebagaiAdminUtama(): void
    {
        $_ENV['ADMIN_PASSWORD'] = 'Kuat-Sekali-99!';
        $_SERVER['ADMIN_PASSWORD'] = 'Kuat-Sekali-99!';
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_tanpa_kunci_status_mode_aturan(): void
    {
        config(['services.gemini.key' => null]);
        $this->masukSebagaiAdminUtama();

        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('Mode Aturan')
            ->assertSee('aturan kata kunci')
            ->assertDontSee('Mode Gemini');
    }

    public function test_dengan_kunci_status_mode_gemini_dan_kunci_tidak_tampil(): void
    {
        config(['services.gemini.key' => 'kunci-rahasia-uji-123']);
        $this->masukSebagaiAdminUtama();

        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('Mode Gemini')
            ->assertSee('memakai Gemini')
            ->assertSee('restart')
            ->assertDontSee('kunci-rahasia-uji-123')
            ->assertDontSee('Mode Aturan</b>', false);
    }
}
