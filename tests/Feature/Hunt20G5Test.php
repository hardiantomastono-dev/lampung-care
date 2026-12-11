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
 * Hunt 20 G5 (r27 layout tengah, r28 aksesibilitas, r29 istilah):
 * - r27: .container halaman error ber-padding inline; .lc-form-narrow
 *   Pengaturan di tengah; judul kartu clamp 2 baris punya atribut
 *   title judul penuh; legenda peta admin jujur soal tumpang tindih
 *   warna status/urgensi.
 * - r28: intro tidak aria-hidden (tombol Lewati fokusabel), target
 *   sentuh >= 44px (X pengosong, tombol mata, chip, zoom peta), alt
 *   avatar badak jujur, alt QR tanpa kode rahasia, form Buat Admin
 *   Baru punya tombol mata.
 * - r29: satu istilah Cerita Warga + Dasbor di semua permukaan,
 *   sapaan Anda (bukan -mu), teks OTP email admin diluruskan,
 *   retensi audit bersyarat penjadwal.
 */
class Hunt20G5Test extends TestCase
{
    use RefreshDatabase;

    /**
     * Bootstrap dari folder tes ini sendiri (bukan inferBasePath
     * composer): di worktree ZIP #97 vendor adalah symlink ke repo
     * utama, sehingga inferBasePath menunjuk repo utama dan view/CSS
     * yang diuji bukan milik worktree. Di repo utama jalur ini sama
     * persis dengan bawaan.
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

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

    private function berkas(string $path): string
    {
        return file_get_contents(base_path($path));
    }

    // ---- r27 -------------------------------------------------------

    // ZIP #101: form Pengaturan rata kiri sejajar judul (laporan
    // user "ubah kata sandi ko ditengah") — menggantikan tengah
    // H20-r27.
    public function test_css_container_error_berpadding_dan_form_narrow_rata_kiri(): void
    {
        $publik = $this->berkas('public/css/public.css');
        $this->assertStringContainsString('.container{max-width:1240px;margin:0 auto;padding-inline:16px', $publik);
        $this->assertStringContainsString('@media(min-width:861px){.container{padding-inline:24px}}', $publik);

        $admin = $this->berkas('public/css/app.css');
        $this->assertMatchesRegularExpression('/\.lc-form-narrow \{[^}]*margin-inline: 0;[^}]*text-align: left;/s', $admin);
    }

    public function test_judul_kartu_clamp_punya_title_penuh_dan_legenda_jujur(): void
    {
        $kartu = $this->berkas('resources/views/partials/report-card.blade.php');
        $this->assertStringContainsString('class="card-title" href="{{ $detailUrl }}" title="{{ $judulTampil }}"', $kartu);

        $legenda = $this->berkas('resources/views/partials/admin-map-legend.blade.php');
        $this->assertStringContainsString('Mendesak / Baru (selain Selesai/Ditolak)', $legenda);
        $this->assertStringContainsString('Menunggu / Proses / Diteruskan (tidak mendesak)', $legenda);
        $this->assertStringContainsString('Selesai (termasuk yang mendesak)', $legenda);
        $this->assertStringContainsString('Ditolak (termasuk yang mendesak)', $legenda);
    }

    // ---- r28 -------------------------------------------------------

    public function test_intro_tidak_aria_hidden_tetapi_tombol_lewati_berlabel(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        foreach (['resources/views/layouts/app.blade.php', 'resources/views/layouts/admin.blade.php'] as $layout) {
            $html = $this->berkas($layout);
            $this->assertStringNotContainsString('id="lc-intro" aria-hidden="true"', $html, $layout);
            $this->assertStringContainsString('id="lc-intro-skip" aria-label="Lewati animasi pembuka"', $html, $layout);
        }

        // Render publik: tombol Lewati tidak berada di subtree aria-hidden.
        $this->get(route('track.index'))
            ->assertOk()
            ->assertSee('id="lc-intro"', false)
            ->assertDontSee('id="lc-intro" aria-hidden="true"', false)
            ->assertSee('aria-label="Lewati animasi pembuka"', false);
    }

    public function test_target_sentuh_minimal_44px(): void
    {
        $admin = $this->berkas('public/css/app.css');
        // X pengosong Pengaturan (dulu 30px).
        $this->assertMatchesRegularExpression('/\.clear-input\{[^}]*width:44px;height:44px/', $admin);
        // Tombol mata admin (dulu ±26px).
        $this->assertMatchesRegularExpression('/\.pw-wrap>\.toggle-pw\{[^}]*width:44px;height:44px/', $admin);
        // Zoom peta admin (dulu 38px).
        $this->assertMatchesRegularExpression('/\.adm-map \.zc button \{\s*width: 44px;\s*height: 44px;/', $admin);

        $publik = $this->berkas('public/css/public.css');
        // Tombol mata publik (pw-wrap + auth).
        $this->assertMatchesRegularExpression('/\.pw-wrap>\.toggle-pw\{[^}]*width:44px;height:44px/', $publik);
        // ZIP #106: tombol mata auth warga = .lc-lock-eye di app.css.
        $this->assertMatchesRegularExpression('/\.lc-lock-eye \{[^}]*width: 44px;\s*height: 44px;/s', $admin);
        // Chip status publik + zoom peta publik.
        $this->assertStringContainsString('.chip{display:inline-flex;align-items:center;min-height:44px}', $publik);
        $this->assertStringContainsString('.zc button{width:44px;height:44px}', $publik);
    }

    public function test_alt_avatar_badak_dan_alt_qr_tanpa_kode(): void
    {
        $layout = $this->berkas('resources/views/layouts/admin.blade.php');
        $this->assertStringContainsString('alt="Ilustrasi badak, avatar bawaan akun {{ $namaAdmin }}"', $layout);
        // ZIP #101: foto profil unggahan admin tampil di sidebar
        // bila ada (alt jujur "Foto profil <nama>"); avatar badak
        // tetap bawaan bila belum ada foto.
        $this->assertStringContainsString('alt="Foto profil {{ $namaAdmin }}"', $layout);

        $qr = $this->berkas('resources/views/partials/track-qr.blade.php');
        $this->assertStringContainsString('alt="Kode QR untuk melacak laporan Anda"', $qr);
        $this->assertStringNotContainsString('alt="Kode QR untuk melacak laporan {{ $code }}"', $qr);
    }

    public function test_form_buat_admin_baru_punya_tombol_mata(): void
    {
        $this->loginAdmin();

        $html = $this->get(route('admin.admins.index'))->assertOk()->getContent();
        foreach (['admin_password', 'admin_password_confirmation', 'admin_current_password'] as $id) {
            $this->assertStringContainsString('class="toggle-pw" data-target="'.$id.'"', $html, $id);
        }
    }

    // ---- r29 -------------------------------------------------------

    public function test_istilah_cerita_warga_dan_dashboard_konsisten(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views'))
        );
        foreach ($iterator as $berkas) {
            if (! $berkas->isFile() || ! str_ends_with($berkas->getFilename(), '.blade.php')) {
                continue;
            }
            $file = $berkas->getPathname();
            $isi = file_get_contents($file);
            $this->assertStringNotContainsString('Cerita Masyarakat', $isi, $file);
            $this->assertStringNotContainsString('Ruang Kendali', $isi, $file);
            // ZIP #103 (perintah user 9 Des: "pake dashboard"):
            // istilah tampilnya Dashboard, bukan Dasbor.
            $this->assertStringNotContainsStringIgnoringCase('dasbor', $isi, $file);
        }

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Dashboard <em>Lampung Timur</em>', false)
            ->assertSee('<span>Dashboard</span>', false)
            ->assertSee('Cerita Lampung Care')
            ->assertDontSee('Dasbor');
    }

    public function test_sapaan_anda_bukan_mu_dan_teks_otp_admin_lurus(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get(route('track.index'))
            ->assertOk()
            ->assertSee('Lihat laporan Anda di')
            ->assertDontSee('laporanmu');

        $this->loginAdmin();
        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('admin masuk tanpa kode verifikasi')
            ->assertDontSee('tanpa kode OTP')
            ->assertDontSee('menerima kode OTP')
            ->assertSee('Kelola Cerita Lampung Care')
            ->assertSee('Pengaturan sistem perangkat Anda juga dihormati');
    }

    public function test_retensi_audit_bersyarat_penjadwal(): void
    {
        $this->loginAdmin();
        $this->get(route('admin.audit-log'))
            ->assertOk()
            ->assertSee('dihapus otomatis setiap hari bila penjadwal server (schedule:run) berjalan');
    }
}
