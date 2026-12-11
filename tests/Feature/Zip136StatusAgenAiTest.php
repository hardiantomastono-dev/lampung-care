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
 * ZIP #136: seksi Agen AI di Pengaturan (/admin/pengaturan) hanya
 * menampilkan STATUS sebagai badge mencolok + maskot badak.
 * - Teks panjang penjelasan kunci Gemini dibuang.
 * - Mode Gemini: badge hijau menyala (lc-ai-mode--gemini) + badak SENANG.
 * - Mode Aturan: badge kuning (lc-ai-mode--aturan) + badak MARAH.
 * - Kunci Gemini tidak pernah ditampilkan di halaman.
 */
class Zip136StatusAgenAiTest extends TestCase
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

    public function test_mode_aturan_tampil_badge_kuning_dengan_badak_tanpa_teks_panjang(): void
    {
        config(['services.gemini.key' => '']);
        $this->loginAdmin();

        $response = $this->get(route('admin.settings'));

        $response->assertOk();
        $response->assertSee('lc-ai-mode--aturan', false);
        $response->assertSee('Mode Aturan', false);
        $response->assertSee('images/badak-marah-avatar.webp', false);
        $response->assertDontSee('images/badak-senang-avatar.webp', false);
        $response->assertDontSee('lc-ai-mode--gemini', false);
        $response->assertDontSee('Kunci Gemini diatur lewat', false);
        $response->assertDontSee('GEMINI_API_KEY', false);
    }

    public function test_mode_gemini_tampil_badge_hijau_dengan_badak_dan_kunci_tidak_bocor(): void
    {
        config(['services.gemini.key' => 'kunci-rahasia-untuk-tes-saja']);
        $this->loginAdmin();

        $response = $this->get(route('admin.settings'));

        $response->assertOk();
        $response->assertSee('lc-ai-mode--gemini', false);
        $response->assertSee('Mode Gemini', false);
        $response->assertSee('images/badak-senang-avatar.webp', false);
        $response->assertDontSee('images/badak-marah-avatar.webp', false);
        $response->assertDontSee('lc-ai-mode--aturan', false);
        $response->assertDontSee('Kunci Gemini diatur lewat', false);
        $response->assertDontSee('kunci-rahasia-untuk-tes-saja', false);
        $response->assertDontSee('GEMINI_API_KEY', false);
    }

    public function test_aset_avatar_badak_ada_di_public(): void
    {
        $this->assertFileExists(public_path('images/badak-senang-avatar.webp'));
        $this->assertFileExists(public_path('images/badak-marah-avatar.webp'));
        $this->assertFileExists(public_path('images/badak-senang.webp'));
        $this->assertFileExists(public_path('images/badak-marah.jpg'));
    }
}
