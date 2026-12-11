<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #93 — layout tengah + semua laporan tampilan user 8 Des 2026
 * malam (10 item). Tes ini mengunci penanda markup/CSS/JS yang bisa
 * dibuktikan server-side; geometri piksel diverifikasi visual.
 */
class Zip93LayoutTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_tombol_mata_hapus_permanen_di_tersembunyi_dan_detail(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $report->forceFill(['is_hidden' => true])->save();
        $this->loginAdmin();

        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee('id="hapus-password-'.$report->id.'"', false)
            ->assertSee('data-target="hapus-password-'.$report->id.'"', false);

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('data-target="hapus_current_password"', false);

        // Delegasi klik: tombol mata di drawer detail (HTML dimuat
        // belakangan) tetap berfungsi.
        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("closest('.toggle-pw')", $js);
    }

    public function test_x_pengosong_kolom_teks_pengaturan(): void
    {
        $this->loginAdmin();

        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('data-clear-target="admin_name"', false)
            ->assertSee('data-clear-target="email_baru"', false)
            ->assertSee('aria-label="Kosongkan kolom nama"', false)
            ->assertSee('aria-label="Kosongkan kolom email baru"', false);

        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("closest('.clear-input')", $js);
        $this->assertStringContainsString('btn.hidden = input.value', $js);
    }

    public function test_spacing_lacak_dan_riwayat_memakai_kelas_yang_sama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get(route('track.index'))
            ->assertOk()
            ->assertSee('class="hint form-followup"', false)
            ->assertSee('Punya nomor WhatsApp yang dipakai saat melapor?');

        $this->get(route('riwayat.index'))
            ->assertOk()
            ->assertSee('class="hint form-followup"', false)
            ->assertSee('Belum punya kode lacak?');
    }

    public function test_css_layout_tengah_kartu_cerita_legenda_dan_spacing(): void
    {
        $public = file_get_contents(public_path('css/public.css'));
        foreach ([
            '.pg>*:not(.btn-back){width:min(1240px,100%);margin-inline:auto}',
            '.stats,.main,.pengumuman,.sukses{width:min(1240px,calc(100% - 48px));margin-inline:auto}',
            '.rg{grid-template-columns:repeat(2,minmax(0,1fr));align-items:stretch}',
            '.suk-grid{grid-template-columns:repeat(2,minmax(0,1fr));max-width:none}',
            '.suk-grid--single{grid-template-columns:minmax(0,1fr);max-width:760px;margin-inline:auto}',
            '.map>.hint{margin:0;padding:9px 14px 12px;background:#16301f;color:#dcebd6;line-height:1.55}',
            '.form-followup{margin-top:18px}',
            '.panduan-link{font-size:13px;color:#5c6a60;margin:6px 0 24px;line-height:1.55}',
        ] as $rule) {
            $this->assertStringContainsString($rule, $public);
        }

        // ZIP #106: 04-auth.css sengaja kosong; gaya auth warga pindah
        // ke .lc-lock di bundle app.css (gaya Masuk Admin).
        $auth = file_get_contents(public_path('css/public/04-auth.css'));
        $this->assertStringContainsString('SENGAJA KOSONG sejak ZIP #106', $auth);

        $admin = file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString('.form-card{margin-inline:auto}', $admin);
        $this->assertStringContainsString('.lc-report-delete{display:inline-flex', $admin);
        $this->assertStringContainsString('.clear-input[hidden]{display:none}', $admin);
    }
}
