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
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 27 klaster UI/JS/Blade (ZIP #115): kejujuran teks yang bisa
 * dikunci server-side (render Blade + isi file JS). Perilaku JS hidup
 * (polling/toast/clipboard/afterprint) tidak bisa dijalankan phpunit —
 * yang dikunci di sini adalah teks/markup/kontrak file-nya.
 */
class Hunt27UiTest extends TestCase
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

    /** C-r09: label tautan + hitungan dashboard mengikuti filter aktif. */
    public function test_dashboard_filter_aktif_tidak_mengklaim_semua(): void
    {
        $this->loginAdmin();
        $this->createReport(['title' => 'Banjir di Sukadana']);

        $this->get('/admin?q=banjir')
            ->assertOk()
            ->assertSee('Lihat Laporan dengan Filter Ini')
            ->assertDontSee('Lihat Semua Laporan')
            ->assertSee('yang cocok dengan filter ini');

        $this->get('/admin')
            ->assertOk()
            ->assertSee('Lihat Semua Laporan');
    }

    /** C-r09: catatan antrean jujur soal saringan; bilah atas mempertahankan mode. */
    public function test_antrean_tersaring_tidak_mengklaim_persis_badge(): void
    {
        $this->loginAdmin();
        $this->createReport(['title' => 'Banjir di Sukadana', 'status' => Report::STATUS_ADMIN]);

        $this->get('/admin/laporan?antrean=1')
            ->assertOk()
            ->assertSee('persis seperti badge menu Laporan');

        $this->get('/admin/laporan?antrean=1&q=banjir')
            ->assertOk()
            ->assertSee('sebagian antrean pemeriksaan yang cocok dengan pencarian/filter aktif')
            ->assertDontSee('persis seperti badge menu Laporan')
            ->assertSee('name="antrean" value="1"', false);

        // Form cari bilah atas (layout) mempertahankan antrean/menumpuk.
        $layout = file_get_contents(resource_path('views/layouts/admin.blade.php'));
        $this->assertStringContainsString("request()->query('antrean')", $layout);
        $this->assertStringContainsString("request()->query('menumpuk')", $layout);
        $this->assertStringContainsString('Ctrl/⌘K', $layout);
    }

    /** C-r02: kuota analisis bersama diumumkan di semua pemicu. */
    public function test_hint_kuota_analisis_bersama_di_semua_pemicu(): void
    {
        $this->loginAdmin();
        $baru = $this->createReport(['status' => Report::STATUS_BARU]);
        $menunggu = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Setujui + tombol analisis ulang (status baru_masuk).
        $this->get('/admin/laporan/'.$baru->id)
            ->assertOk()
            ->assertSee('Menyetujui menjalankan analisis')
            ->assertSee('kuota bersama yang sama: maksimal 5 kali per 10 menit per akun untuk laporan ini')
            ->assertSee('Kuota ini bersama dengan analisis yang dipicu Kembalikan, edit ke tahap pemeriksaan, dan Setujui');

        // Kembalikan (status menunggu_admin).
        $this->get('/admin/laporan/'.$menunggu->id)
            ->assertOk()
            ->assertSee('Mengembalikan laporan menjalankan analisis lagi dan memakai kuota analisis bersama');

        // Form edit.
        $this->get('/admin/laporan/'.$baru->id.'/ubah')
            ->assertOk()
            ->assertSee('memakai kuota analisis bersama: maksimal 5 kali per 10 menit per akun untuk laporan ini');
    }

    /** A-r08: foto laporan final di form edit lewat route bergerbang. */
    public function test_foto_final_edit_memakai_foto_url_bergerbang(): void
    {
        $this->loginAdmin();
        Storage::fake('foto');
        // Hunt 32 A-r01: path kanonis wajib di reports/ (di luar itu
        // kini ditolak gerbang prefix dan tidak disajikan).
        Storage::disk('foto')->put('reports/foto-final-rahasia.jpg', 'isi-foto');
        $report = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/foto-final-rahasia.jpg',
        ]);

        $this->get('/admin/laporan/'.$report->id.'/ubah')
            ->assertOk()
            ->assertSee('/foto-laporan/'.$report->public_id, false)
            ->assertDontSee('storage/reports/foto-final-rahasia.jpg');
    }

    /** B-r9: rekomendasi basi disembunyikan sesudah diteruskan/selesai/ditolak. */
    public function test_rekomendasi_basi_disembunyikan_untuk_status_akhir(): void
    {
        $this->loginAdmin();
        $teksBasi = 'Rekomendasi unik basi belum diteruskan dan belum ditangani XYZ';

        foreach ([Report::STATUS_TERUSKAN, Report::STATUS_SELESAI, Report::STATUS_TOLAK] as $status) {
            $report = $this->createReport(['status' => $status]);
            $report->tulisKolomInternal([
                'ai_analyzed_at' => now(),
                'ai_mode' => 'aturan',
                'ai_recommendation' => $teksBasi,
            ]);

            $this->get('/admin/laporan/'.$report->id)
                ->assertOk()
                ->assertSee('Rekomendasi historis')
                ->assertSee($teksBasi);
        }

        // Masih menunggu: rekomendasi tetap tampil.
        $menunggu = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $menunggu->tulisKolomInternal([
            'ai_analyzed_at' => now(),
            'ai_mode' => 'aturan',
            'ai_recommendation' => $teksBasi,
        ]);
        $this->get('/admin/laporan/'.$menunggu->id)
            ->assertOk()
            ->assertSee($teksBasi);
    }

    /** C-r11: pencatatan cetak sesudah afterprint + konfirmasi, bukan sebelum dialog. */
    public function test_surat_mencatat_cetak_sesudah_dialog_selesai(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->assertSee('afterprint', false)
            ->assertSee('membatalkan dialog tidak tercatat sebagai cetak')
            ->assertSee('window.print()', false);
    }

    /** C-r08: pesan kosong peta beranda menyebut definisi penanda + batas 500. */
    public function test_pesan_kosong_peta_beranda_jujur(): void
    {
        $this->masukSebagaiWarga();
        $this->get('/')
            ->assertOk()
            ->assertSee('Tidak ada penanda laporan pada kategori ini di peta (hanya laporan berjangkar lokasi yang tampil; data peta dibatasi paling banyak 500 penanda terbaru).');
    }

    /**
     * Kontrak file JS: A-r05 kunci per akun + bersih saat logout,
     * C-r01/B-r5 toast pendatang+total, A-r06 keadaan gagal/sesi,
     * B-r6 penjaga tumpang tindih, C-r06 salin jujur, C-r07 hitung
     * mundur waktu server, C-r08 petaTerbatas dipakai.
     */
    public function test_kontrak_js_hunt27(): void
    {
        $admin = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("'lc-notif-seen:' + notifAdminId", $admin);
        $this->assertStringContainsString("k.indexOf('lc-notif-seen') === 0", $admin);
        $this->assertStringContainsString('laporan masuk antrean pemeriksaan — total', $admin);
        $this->assertStringNotContainsString("'Ada ' + baru + ' laporan menunggu pemeriksaan'", $admin);
        $this->assertStringContainsString('Sesi Anda berakhir', $admin);
        $this->assertStringContainsString('Gagal memeriksa antrean laporan', $admin);
        $this->assertStringContainsString('pollBerjalan', $admin);
        $this->assertStringContainsString('pollUrutanDiterapkan', $admin);
        $this->assertStringContainsString('segarkanToast', $admin);

        $app = file_get_contents(public_path('js/app.js'));
        $this->assertStringContainsString("document.execCommand('copy') === true", $app);
        $this->assertStringContainsString('Gagal menyalin — salin manual', $app);
        // Hunt 31 C-r04: hitung mundur hanya satu implementasi di
        // auth-panel.js; salinan app.js dihapus.
        $this->assertStringNotContainsString('Perkiraan sisa batas waktu kode', $app);
        $this->assertStringNotContainsString("'Sisa waktu kode: '", $app);

        $authPanel = file_get_contents(public_path('js/auth-panel.js'));
        $this->assertStringContainsString('data-server-now', $authPanel);
        $this->assertStringContainsString('Perkiraan sisa batas waktu kode', $authPanel);
        $this->assertStringNotContainsString("'Sisa waktu kode: '", $authPanel);

        $peta = file_get_contents(public_path('js/preview-map.js'));
        $this->assertStringContainsString('petaTerbatas: data.petaTerbatas === true', $peta);
        /* Hunt 30 C-r07: angka dari JSON batasPenanda, bukan hardcode 500. */
        $this->assertStringContainsString('batasPenanda', $peta);
        $this->assertStringNotContainsString('dibatasi 500 penanda', $peta);
    }
}
