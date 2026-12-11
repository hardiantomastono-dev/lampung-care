<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 28 — klaster kejujuran UI/JS (ZIP #116). */
class Hunt28UiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function loginAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin28ui-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    public function test_surat_tombol_hanya_aktif_js_dan_beforeprint(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->assertSee('id="lc-cetak-surat" disabled', false)
            ->assertSee('<noscript>', false)
            ->assertSee('JavaScript nonaktif: tombol Cetak Surat tidak aktif')
            ->assertSee('beforeprint', false)
            ->assertSee('lc-surat-kaki', false)
            ->assertSee('Ctrl+P/menu browser juga meminta konfirmasi yang sama');
    }

    public function test_hint_csv_batas_urutan_dan_kuota(): void
    {
        $this->loginAdmin();
        $this->get('/admin/laporan')
            ->assertOk()
            ->assertSee('Maksimal 5.000 baris')
            ->assertSee('kuota 20 kali per 10 menit per akun')
            ->assertDontSee('CSV mengikuti daftar itu persis');
    }

    public function test_hint_kuota_hanya_bila_analisis_mungkin(): void
    {
        $this->loginAdmin();
        $diperiksa = $this->createReport(['status' => Report::STATUS_AI]);
        $this->get('/admin/laporan/'.$diperiksa->id)
            ->assertOk()
            ->assertDontSee('Menyetujui menjalankan analisis laporan ini');
        $this->get('/admin/laporan/'.$diperiksa->id.'/ubah')
            ->assertOk()
            ->assertDontSee('Mengubah status ke &quot;Diperiksa (Analisis)&quot; menjalankan analisis', false);

        $diteruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->get('/admin/laporan/'.$diteruskan->id.'/ubah')
            ->assertOk()
            ->assertDontSee('memakai kuota analisis bersama: maksimal 5 kali');
    }

    public function test_foto_final_hilang_diberi_catatan(): void
    {
        $this->loginAdmin();
        $report = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/hilang-total.jpg',
        ]);

        $this->get('/admin/laporan/'.$report->id.'/ubah')
            ->assertOk()
            ->assertSee('Foto tercatat tetapi berkas tidak ditemukan');
    }

    public function test_label_peta_admin_subset_dan_tersembunyi(): void
    {
        $this->loginAdmin();
        $this->get('/admin/peta')
            ->assertOk()
            ->assertSee('Semua kategori (dari penanda yang tampil)')
            ->assertSee('laporan yang disembunyikan tidak ditampilkan di peta ini');
    }

    public function test_kontrak_js_hunt28(): void
    {
        $admin = file_get_contents(public_path('js/admin.js'));
        $app = file_get_contents(public_path('js/app.js'));
        $authPanel = file_get_contents(public_path('js/auth-panel.js'));
        $peta = file_get_contents(public_path('js/preview-map.js'));
        $settings = file_get_contents(public_path('js/admin-settings.js'));

        // Toast/polling/localStorage.
        $this->assertStringContainsString('laporan masuk antrean pemeriksaan — total', $admin);
        $this->assertStringNotContainsString('laporan baru masuk antrean', $admin);
        $this->assertStringContainsString('AbortController', $admin);
        $this->assertStringContainsString('15000', $admin);
        $this->assertStringContainsString("response.status === 403 ? 'akses'", $admin);
        $this->assertStringContainsString('toastGagalDitutupJenis', $admin);
        $this->assertStringContainsString('segarkanToast(count, idsAntrean, terpotong)', $admin);
        $this->assertStringContainsString('data.at - Date.now() > 60000', $admin);
        $this->assertStringContainsString('sesiBerganti', $admin);
        $this->assertStringContainsString('data-boleh-antrean', $admin);
        $this->assertStringContainsString('Gagal menyimpan di browser ini', $admin);

        // Salin + hitung mundur + logout publik.
        $this->assertStringContainsString('labelHasilTampil', $app);
        $this->assertStringContainsString('initBersihkanNotifSaatKeluar', $app);
        $this->assertStringNotContainsString('menurut waktu server', $app);
        $this->assertStringNotContainsString('menurut waktu server', $authPanel);

        // Peta penjaga urutan/abort + aksen verifikasi respons.
        $this->assertStringContainsString('muatUrutan', $peta);
        $this->assertStringContainsString('AbortError', $peta);
        $this->assertStringContainsString('data.accent_color', $settings);
        $this->assertStringContainsString('catatGagalSimpan', $settings);
    }

    public function test_teks_kode_sejak_dibuat(): void
    {
        foreach (['auth/forgot-password', 'auth/verify-email-code', 'auth/login-code'] as $view) {
            $isi = file_get_contents(resource_path('views/'.$view.'.blade.php'));
            $this->assertStringContainsString('menit sejak kode dibuat (sebelum email terkirim)', $isi, $view);
            $this->assertStringNotContainsString('menit sejak dikirim', $isi, $view);
        }
    }
}
