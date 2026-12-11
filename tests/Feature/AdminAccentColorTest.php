<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Warna aksen dashboard admin (/admin/pengaturan):
 * - hanya admin yang bisa menyimpan (CSRF + middleware admin),
 * - hanya hex #RRGGBB yang sah,
 * - warna tersimpan diterapkan ke seluruh dashboard admin lewat
 *   CSS variable di layout admin; situs publik TIDAK berubah.
 */
class AdminAccentColorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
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

    public function test_admin_bisa_menyimpan_warna_aksen_yang_sah(): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame('#2563EB', Setting::accentColor());
        $this->assertDatabaseHas('settings', [
            'key' => 'accent_color',
            'value' => '#2563EB',
        ]);
    }

    public function test_warna_aksen_tersimpan_diterapkan_di_dashboard_admin(): void
    {
        Setting::set(Setting::ACCENT_COLOR_KEY, '#7C3AED');
        $this->loginAdmin();

        $response = $this->get('/admin');

        $response->assertOk();
        // Layout admin menimpa variabel aksen dengan nilai tersimpan.
        $response->assertSee('--lc-gold:#7C3AED', false);
        $response->assertSee('--lc-gold-bright:', false);
        // Nilai tersimpan benar-benar tersimpan (bukan cuma tampil).
        $this->assertSame('#7C3AED', Setting::accentColor());
    }

    public function test_dashboard_admin_memakai_hijau_gelap_bawaan_bila_belum_diatur(): void
    {
        $this->loginAdmin();

        $response = $this->get('/admin');

        $response->assertOk();
        $response->assertSee('--lc-gold:#1B4332', false);
    }

    public function test_halaman_pengaturan_menampilkan_preset_dan_warna_aktif(): void
    {
        $this->loginAdmin();

        $response = $this->get('/admin/pengaturan');

        $response->assertOk();
        $response->assertSee('Warna aksen');
        $response->assertSee('#1B4332', false);
        $response->assertSee('#C2185B', false);
        $response->assertSee('#E67E22', false);
        $response->assertSee('#2E8B74', false);
        $response->assertSee('#2563EB', false);
        $response->assertSee('#C9A227', false);
        $response->assertSee('#7C3AED', false);
    }

    #[DataProvider('warnaTidakSah')]
    public function test_warna_tidak_sah_ditolak_dan_tidak_tersimpan(string $nilai): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => $nilai,
        ]);

        $response->assertSessionHasErrors('accent_color');
        $this->assertSame('#1B4332', Setting::accentColor());
        $this->assertDatabaseMissing('settings', ['key' => 'accent_color']);
    }

    public static function warnaTidakSah(): array
    {
        return [
            'tanpa pagar' => ['C9A227'],
            'bukan hex' => ['red'],
            'hex 3 digit' => ['#C9A'],
            'hex 8 digit' => ['#1B4332FF'],
            'karakter liar' => ['#GGGGGG'],
            'kosong' => [''],
            'script injection' => ['#1B4332";background:url(javascript:alert(1))'],
        ];
    }

    public function test_warga_tidak_bisa_menyimpan_warna_aksen(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->loginWarga();

        $response = $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
        ]);

        $response->assertRedirect('/admin/login'); // ZIP #129: sesi warga ke Masuk Admin
        $this->assertSame('#1B4332', Setting::accentColor());
        $this->assertDatabaseMissing('settings', ['key' => 'accent_color']);
    }

    public function test_tamu_tidak_bisa_menyimpan_warna_aksen(): void
    {
        $response = $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
        ]);

        $response->assertRedirect('/admin/login');
        $this->assertDatabaseMissing('settings', ['key' => 'accent_color']);
    }

    public function test_situs_publik_tidak_terpengaruh_warna_aksen_admin(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Setting::set(Setting::ACCENT_COLOR_KEY, '#7C3AED');

        $response = $this->get('/');

        $response->assertOk();
        $response->assertDontSee('--lc-gold:#7C3AED', false);
        $response->assertDontSee('Warna aksen');
    }
}
