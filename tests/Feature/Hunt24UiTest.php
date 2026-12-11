<?php

namespace Tests\Feature;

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
 * Hunt 24-C kejujuran UI (S1-S2, r01-r07, r09-r10; r08 "tertuamu"
 * hanya ada di app/ — dikerjakan pekerja backend).
 */
class Hunt24UiTest extends TestCase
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

    public function test_s1_teks_berhasil_demo_jujur_dan_banner_manual(): void
    {
        $berhasil = view('reports.berhasil', [
            'trackingCode' => 'LC-AB12CD34',
            'trackingQr' => null,
            'menitBerlaku' => 30,
            'isDemo' => true,
        ])->render();
        $this->assertStringContainsString('tetap dianalisis dan menunggu verifikasi admin', $berhasil);
        $this->assertStringContainsString('tidak dihitung di statistik maupun badge antrean pemeriksaan admin', $berhasil);
        $this->assertStringContainsString('dibersihkan sesudah penjurian secara manual oleh pengelola', $berhasil);
        $this->assertStringNotContainsString('tidak masuk antrean pemeriksaan admin', $berhasil);

        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        $this->actingAs($demo);
        $this->get('/lapor')->assertOk()
            ->assertSee('dibersihkan sesudah penjurian');
    }

    public function test_s2_detail_demo_admin_tombol_nonaktif_dengan_hint(): void
    {
        $this->loginAdmin();

        $demoMenunggu = $this->createReport(['is_demo' => true, 'status' => 'menunggu_admin', 'title' => 'Demo menunggu admin']);
        $this->get(route('admin.reports.show', $demoMenunggu))->assertOk()
            ->assertSee('<button class="lc-btn-forward" type="button" disabled style="margin-top:13px">Teruskan Sekarang</button>', false)
            ->assertSee('Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.')
            ->assertDontSee(route('admin.reports.approve', $demoMenunggu), false);

        $demoBaru = $this->createReport(['is_demo' => true, 'status' => 'baru_masuk', 'title' => 'Demo baru masuk']);
        $this->get(route('admin.reports.show', $demoBaru))->assertOk()
            ->assertSee('<button class="lc-btn-forward" type="button" disabled>Setujui</button>', false)
            ->assertDontSee(route('admin.reports.approve', $demoBaru), false);

        $demoTerus = $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Demo diteruskan lama']);
        $this->get(route('admin.reports.show', $demoTerus))->assertOk()
            ->assertSee('<button class="lc-btn-forward" type="button" disabled>Tandai Selesai</button>', false)
            ->assertSee('Laporan contoh (DATA DEMO) tidak dapat ditandai selesai.')
            ->assertDontSee(route('admin.reports.complete', $demoTerus), false);

        // Laporan asli tetap dapat diteruskan (form aktif).
        $asli = $this->createReport(['status' => 'menunggu_admin', 'title' => 'Laporan asli menunggu']);
        $this->get(route('admin.reports.show', $asli))->assertOk()
            ->assertSee(route('admin.reports.approve', $asli), false)
            ->assertSee('>Teruskan Sekarang</button>', false)
            ->assertDontSee('tidak dapat disetujui atau diteruskan');
    }

    public function test_r01_definisi_angka_dashboard_dan_cakupan_petugas(): void
    {
        $this->loginAdmin();
        $this->get('/admin')->assertOk()
            ->assertSee('Lima angka kartu di atas tidak termasuk laporan yang disembunyikan dan laporan contoh (DATA DEMO).')
            ->assertDontSee('dalam cakupan Anda');

        $this->flushSession();
        $this->buatStaf(User::PERAN_PETUGAS);
        $this->get('/admin')->assertOk()
            ->assertSee('Tiga angka kartu di atas tidak termasuk laporan yang disembunyikan dan laporan contoh (DATA DEMO).')
            ->assertSee('Untuk Petugas Lapangan, angka ini hanya menghitung laporan diteruskan/selesai dalam cakupan Anda.')
            ->assertSee('tren ini hanya menghitung laporan diteruskan/selesai dalam cakupan Anda');
    }

    public function test_r02_catatan_menumpuk_dan_csv_demo_tersembunyi(): void
    {
        $this->loginAdmin();
        $this->get(route('admin.reports.index', ['menumpuk' => 1]))->assertOk()
            ->assertSee('tidak termasuk laporan contoh (DATA DEMO); laporan yang disembunyikan tetap tampil di daftar ini')
            ->assertSee('tanpa DATA DEMO');

        $this->flushSession();
        $this->buatStaf(User::PERAN_MODERATOR);
        $this->get(route('admin.reports.index'))->assertOk()
            ->assertSee('tanpa DATA DEMO');
    }

    public function test_r03_teks_verifikasi_email_semua_cabang_sesi(): void
    {
        // Tamu: urutan dua kode.
        $this->get('/email/verifikasi')->assertOk()
            ->assertSee('Bila Anda belum masuk, ini kode')
            ->assertSee('Anda diarahkan ke halaman Masuk')
            ->assertSee('isi email + kata sandi di sana');

        // Sudah masuk (belum terverifikasi): tanpa kode kedua / keluar dulu.
        $this->actingAs(User::factory()->unverified()->create());
        $this->get('/email/verifikasi')->assertOk()
            ->assertSee('Bila Anda sudah masuk dengan akun yang sama')
            ->assertSee('tanpa kode kedua')
            ->assertSee('diminta keluar dulu')
            ->assertDontSee('dua kode berurutan');
    }

    public function test_r04_langkah1_lupa_sandi_bersyarat(): void
    {
        $this->get('/lupa-kata-sandi?ulang=1')->assertOk()
            ->assertSee('Bila email dan nomor WhatsApp cocok dengan akun Anda, kami mengirim kode OTP ke alamat email itu.')
            ->assertDontSee('Kami akan mengirim kode OTP ke alamat email Anda.');
    }

    public function test_r05_419_kode_masuk_dukung_dan_label_admin(): void
    {
        app()->instance('request', Request::create('/masuk/kode', 'POST'));
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Masuk (mulai lagi untuk kode baru)', $html);

        app()->instance('request', Request::create('/masuk/kode/kirim-ulang', 'POST'));
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Masuk (mulai lagi untuk kode baru)', $html);

        app()->instance('request', Request::create('/permasalahan/abc123/dukung', 'POST'));
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Daftar Permasalahan', $html);
        $this->assertStringNotContainsString('Kembali ke Masuk</a>', $html);

        app()->instance('request', Request::create('/keluar', 'POST'));
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Masuk', $html);

        app()->instance('request', Request::create('/admin/laporan', 'POST'));
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Kembali ke Dashboard (masuk lagi bila sesi habis)', $html);
    }

    public function test_r06_403_bukan_admin_satu_tombol_beranda(): void
    {
        $html = view('errors.403', [
            'exception' => new \Exception('Anda tidak memiliki akses ke Dashboard Admin.'),
        ])->render();
        $this->assertSame(1, substr_count($html, 'Kembali ke Beranda'));
    }

    public function test_r07_label_kata_sandi_daftar_lengkap(): void
    {
        $this->get('/daftar')->assertOk()
            ->assertSee('Kata Sandi (min. 12 karakter, huruf besar-kecil, angka, dan simbol)')
            ->assertDontSee('Kata Sandi (min. 12 karakter)</label>', false);
    }

    public function test_r09_kaki_surat_pernah_dibuka_hanya_layar_dan_tanggal_jujur(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => 'diteruskan']);

        $this->get(route('admin.reports.surat-pengantar', $report))->assertOk();
        $this->get(route('admin.reports.surat-pengantar', $report))->assertOk()
            ->assertSee('<span class="lc-surat-no-print" id="lc-surat-catatan-belum-tentu">Halaman surat ini pernah dibuka sebelumnya', false)
            ->assertSee('.lc-surat-no-print { display: none !important; }', false);

        $this->post(route('admin.reports.surat-pengantar.cetak', $report), ['konfirmasi_cetak' => '1'])->assertOk();
        $this->get(route('admin.reports.surat-pengantar', $report))->assertOk()
            ->assertSee('tanggal dan penanda tangan mengikuti halaman surat ini saat dibuka')
            ->assertDontSee('mengikuti cetakan kali ini');
    }

    public function test_r10_hint_dukung_batas_20_per_24_jam(): void
    {
        $this->masukSebagaiWarga();
        $report = $this->createReport(['status' => 'diteruskan', 'title' => 'Laporan untuk hint dukungan']);
        $this->get(route('reports.show', ['public_id' => $report->public_id]))->assertOk()
            ->assertSee('Satu dukungan per akun untuk laporan ini; maks. 20 kali per akun dalam 24 jam.');
    }
}
