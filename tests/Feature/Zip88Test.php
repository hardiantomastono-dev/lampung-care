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
 * ZIP #88 (permintaan user 8 Des 16:47–16:51):
 * 1. Bug hapus permanen panel detail/drawer "ga berfungsi" — kata
 *    sandi salah/kosong gagal senyap karena error bag tidak dirender
 *    di halaman daftar (form drawer submit dari daftar). Kini flash
 *    error terlihat di semua halaman admin + handler data-confirm
 *    admin.js didelegasikan (ikut jalan di drawer).
 * 2. X dua tahap: X daftar utama (SEMUA status) menyembunyikan ke
 *    tab Tersembunyi; X di tab Tersembunyi menghapus permanen
 *    (konfirmasi + kata sandi admin).
 * 3. Nama admin "Ihsan Sanjaya": form Ubah Nama di Pengaturan +
 *    nama bawaan AdminSeeder.
 * 4. Flash dobel Kelola Cerita dihapus (pola ZIP #87).
 */
class Zip88Test extends TestCase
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

    // ------------------------------------------------------------------
    // 2 — X tahap 1: semua status bisa disembunyikan
    // ------------------------------------------------------------------

    public function test_x_daftar_utama_menyembunyikan_semua_status(): void
    {
        $this->loginAdmin();

        foreach ([
            Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN,
            Report::STATUS_TERUSKAN, Report::STATUS_SELESAI, Report::STATUS_TOLAK,
        ] as $status) {
            $report = $this->createReport(['status' => $status]);

            // Tombol X tampil di daftar utama untuk status ini.
            $this->get(route('admin.reports.index'))
                ->assertOk()
                ->assertSee('/admin/laporan/'.$report->id.'/sembunyikan', false);

            $this->post(route('admin.reports.hide', ['report' => $report->id]))
                ->assertRedirect()
                ->assertSessionHas('success');

            $this->assertTrue($report->fresh()->is_hidden, "status {$status} harus bisa disembunyikan");
            // Hilang dari daftar utama, muncul di tab Tersembunyi.
            // (GET pertama menghabiskan flash sukses yang memuat
            // kode lacaknya.)
            $this->get(route('admin.reports.index'));
            $this->get(route('admin.reports.index'))->assertDontSee($report->tracking_code);
            $this->get(route('admin.reports.index', ['hidden' => 1]))
                ->assertSee($report->tracking_code);
        }
    }

    public function test_tab_tersembunyi_memuat_x_hapus_permanen_dan_tampilkan_lagi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $report->forceFill(['is_hidden' => true])->save();

        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee('Tampilkan lagi')
            ->assertSee('lc-report-delete-btn', false)
            ->assertSee(route('admin.reports.destroy', ['report' => $report->id]), false)
            ->assertSee('name="current_password"', false)
            // X sembunyikan (tahap 1) tidak tampil di tab ini (R11-19).
            ->assertDontSee('lc-report-hide-btn', false);
    }

    // ------------------------------------------------------------------
    // 2 — X tahap 2: hapus permanen dari tab Tersembunyi
    // ------------------------------------------------------------------

    public function test_x_tersembunyi_kata_sandi_salah_ditolak_dan_error_terlihat(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU, 'title' => 'Laporan Uji Hapus Delapan Delapan']);
        $report->forceFill(['is_hidden' => true])->save();

        $this->loginAdmin();
        $this->from(route('admin.reports.index', ['hidden' => 1]))
            ->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => 'salah-salah',
            ])
            ->assertRedirect(route('admin.reports.index', ['hidden' => 1]))
            // Hunt 30 C-r12: flash saja, TANPA error bag
            // current_password (error bag itu menempel di form
            // ekspor CSV daftar laporan + pesan dobel).
            ->assertSessionDoesntHaveErrors('current_password')
            // Flash error yang dirender layout — terlihat admin.
            ->assertSessionHas('error', 'Kata sandi salah — laporan tidak dihapus.');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'hapus_laporan']);
    }

    public function test_x_tersembunyi_kata_sandi_benar_terhapus_audit_dan_hilang_dari_beranda(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Status diteruskan: judul tampil publik di beranda (judul
        // laporan belum diteruskan disembunyikan dari publik).
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Laporan Uji Hapus Beranda Delapan']);
        $report->forceFill(['is_hidden' => true])->save();

        // Tersembunyi dari daftar admin, tapi tetap tampil publik.
        $this->get('/')->assertOk()->assertSee('Laporan Uji Hapus Beranda Delapan');

        $this->loginAdmin();
        $this->from(route('admin.reports.index', ['hidden' => 1]))
            ->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => 'admin123',
            ])
            ->assertRedirect(route('admin.reports.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('reports', ['id' => $report->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'hapus_laporan']);
        // Hilang dari "Laporan Terbaru" beranda juga.
        $this->get('/')->assertOk()->assertDontSee('Laporan Uji Hapus Beranda Delapan');
    }

    // ------------------------------------------------------------------
    // 1 — regresi bug drawer: error kata sandi tidak lagi senyap
    // ------------------------------------------------------------------

    public function test_hapus_dari_daftar_kata_sandi_kosong_error_terlihat_bukan_senyap(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->loginAdmin();
        // Form drawer detail submit dari halaman daftar (referer =
        // daftar): sebelumnya redirect back() membawa error bag yang
        // tidak dirender daftar/dasbor — gagal tanpa pesan apa pun.
        $this->from(route('admin.reports.index'))
            ->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => '',
            ])
            ->assertRedirect(route('admin.reports.index'))
            // Hunt 30 C-r12: flash saja, tanpa error bag.
            ->assertSessionDoesntHaveErrors('current_password')
            ->assertSessionHas('error', 'Kata sandi wajib diisi untuk menghapus laporan permanen.');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
    }

    public function test_admin_js_data_confirm_didelegasikan_untuk_drawer(): void
    {
        $js = file_get_contents(base_path('public/js/admin.js'));

        // Delegasi klik: tombol data-confirm yang diimpor fetch ke
        // drawer sesudah halaman muat ikut terkonfirmasi.
        $this->assertStringContainsString("closest('[data-confirm]')", $js);
        // Delegasi submit: form aksi di drawer ikut cegah-kirim-ganda.
        $this->assertStringContainsString("document.addEventListener('submit'", $js);
    }

    // ------------------------------------------------------------------
    // 3 — nama admin
    // ------------------------------------------------------------------

    public function test_nama_bawaan_seeder_ihsan_sanjaya(): void
    {
        $this->assertSame(
            'Ihsan Sanjaya',
            User::where('email', 'admin@lampungcare.local')->first()->name
        );
    }

    public function test_ubah_nama_tersimpan_tampil_dan_tercatat_audit(): void
    {
        $this->loginAdmin();

        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('Halo, Ihsan Sanjaya!')
            ->assertSee('name="name"', false)
            ->assertSee(route('admin.settings.name'), false);

        $this->from(route('admin.settings'))
            ->post(route('admin.settings.name'), ['name' => 'Ihsan Sanjaya Baru'])
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('success');

        $this->assertSame(
            'Ihsan Sanjaya Baru',
            User::where('email', 'admin@lampungcare.local')->first()->name
        );
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ubah_nama_admin',
            'detail' => 'Ihsan Sanjaya → Ihsan Sanjaya Baru',
        ]);

        // Sidebar profil + sapaan mengikuti nama database.
        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('Halo, Ihsan Sanjaya Baru!');
    }

    public function test_ubah_nama_tidak_valid_ditolak(): void
    {
        $this->loginAdmin();

        foreach (['', 'A', 'Nama123', str_repeat('a', 101)] as $nama) {
            $this->from(route('admin.settings'))
                ->post(route('admin.settings.name'), ['name' => $nama])
                ->assertSessionHasErrors('name');
        }

        $this->assertSame(
            'Ihsan Sanjaya',
            User::where('email', 'admin@lampungcare.local')->first()->name
        );
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'ubah_nama_admin']);
    }

    // ------------------------------------------------------------------
    // 4 — flash Kelola Cerita tampil sekali
    // ------------------------------------------------------------------

    public function test_flash_cerita_tampil_sekali(): void
    {
        $this->loginAdmin();

        $html = $this->withSession(['success' => 'Cerita berhasil disimpan uji delapan'])
            ->get(route('admin.stories.index'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'Cerita berhasil disimpan uji delapan'));
    }
}
