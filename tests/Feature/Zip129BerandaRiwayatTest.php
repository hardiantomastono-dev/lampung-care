<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\NomorDarurat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// ZIP #129: masuk warga/demo mendarat Beranda; Riwayat satu kolom;
// peta selaras Laporan Terbaru; dashboard terpisah dari website;
// kelola nomor darurat; Bantuan halaman tersendiri tanpa header.
class Zip129BerandaRiwayatTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    private function admin(): User
    {
        return User::factory()->create([
            'email' => 'admin129@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
    }

    public function test_css_riwayat_satu_kolom_dan_peta_selaras_laporan(): void
    {
        $css = file_get_contents(public_path('css/public.css'));

        $this->assertStringContainsString('#v-riwayat>h3,#v-riwayat>.empty,#v-riwayat>section{width:min(560px,100%);margin-inline:auto}', $css);
        $this->assertStringContainsString('#v-riwayat>.empty{font-size:14px;line-height:1.65;letter-spacing:normal;transform:none}', $css);
        $this->assertStringContainsString('.main{align-items:stretch}', $css);
        $this->assertStringContainsString('.main>.map.dm,.main>.rep{display:flex;flex-direction:column;height:100%}', $css);
        $this->assertStringContainsString('.main>.map.dm .mp{flex:1 1 auto;height:auto;max-height:none;min-height:240px}', $css);
        $this->assertStringContainsString('.panduan-grid{grid-template-columns:repeat(3,1fr);gap:20px}', $css);
    }

    public function test_warga_login_buka_admin_ke_masuk_admin(): void
    {
        $warga = User::factory()->create(['email' => 'warga129@contoh.id']);

        $this->actingAs($warga)->get('/admin')->assertRedirect('/admin/login');
        $this->actingAs($this->admin(), 'admin')->get('/admin')->assertOk();
    }

    public function test_admin_kelola_nomor_darurat_tampil_publik(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->post('/admin/nomor-darurat', [
            'nama' => 'Puskesmas Sukadana',
            'nomor' => '0812-3456-7890',
            'keterangan' => 'Layanan 24 jam',
        ])->assertRedirect(route('admin.nomor-darurat.index'));

        $item = NomorDarurat::firstOrFail();
        $this->get('/darurat')->assertOk()
            ->assertSee('112')
            ->assertSee('Puskesmas Sukadana')
            ->assertSee('0812-3456-7890');

        $this->actingAs($admin, 'admin')->put('/admin/nomor-darurat/'.$item->id, [
            'nama' => 'Puskesmas Sukadana Baru',
            'nomor' => '0813-0000-1111',
            'keterangan' => '',
        ])->assertRedirect(route('admin.nomor-darurat.index'));
        $this->assertSame('Puskesmas Sukadana Baru', $item->fresh()->nama);

        $this->actingAs($admin, 'admin')->delete('/admin/nomor-darurat/'.$item->id, [
            'current_password' => self::SANDI,
        ])->assertRedirect(route('admin.nomor-darurat.index'));
        $this->assertSame(0, NomorDarurat::count());
        $this->assertSame(3, AdminAuditLog::whereIn('aksi', [
            'buat_nomor_darurat', 'ubah_nomor_darurat', 'hapus_nomor_darurat',
        ])->count());
    }

    public function test_bantuan_tanpa_header_website(): void
    {
        $this->get('/bantuan')->assertOk()
            ->assertSee('Cara Melapor')
            ->assertDontSee('aria-label="Navigasi utama"', false)
            ->assertDontSee('Laporkan Masalah')
            ->assertDontSee('aria-label="Navigasi bawah"', false);
    }
}
