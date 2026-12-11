<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 23-C kejujuran UI/teks (S2-S7, r01-r08; S1 label publik
 * "Diteruskan" TIDAK diubah — keputusan user) + A-r06 surat.
 */
class Hunt23KejujuranTest extends TestCase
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

    private function loginAdmin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin;
    }

    private function buatStaf(string $peran): User
    {
        $staf = User::factory()->create();
        $staf->forceFill([
            'role' => 'admin',
            'peran' => $peran,
            'is_super_admin' => false,
            'email_verified_at' => now(),
        ])->save();
        $this->actingAs($staf, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf;
    }

    public function test_s2_teks_qr_lacak_jujur_tiga_tempat(): void
    {
        $this->get('/bantuan')->assertOk()
            ->assertSee('wajib masuk; bila belum masuk di browser itu, masuk dulu lalu masukkan kode lacaknya')
            ->assertDontSee('pindai untuk langsung membuka');

        $berhasil = view('reports.berhasil', [
            'trackingCode' => 'LC-AB12CD34',
            'trackingQr' => 'data:image/png;base64,x',
            'menitBerlaku' => 30,
        ])->render();
        $this->assertStringContainsString('kode harus diketik ulang', $berhasil);
        $this->assertStringNotContainsString('membuka status laporan langsung', $berhasil);
        // Partial QR ikut jujur.
        $this->assertStringContainsString('Scan kode QR ini untuk membuka halaman Lacak (wajib masuk', $berhasil);
    }

    public function test_s3_surat_get_audit_buka_post_audit_cetak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => 'diteruskan']);

        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertDontSee('Surat ini adalah <strong>cetak ulang</strong>', false)->assertDontSee('pernah dibuka sebelumnya');
        $this->assertSame(1, AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count());
        $this->assertSame(0, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
        $this->assertSame('Buka Surat Pengantar', AdminAuditLog::labelAksi('buka_surat_pengantar'));

        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertSee('pernah dibuka sebelumnya')->assertDontSee('Surat ini adalah <strong>cetak ulang</strong>', false);

        $this->post(route('admin.reports.surat-pengantar.cetak', $report), ['konfirmasi_cetak' => '1'])
            ->assertOk()->assertJson(['ok' => true, 'cetak_ulang' => false]);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        $this->get(route('admin.reports.surat-pengantar', $report))
            ->assertOk()->assertSee('cetak ulang');
        $this->post(route('admin.reports.surat-pengantar.cetak', $report), ['konfirmasi_cetak' => '1'])
            ->assertOk()->assertJson(['ok' => true, 'cetak_ulang' => true]);
    }

    public function test_s4_email_dan_pengaturan_tautan_admin_sama_dan_403_pengaturan(): void
    {
        foreach (['emails/admin-email-change-confirm.blade.php', 'emails/admin-email-change-confirm-text.blade.php'] as $view) {
            $isi = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('hanya bekerja di browser yang sedang masuk sebagai admin yang sama', $isi, $view);
            $this->assertStringContainsString('masuk dulu sebagai admin itu, lalu klik tautannya lagi', $isi, $view);
        }

        $this->loginAdmin();
        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('tautan hanya bekerja di browser yang sedang masuk sebagai admin ini')
            ->assertSee('masuk dulu lalu klik tautannya lagi');

        // Tautan bertanda tangan rusak/kedaluwarsa -> 403 arahan Pengaturan.
        $this->get('/admin/pengaturan/email/konfirmasi')->assertForbidden()
            ->assertSee('tautan konfirmasi ganti email admin')
            ->assertSee('Buka Pengaturan Admin (minta tautan baru)')
            ->assertDontSee('Buka Halaman Verifikasi Email');
    }

    public function test_s5_teks_verifikasi_email_urutan_nyata(): void
    {
        $this->get('/email/verifikasi')->assertOk()
            ->assertSee('Anda diarahkan ke halaman Masuk')
            ->assertSee('isi email + kata sandi di sana')
            ->assertDontSee('sesudah email terverifikasi, Anda Masuk dan kode');
    }

    public function test_s6_tombol_dukung_nonaktif_demo_dan_sendiri(): void
    {
        $warga = $this->masukSebagaiWarga();

        $demo = $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Laporan contoh untuk dukungan']);
        $this->get(route('reports.show', ['public_id' => $demo->public_id]))->assertOk()
            ->assertSee('Laporan contoh tidak dapat didukung.')
            ->assertSee('<button class="btn" type="button" disabled>Dukung Aspirasi</button>', false);

        $sendiri = $this->createReport(['status' => 'diteruskan', 'user_id' => $warga->id, 'title' => 'Laporan saya sendiri untuk dukungan']);
        $this->get(route('reports.show', ['public_id' => $sendiri->public_id]))->assertOk()
            ->assertSee('Ini laporan Anda sendiri')
            ->assertSee('<button class="btn" type="button" disabled>Dukung Aspirasi</button>', false);
    }

    public function test_s7_banner_akun_demo_dan_kalimat_berhasil_demo(): void
    {
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        $this->actingAs($demo);

        foreach (['/lapor', '/riwayat'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('Akun demo:')
                ->assertSee('jangan pakai nomor WhatsApp pribadi')
                ->assertSee('dibersihkan sesudah penjurian');
        }

        $berhasil = view('reports.berhasil', [
            'trackingCode' => 'LC-AB12CD34',
            'trackingQr' => null,
            'menitBerlaku' => 30,
            'isDemo' => true,
        ])->render();
        $this->assertStringContainsString('tetap dianalisis dan menunggu verifikasi admin', $berhasil);
        $this->assertStringNotContainsString('akan diperiksa admin', $berhasil);

        // Akun biasa tidak melihat banner.
        $this->masukSebagaiWarga();
        $this->get('/lapor')->assertOk()->assertDontSee('Akun demo:');
    }

    public function test_r01_r06_flash_dashboard_dan_hubungi_admin_utama(): void
    {
        $isi = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringContainsString('sebelum memakai Dashboard.', $isi);
        $this->assertStringNotContainsString('sebelum memakai dasbor.', $isi);
        $this->assertStringNotContainsString('hubungi pengelola', $isi);
        $this->assertStringContainsString('hubungi Admin Utama', $isi);

        foreach (['emails/admin-email-change-requested.blade.php', 'emails/admin-email-change-requested-text.blade.php'] as $view) {
            $email = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('hubungi Admin Utama', $email, $view);
            $this->assertStringNotContainsString('hubungi pengelola', $email, $view);
        }
    }

    public function test_r02_definisi_angka_dashboard_dan_tombol_petugas(): void
    {
        $this->loginAdmin();
        $this->get('/admin')->assertOk()
            ->assertSee('Lima angka kartu di atas tidak termasuk laporan yang disembunyikan')
            ->assertSee('bila punya jangkar lokasi valid (pin laporan terbaru, dibatasi)')
            ->assertSee('Buka Laporan Masuk');

        $this->flushSession();
        $this->buatStaf(User::PERAN_PETUGAS);
        $this->get('/admin')->assertOk()
            ->assertSee('Buka Laporan Cakupan Saya')
            ->assertDontSee('Buka Laporan Masuk');
    }

    public function test_r03_satu_definisi_menumpuk_demo_tersembunyi(): void
    {
        $biasa = $this->createReport(['status' => 'menunggu_admin', 'title' => 'Menumpuk biasa nyata']);
        $demo = $this->createReport(['status' => 'menunggu_admin', 'is_demo' => true, 'title' => 'Menumpuk demo lama']);
        $sembunyi = $this->createReport(['status' => 'menunggu_admin', 'is_hidden' => true, 'title' => 'Menumpuk tersembunyi lama']);
        foreach ([$biasa, $demo, $sembunyi] as $report) {
            $report->forceFill(['created_at' => now()->subDays(10)])->save();
        }

        $this->assertTrue($biasa->fresh()->isMenumpuk());
        $this->assertFalse($demo->fresh()->isMenumpuk());
        // Tersembunyi tetap menumpuk (SLA M5 Hunt 19) — badge = hitungan.
        $this->assertTrue($sembunyi->fresh()->isMenumpuk());
        $this->assertSame([$biasa->id, $sembunyi->id], Report::menumpuk()->orderBy('id')->pluck('id')->all());

        $this->loginAdmin();
        $this->get('/admin')->assertOk()
            ->assertSee('laporan yang disembunyikan tetap dihitung agar tidak terlupakan');
    }

    public function test_r04_langkah2_lupa_sandi_bersyarat(): void
    {
        $isi = file_get_contents(resource_path('views/auth/forgot-password.blade.php'));
        $this->assertStringContainsString('Bila data yang Anda masukkan cocok, kode OTP', $isi);
        $this->assertStringNotContainsString('digit yang dikirim ke alamat email', $isi);
    }

    public function test_r05_404_419_tombol_sesuai_keadaan(): void
    {
        $html404 = view('errors.404')->render();
        $this->assertStringContainsString('Kembali ke Beranda (wajib masuk)', $html404);
        $this->assertStringContainsString('Lacak Laporan (wajib masuk)', $html404);

        app()->instance('request', Request::create('/masuk', 'POST'));
        $html419Warga = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Masuk', $html419Warga);
        $this->assertStringNotContainsString('Masuk Admin', $html419Warga);
        $this->assertStringNotContainsString('>Laporkan Masalah</a>', $html419Warga);

        app()->instance('request', Request::create('/admin/login', 'POST'));
        $html419Admin = view('errors.419')->render();
        $this->assertStringContainsString('Masuk Admin', $html419Admin);
    }

    public function test_r07_judul_daftar_publik_tidak_mengklaim_semua_warga(): void
    {
        $this->masukSebagaiWarga();
        $this->get(route('reports.index'))->assertOk()
            ->assertSee('Laporan yang tampil publik (laporan contoh berlabel DATA DEMO).')
            ->assertDontSee('Laporan warga yang tampil publik.');
    }

    public function test_r08_label_pengumuman_dan_flash_ubah_kedaluwarsa(): void
    {
        $this->loginAdmin();
        $pengumuman = Pengumuman::create([
            'title' => 'Pengumuman lama',
            'body' => 'Isi pengumuman lama.',
            'is_active' => true,
            'expires_at' => now()->addDay(),
        ]);

        $this->get(route('admin.pengumuman.edit', $pengumuman))->assertOk()
            ->assertSee('Aktif — tampil di beranda selama belum kedaluwarsa');

        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'title' => 'Pengumuman lama diubah',
            'body' => 'Isi pengumuman lama.',
            'is_active' => '1',
            'expires_at' => now()->subDay()->format('Y-m-d\TH:i'),
            'versi_pengumuman' => AdminController::versiPengumuman($pengumuman),
        ])->assertRedirect(route('admin.pengumuman.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Pengumuman berhasil diperbarui')
                && str_contains($m, 'sudah kedaluwarsa sehingga tidak ditampilkan di beranda'));
    }
}
