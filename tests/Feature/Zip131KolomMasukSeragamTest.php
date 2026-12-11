<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #131 — laporan user 10 Des 20:51: kolom Masuk Admin tidak
 * seragam (kata sandi gelap terpisah kotak mata), dan email +
 * kata sandi terisi otomatis di form Masuk warga dan Masuk
 * Admin. Isi otomatis browser dimatikan, kolom kosong saat
 * halaman dibuka.
 * ZIP #134 mengoreksi nilai autocomplete kata sandi: "off" yang
 * dipakai #131 ternyata DIABAIKAN browser pada kolom kredensial,
 * jadi kata sandi tetap terisi otomatis — yang dipatuhi browser
 * adalah "new-password" (lihat Zip134PerbaikanTest).
 */
class Zip131KolomMasukSeragamTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    public function test_masuk_admin_tanpa_isi_otomatis(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('id="lcLockForm" method="POST"', false)
            ->assertSee('autocomplete="off" novalidate', false)
            ->assertSee('id="email" name="email" value="" required autocomplete="off"', false)
            ->assertSee('id="password" name="password" required autocomplete="new-password"', false)
            ->assertDontSee('autocomplete="current-password"', false);
    }

    public function test_masuk_warga_tanpa_isi_otomatis(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('id="loginForm" method="POST"', false)
            ->assertSee('id="loginEmail" name="email" value="" required autocomplete="off"', false)
            ->assertSee('id="loginPassword" name="password" required autocomplete="new-password"', false)
            ->assertDontSee('autocomplete="current-password"', false);
    }

    public function test_kolom_masuk_admin_seragam_di_css(): void
    {
        $css = file_get_contents(public_path('css/app.css'));

        // Email, kata sandi, bukti manusia satu warna solid sama,
        // cat isi-otomatis Chrome disamakan, mata transparan.
        $this->assertStringContainsString('.lc-lock-admin .lc-lock-field,', $css);
        $this->assertStringContainsString('background:#2e4f43', $css);
        $this->assertStringContainsString('-webkit-box-shadow:0 0 0 1000px #2e4f43 inset', $css);
        $this->assertStringContainsString('.lc-lock-admin .lc-lock-eye{background:transparent}', $css);
    }

    public function test_statistik_ikon_badge_dan_satu_baris_hp(): void
    {
        $blade = file_get_contents(resource_path('views/home.blade.php'));
        $css = file_get_contents(public_path('css/public.css'));

        // Badge kecil tiap kartu, bukan teks nempel sesudah label.
        $this->assertSame(4, substr_count($blade, '<span class="badge-demo stats-demo">DATA DEMO</span>'));
        $this->assertStringNotContainsString('· DATA DEMO', $blade);

        // Ikon hijau tampil, badge pojok kanan atas, HP satu baris.
        $this->assertStringContainsString('.stats .st .ic{display:grid', $css);
        $this->assertStringContainsString('.stats .st .stats-demo{position:absolute;top:8px;right:10px', $css);
        $this->assertStringContainsString('.stats{flex-wrap:nowrap;gap:6px}', $css);
    }

    public function test_dashboard_menghitung_demo_berlabel_sama_website(): void
    {
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();
        $this->createReport(['is_demo' => true, 'status' => Report::STATUS_TERUSKAN]);
        $this->createReport(['is_demo' => true, 'status' => Report::STATUS_SELESAI]);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        $response = $this->get('/admin')->assertOk();
        $response->assertViewHas('statsIsDemo', true);
        $this->assertSame(1, $response->viewData('stats')['diteruskan']);
        $this->assertSame(1, $response->viewData('stats')['selesai']);
        $this->assertSame(5, substr_count($response->getContent(), 'badge-demo adm-stat-demo'));
        $response->assertSee('menghitung laporan contoh berlabel DATA DEMO, sama seperti website');
    }

    public function test_form_darurat_dan_pengumuman_selaras_dashboard(): void
    {
        $darurat = file_get_contents(resource_path('views/admin/nomor-darurat/form.blade.php'));
        $pengumuman = file_get_contents(resource_path('views/admin/pengumuman/form.blade.php'));
        $css = file_get_contents(public_path('css/app.css'));
        $js = file_get_contents(public_path('js/nomor-darurat-validate.js'));

        $this->assertStringContainsString('form-card form-card--darurat', $darurat);
        $this->assertStringContainsString('novalidate', $darurat);
        $this->assertStringContainsString('lc-field-ikon', $darurat);
        $this->assertStringContainsString('form-card form-card--pengumuman', $pengumuman);
        $this->assertStringContainsString('.form-card--darurat{max-width:520px', $css);
        $this->assertStringContainsString('background:#fbf8ef', $css);
        $this->assertStringContainsString('lc-goyang', $js);
        $this->assertStringContainsString('is-invalid', $js);
    }

    public function test_bersihkan_audit_hanya_admin_utama(): void
    {
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();
        \App\Models\AdminAuditLog::catat(1, 'masuk_admin');
        \App\Models\AdminAuditLog::catat(1, 'keluar_admin');

        // Peran lain (Pengamat, boleh lihat audit): tombol tidak
        // tampil dan POST ditolak server-side, catatan utuh.
        $pengamat = User::factory()->create();
        $pengamat->forceFill(['role' => 'admin', 'peran' => User::PERAN_PENGAMAT, 'is_super_admin' => false, 'email_verified_at' => now(), 'must_change_password' => false])->save();
        $this->actingAs($pengamat, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
        $this->get('/admin/audit-log')->assertOk()->assertDontSee('>Bersihkan</button>', false);
        $this->post(route('admin.audit-log.bersihkan'))->assertForbidden();
        $this->assertSame(2, \App\Models\AdminAuditLog::count());

        // Admin Utama: tombol tampil, catatan lama bersih (tersisa
        // satu jejak pembersihannya sendiri).
        $this->flushSession();
        $utama = User::where('email', 'admin@lampungcare.local')->first();
        $utama->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($utama, 'admin');
        $this->withSession(['admin_login_at' => now()->addMinute()->timestamp]);
        $this->get('/admin/audit-log')->assertOk()->assertSee('>Bersihkan</button>', false);
        $this->post(route('admin.audit-log.bersihkan'))->assertRedirect(route('admin.audit-log'));
        $this->assertSame(1, \App\Models\AdminAuditLog::count());
        $this->assertSame('bersihkan_riwayat_audit', \App\Models\AdminAuditLog::first()->aksi);
    }

    public function test_form_staf_berwarna_dan_bergetar(): void
    {
        $blade = file_get_contents(resource_path('views/admin/admins/index.blade.php'));
        $this->assertStringContainsString('form-card form-card--staf lc-validasi-getar', $blade);
        $this->assertStringContainsString('novalidate', $blade);
        $this->assertGreaterThanOrEqual(6, substr_count($blade, 'lc-field-ikon'));
    }
}
