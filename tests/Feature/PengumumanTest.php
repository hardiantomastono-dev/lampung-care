<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\Pengumuman;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Pengumuman di beranda (ZIP #76, pilihan user batch-3 no 2).
 *
 * Admin memasang pengumuman dari /admin/pengumuman; yang aktif
 * tampil di beranda (maks. 5 terbaru), yang tidak aktif tidak.
 * Isi di-escape di beranda (tidak ada HTML mentah).
 */
class PengumumanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    protected function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        // EnsureAdmin menolak sesi admin tanpa stempel login
        // (admin_login_at) — actingAs tidak mengisinya.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    public function test_admin_bisa_membuat_pengumuman_lalu_tampil_di_beranda(): void
    {
        $this->loginAdmin();

        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Gotong Royong Bersih Desa',
            'body' => "Minggu, 14 Desember 2026 pukul 07.00 WIB.\nBawa peralatan masing-masing.",
            'is_active' => '1',
        ])->assertRedirect(route('admin.pengumuman.index'));

        $this->assertDatabaseHas('pengumuman', [
            'title' => 'Gotong Royong Bersih Desa',
            'is_active' => true,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Pengumuman')
            ->assertSee('Gotong Royong Bersih Desa')
            ->assertSee('Minggu, 14 Desember 2026 pukul 07.00 WIB.');
    }

    public function test_admin_bisa_mengubah_pengumuman(): void
    {
        $this->loginAdmin();

        $pengumuman = Pengumuman::create([
            'title' => 'Judul Lama',
            'body' => 'Isi lama.',
            'is_active' => true,
        ]);

        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'versi_pengumuman' => AdminController::versiPengumuman($pengumuman->fresh()),
            'title' => 'Imbauan Banjir',
            'body' => 'Waspada hujan deras malam ini.',
            'is_active' => '1',
        ])->assertRedirect(route('admin.pengumuman.index'));

        $this->assertDatabaseHas('pengumuman', [
            'id' => $pengumuman->id,
            'title' => 'Imbauan Banjir',
            'body' => 'Waspada hujan deras malam ini.',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Imbauan Banjir')
            ->assertDontSee('Judul Lama');
    }

    public function test_nonaktifkan_menghilangkan_dari_beranda_dan_aktifkan_memunculkan_lagi(): void
    {
        $this->loginAdmin();

        $pengumuman = Pengumuman::create([
            'title' => 'Jadwal Posyandu',
            'body' => 'Posyandu buka setiap tanggal 10.',
            'is_active' => true,
        ]);

        $this->get('/')->assertOk()->assertSee('Jadwal Posyandu');

        $this->post(route('admin.pengumuman.deactivate', $pengumuman))
            ->assertRedirect();
        $this->assertDatabaseHas('pengumuman', ['id' => $pengumuman->id, 'is_active' => false]);
        $this->get('/')->assertOk()->assertDontSee('Jadwal Posyandu');

        $this->post(route('admin.pengumuman.activate', $pengumuman))
            ->assertRedirect();
        $this->assertDatabaseHas('pengumuman', ['id' => $pengumuman->id, 'is_active' => true]);
        $this->get('/')->assertOk()->assertSee('Jadwal Posyandu');
    }

    public function test_pengumuman_tidak_aktif_tidak_tampil_di_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Pengumuman::create([
            'title' => 'Pengumuman Draf',
            'body' => 'Belum waktunya diumumkan.',
            'is_active' => false,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('Pengumuman Draf');
    }

    public function test_bila_tidak_ada_yang_aktif_beranda_tidak_merender_seksi_pengumuman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')
            ->assertOk()
            ->assertDontSee('<section class="pengumuman">', false)
            ->assertDontSee('<h3 class="sec">Pengumuman</h3>', false);
    }

    public function test_tamu_tidak_bisa_membuka_halaman_kelola_pengumuman(): void
    {
        $this->get(route('admin.pengumuman.index'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pengumuman.create'))->assertRedirect(route('admin.login'));
    }

    public function test_tamu_tidak_bisa_post_store_update_toggle(): void
    {
        $pengumuman = Pengumuman::create([
            'title' => 'Jadwal Siskamling',
            'body' => 'Ronda malam dimulai pukul 21.00.',
            'is_active' => true,
        ]);

        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Coba Masuk',
            'body' => 'Tidak boleh tersimpan.',
            'is_active' => '1',
        ])->assertRedirect(route('admin.login'));

        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'versi_pengumuman' => AdminController::versiPengumuman($pengumuman->fresh()),
            'title' => 'Coba Ubah',
            'body' => 'Tidak boleh berubah.',
            'is_active' => '1',
        ])->assertRedirect(route('admin.login'));

        $this->post(route('admin.pengumuman.deactivate', $pengumuman))
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('pengumuman', [
            'id' => $pengumuman->id,
            'title' => 'Jadwal Siskamling',
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('pengumuman', ['title' => 'Coba Masuk']);
    }

    public function test_input_html_script_tampil_ter_escape_di_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        Pengumuman::create([
            'title' => '<script>alert("judul")</script>',
            'body' => '<script>alert("isi")</script> dan <b>tebal</b>',
            'is_active' => true,
        ]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert("judul")</script>', $html);
        $this->assertStringNotContainsString('<script>alert("isi")</script>', $html);
        $this->assertStringNotContainsString('<b>tebal</b>', $html);
        // Bentuk ter-escape-nya harus ada (bukan hilang total).
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;tebal&lt;/b&gt;', $html);
    }

    public function test_halaman_kelola_admin_memuat_daftar_dan_nav_pengumuman(): void
    {
        $this->loginAdmin();

        Pengumuman::create([
            'title' => 'Pengumuman Uji',
            'body' => 'Isi uji.',
            'is_active' => true,
        ]);

        $this->get(route('admin.pengumuman.index'))
            ->assertOk()
            ->assertSee('Kelola Pengumuman')
            ->assertSee('Pengumuman Uji')
            ->assertSee('Aktif');
    }

    public function test_admin_bisa_menghapus_pengumuman_permanen_dengan_tombol_hapus(): void
    {
        $this->loginAdmin();

        $pengumuman = Pengumuman::create([
            'title' => 'Pengumuman Sekali Pakai',
            'body' => 'Akan dihapus permanen.',
            'is_active' => true,
        ]);

        $this->get(route('admin.pengumuman.index'))
            ->assertOk()
            ->assertSee('action="'.route('admin.pengumuman.destroy', $pengumuman).'"', false)
            ->assertSee('<input type="hidden" name="_method" value="DELETE">', false)
            ->assertSee('data-confirm="Hapus pengumuman', false)
            ->assertSee('aria-label="Hapus pengumuman Pengumuman Sekali Pakai permanen"', false)
            // ZIP #134: tombol X diganti tombol "Hapus" yang jelas.
            ->assertSee('class="btn btn-danger btn-sm"', false)
            ->assertSee('>Hapus</button>', false);

        // H19-r02: hapus permanen wajib konfirmasi kata sandi.
        $this->delete(route('admin.pengumuman.destroy', $pengumuman), [
            'current_password' => 'admin123',
        ])
            ->assertRedirect(route('admin.pengumuman.index'))
            ->assertSessionHas('success', 'Pengumuman "Pengumuman Sekali Pakai" berhasil dihapus permanen.');

        $this->assertDatabaseMissing('pengumuman', ['id' => $pengumuman->id]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'hapus_pengumuman',
            'detail' => 'Pengumuman Sekali Pakai',
        ]);
    }

    public function test_tamu_dan_warga_tidak_bisa_menghapus_pengumuman(): void
    {
                $pengumuman = Pengumuman::create([
            'title' => 'Jangan Dihapus Tamu',
            'body' => 'Hanya admin yang boleh menghapus.',
            'is_active' => true,
        ]);

        $this->delete(route('admin.pengumuman.destroy', $pengumuman))
            ->assertRedirect(route('admin.login'));

        // ZIP #129: sesi warga bukan sesi dashboard — ke Masuk Admin.
        $this->actingAs(User::factory()->create())
            ->delete(route('admin.pengumuman.destroy', $pengumuman))
            ->assertRedirect(route('admin.login'));

        $this->assertDatabaseHas('pengumuman', ['id' => $pengumuman->id]);
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'hapus_pengumuman']);
    }

    public function test_flash_halaman_pengumuman_tampil_sekali(): void
    {
        $this->loginAdmin();

        $html = $this->withSession([
            'success' => 'Pesan sukses unik ZIP87.',
            'error' => 'Pesan error unik ZIP87.',
        ])->get(route('admin.pengumuman.index'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'Pesan sukses unik ZIP87.'));
        $this->assertSame(1, substr_count($html, 'Pesan error unik ZIP87.'));
    }
}
