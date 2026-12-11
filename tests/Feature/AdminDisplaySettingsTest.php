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
 * Seksi "Tampilan" halaman Pengaturan (/admin/pengaturan):
 * - 7 preset warna aksen demo (hijau gelap bawaan) bisa disimpan,
 * - Glass frost (0–100) tersimpan di tabel settings key-value dan
 *   diterapkan ke panel kaca lewat --lc-glass-blur,
 * - hanya admin yang bisa menyimpan (CSRF + middleware admin),
 * - urutan + teks seksi mengikuti demo (Warna dan kaca, Glass frost,
 *   Gerakan: Reduce motion + Animasi intro / Replay).
 */
class AdminDisplaySettingsTest extends TestCase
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

    #[DataProvider('tujuhPreset')]
    public function test_admin_bisa_menyimpan_setiap_preset_demo(string $warna): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => $warna,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame($warna, Setting::accentColor());
    }

    public static function tujuhPreset(): array
    {
        return [
            'hijau gelap' => ['#1B4332'],
            'magenta' => ['#C2185B'],
            'oranye' => ['#E67E22'],
            'teal' => ['#2E8B74'],
            'biru' => ['#2563EB'],
            'emas' => ['#C9A227'],
            'ungu' => ['#7C3AED'],
        ];
    }

    #[DataProvider('nilaiFrostSah')]
    public function test_admin_bisa_menyimpan_glass_frost(int $nilai): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/glass-frost', [
            'glass_frost' => $nilai,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSame($nilai, Setting::glassFrost());
        $this->assertDatabaseHas('settings', [
            'key' => 'glass_frost',
            'value' => (string) $nilai,
        ]);
    }

    public static function nilaiFrostSah(): array
    {
        return [
            'nol (panel jernih)' => [0],
            'setengah' => [50],
            'penuh (bawaan)' => [100],
        ];
    }

    #[DataProvider('nilaiFrostSah')]
    public function test_glass_frost_tersimpan_diterapkan_ke_panel_kaca(int $nilai): void
    {
        Setting::set(Setting::GLASS_FROST_KEY, (string) $nilai);
        $this->loginAdmin();

        $response = $this->get('/admin');

        $response->assertOk();
        // 0% -> 0px, 50% -> 9px, 100% -> 18px.
        $response->assertSee('--lc-glass-blur:'.Setting::glassBlurPx().'px', false);
    }

    public function test_glass_frost_bawaan_100_diterapkan_bila_belum_diatur(): void
    {
        $this->loginAdmin();

        $response = $this->get('/admin');

        $response->assertOk();
        $this->assertSame(100, Setting::glassFrost());
        $response->assertSee('--lc-glass-blur:18px', false);
    }

    public function test_halaman_pengaturan_memuat_indikator_tersimpan_reduce_motion_dan_contoh_glass_frost(): void
    {
        // Reduce motion memang tanpa tombol Simpan (tersimpan otomatis
        // ke localStorage) — tapi harus ada umpan balik "Tersimpan"
        // saat digeser (2026-12-07). Contoh glass frost (2026-12-07)
        // memakai variabel --lc-glass-blur yang sama dengan panel
        // sungguhan, jadi pratinjau live dan nilai tersimpan selalu
        // sama.
        $this->loginAdmin();

        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('id="lc-reduce-saved"', false)
            ->assertSee('lc-frost-preview', false)
            ->assertSee('Contoh panel kaca');
    }

    #[DataProvider('nilaiFrostTidakSah')]
    public function test_glass_frost_tidak_sah_ditolak_dan_tidak_tersimpan(mixed $nilai): void
    {
        $this->loginAdmin();

        $response = $this->post('/admin/pengaturan/glass-frost', [
            'glass_frost' => $nilai,
        ]);

        $response->assertSessionHasErrors('glass_frost');
        $this->assertSame(100, Setting::glassFrost());
        $this->assertDatabaseMissing('settings', ['key' => 'glass_frost']);
    }

    public static function nilaiFrostTidakSah(): array
    {
        return [
            'di bawah nol' => [-1],
            'di atas seratus' => [101],
            'bukan angka' => ['abc'],
            'desimal' => ['12.5'],
            'kosong' => [''],
        ];
    }

    public function test_warga_tidak_bisa_menyimpan_glass_frost(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->loginWarga();

        $response = $this->post('/admin/pengaturan/glass-frost', [
            'glass_frost' => 50,
        ]);

        $response->assertRedirect('/admin/login'); // ZIP #129: sesi warga ke Masuk Admin
        $this->assertSame(100, Setting::glassFrost());
        $this->assertDatabaseMissing('settings', ['key' => 'glass_frost']);
    }

    public function test_tamu_tidak_bisa_menyimpan_glass_frost(): void
    {
        $response = $this->post('/admin/pengaturan/glass-frost', [
            'glass_frost' => 50,
        ]);

        $response->assertRedirect('/admin/login');
        $this->assertDatabaseMissing('settings', ['key' => 'glass_frost']);
    }

    public function test_halaman_pengaturan_menampilkan_seksi_tampilan_sesuai_demo(): void
    {
        $this->loginAdmin();

        $response = $this->get('/admin/pengaturan');

        $response->assertOk();
        $response->assertSee('Tampilan');
        $response->assertSee('Warna dan kaca');
        $response->assertSee('Warna aksen');
        // Hunt 30 C-r01: teks panel membedakan swatch simpan
        // otomatis vs warna bebas lewat tombol Simpan.
        $response->assertSee('Dipakai untuk sidebar, kartu hero, sorotan, dan logo. Ketuk satu warna contoh — seluruh dashboard berubah seketika dan warna itu tersimpan otomatis. Warna bebas di bawah baru tersimpan sesudah tombol Simpan Warna Aksen ditekan.');
        $response->assertSee('Glass frost');
        $response->assertSee('Seberapa buram latar di balik panel kaca');
        $response->assertSee('Gerakan');
        $response->assertSee('Animasi dan kedalaman');
        $response->assertSee('Reduce motion');
        $response->assertSee('Mematikan animasi intro, panel yang tersusun masuk, dan angka odometer. Pengaturan sistem perangkat Anda juga dihormati.');
        $response->assertSee('Animasi intro');
        $response->assertSee('Lihat lagi dashboard menyusun dirinya sendiri dari layar gelap.');
        $response->assertSee('Putar Ulang Intro');
    }

    public function test_situs_publik_tidak_terpengaruh_glass_frost_admin(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Setting::set(Setting::GLASS_FROST_KEY, '0');

        $response = $this->get('/');

        $response->assertOk();
        $response->assertDontSee('--lc-glass-blur:0px', false);
        $response->assertDontSee('Glass frost');
    }
}
