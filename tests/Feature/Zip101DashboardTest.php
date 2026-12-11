<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #101 — DASHBOARD (laporan user 8–9 Des):
 *
 * 1. Scroll sidebar dipertahankan antar-halaman: JS eksternal
 *    admin.js (dimuat layout dasbor) menyimpan posisi scroll
 *    sidebar ke sessionStorage dan memulihkannya saat halaman
 *    berikutnya dimuat; menu aktif digeser terlihat bila belum
 *    ada posisi tersimpan.
 * 2. Klik menu "Laporan" membuka daftar Laporan (bukan reload
 *    balik ke dashboard): href sidebar = /admin/laporan?antrean=1
 *    dan GET-nya sebagai Admin Utama 200 berisi "Daftar Laporan"
 *    + laporan antrean. Peran tanpa hak tetap tertolak di route
 *    bergerbang peran (aturan Hunt 20 tidak dilonggarkan).
 * 3. Form Pengaturan rata kiri: .lc-form-narrow di bundle app.css
 *    margin-inline:0 + text-align:left (bukan auto/tengah),
 *    sejajar judul panel.
 * 4. Foto profil admin: form unggah di Pengaturan, placeholder
 *    inisial sebelum ada foto, unggah tersimpan bersih di disk
 *    privat avatars/, tampil di Profil Admin + sidebar lewat
 *    route milik sendiri, ganti foto menghapus file lama, file
 *    bukan gambar ditolak, tamu tidak bisa mengambil foto.
 *
 * Verifikasi render: HTML hasil GET sebagai Admin Utama + bundle
 * CSS/JS yang dimuat layout.
 */
class Zip101DashboardTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI_UTAMA = 'AdminUtama#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        $this->seed(AdminSeeder::class);

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make(self::SANDI_UTAMA)]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function loginSebagai(User $user): void
    {
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_klik_menu_laporan_membuka_daftar_laporan_bukan_dashboard(): void
    {
        $laporan = $this->createReport(['title' => 'Laporan antrean ZIP101']);
        $this->loginSebagai($this->adminUtama());

        // Href menu Laporan di sidebar persis daftar antrean.
        $dashboard = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('admin.reports.index', ['antrean' => 1]).'"', $dashboard);
        $this->assertMatchesRegularExpression(
            '/<a class="lc-nav-item[^"]*" href="[^"]*\/admin\/laporan\?antrean=1"/',
            $dashboard
        );

        // GET tujuan menu itu: 200 halaman daftar, bukan redirect
        // ke dashboard, dan laporan antrean tampil.
        $this->get(route('admin.reports.index', ['antrean' => 1]))
            ->assertOk()
            ->assertSee('Daftar Laporan')
            ->assertSee('Laporan antrean ZIP101');

        // Tanpa parameter antrean pun daftar terbuka.
        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee('Daftar Laporan');
    }

    public function test_scroll_sidebar_dipulihkan_dari_session_storage(): void
    {
        $this->loginSebagai($this->adminUtama());

        // Layout dasbor memuat JS eksternal admin.js (CSP tanpa
        // unsafe-inline — pemulih scroll tidak boleh inline).
        $html = $this->get(route('admin.settings'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<script src="[^"]*js\/admin\.js[^"]*" defer><\/script>/', $html);
        $this->assertStringContainsString('id="lc-sidebar"', $html);

        // Hunt 21 r14: kunci scroll PER AKUN admin
        // ('lc-sidebar-scroll:<id>' dari data-admin-id sidebar) —
        // posisi akun sebelumnya tidak dipakai akun berikutnya.
        $this->assertMatchesRegularExpression('/id="lc-sidebar"[^>]*data-admin-id="\d+"/', $html);
        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("var sidebarScrollKey = 'lc-sidebar-scroll:' + sidebarAdminId", $js);
        $this->assertStringContainsString("sidebar.getAttribute('data-admin-id')", $js);
        $this->assertStringContainsString('window.sessionStorage.getItem(sidebarScrollKey)', $js);
        $this->assertStringContainsString('sidebar.scrollTop = parseInt(sidebarScrollSaved, 10)', $js);
        $this->assertStringContainsString('window.sessionStorage.setItem(sidebarScrollKey, String(sidebar.scrollTop))', $js);
        // Cadangan tanpa posisi tersimpan: menu aktif terlihat.
        $this->assertStringContainsString("sidebar.querySelector('.lc-nav-item.is-active')", $js);
    }

    public function test_form_pengaturan_rata_kiri_di_bundle_css(): void
    {
        $this->loginSebagai($this->adminUtama());

        $html = $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('Ubah Email')
            ->assertSee('Ubah Kata Sandi')
            ->getContent();
        // Ketiga form Pengaturan memakai .lc-form-narrow.
        $this->assertSame(3, substr_count($html, 'class="lc-form-narrow"'));

        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression(
            '/\.lc-form-narrow \{[^}]*margin-inline: 0;[^}]*text-align: left;/s',
            $css
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\.lc-form-narrow \{[^}]*margin-inline: auto;/s',
            $css
        );
    }

    public function test_foto_profil_unggah_tampil_dan_ganti_menghapus_lama(): void
    {
        Storage::fake('foto');
        $admin = $this->adminUtama();
        $this->loginSebagai($admin);

        // Belum ada foto: placeholder inisial + form unggah tampil,
        // route foto 404.
        $html = $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('lc-profile-photo-placeholder', false)
            ->assertSee('Unggah Foto Profil')
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('id="profile_photo" name="photo"', false)
            ->getContent();
        $this->assertStringNotContainsString('lc-profile-photo-img', $html);
        $this->get(route('admin.settings.photo.show'))->assertNotFound();

        // Unggah foto pertama.
        $this->post(route('admin.settings.photo'), [
            'photo' => UploadedFile::fake()->image('profil.jpg', 300, 300),
        ])->assertRedirect()->assertSessionHas('success');

        $admin->refresh();
        $this->assertNotNull($admin->photo_path);
        $this->assertStringStartsWith('avatars/', $admin->photo_path);
        Storage::disk('foto')->assertExists($admin->photo_path);
        $pathPertama = $admin->photo_path;

        // Tampil di Profil Admin + sidebar, route menyajikan gambar.
        $html = $this->get(route('admin.settings'))->assertOk()->getContent();
        $this->assertStringContainsString('class="lc-profile-photo-img" src="'.route('admin.settings.photo.show').'"', $html);
        $this->assertStringContainsString('Ganti Foto Profil', $html);
        $this->assertStringContainsString('class="lc-avatar" src="'.route('admin.settings.photo.show').'"', $html);
        $this->get(route('admin.settings.photo.show'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        // Ganti foto: file lama terhapus, path baru tersimpan.
        $this->post(route('admin.settings.photo'), [
            'photo' => UploadedFile::fake()->image('profil-baru.png', 300, 300),
        ])->assertRedirect()->assertSessionHas('success');

        $admin->refresh();
        $this->assertNotSame($pathPertama, $admin->photo_path);
        Storage::disk('foto')->assertMissing($pathPertama);
        Storage::disk('foto')->assertExists($admin->photo_path);
        $this->get(route('admin.settings.photo.show'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        // Tercatat di audit.
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'ubah_foto_profil_admin',
        ]);
    }

    public function test_foto_profil_bukan_gambar_ditolak_dan_tamu_tidak_bisa_ambil(): void
    {
        Storage::fake('foto');
        $admin = $this->adminUtama();
        $this->loginSebagai($admin);

        $this->post(route('admin.settings.photo'), [
            'photo' => UploadedFile::fake()->create('jahat.php', 10, 'application/x-php'),
        ])->assertSessionHasErrors('photo');

        $this->assertNull($admin->fresh()->photo_path);
        $this->assertSame([], Storage::disk('foto')->allFiles('avatars'));

        // Tamu (tanpa login admin) tidak bisa mengambil foto profil.
        auth('admin')->logout();
        $this->get(route('admin.settings.photo.show'))->assertRedirect(route('admin.login'));
    }
}
