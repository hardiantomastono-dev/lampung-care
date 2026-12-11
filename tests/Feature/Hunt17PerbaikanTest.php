<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Http\Controllers\HomeController;
use App\Models\District;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes perbaikan Hunt 17 — bagian logika/fitur/teks (ZIP #82):
 * M4 badge tanpa demo, M5 gate update pengumuman, M6 teks JS polling,
 * M7 footnote dasbor jujur, M8 label WA Riwayat, r01 guard
 * destroyStory, r02 definisi petaTerbatas, r03 definisi tren, r04
 * tolak dari diteruskan, r05 dukungan demo, r06 statistik nyata,
 * r07 sub-stat dasbor, r09 CSV zero-width/BOM, r10 pesan batas
 * dukungan 24 jam, r11 hint Lacak, r12 hint dukungan.
 */
class Hunt17PerbaikanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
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

    // ------------------------------------------------------------------
    // H17-M4 — badgeBaru + "Laporan Hari Ini" tanpa demo
    // ------------------------------------------------------------------

    public function test_m4_hitung_badge_baru_mengecualikan_demo(): void
    {
        $this->createReport(['title' => 'Laporan nyata baru', 'status' => 'baru_masuk']);
        $this->createReport(['title' => 'Laporan demo baru', 'status' => 'baru_masuk', 'is_demo' => true]);
        $this->createReport(['title' => 'Laporan nyata menunggu', 'status' => 'menunggu_admin']);

        // ZIP #96: definisi badge = antrean (baru + menunggu_admin),
        // demo tetap tidak ikut.
        $this->assertSame(2, Report::hitungBadgeAntrean());
    }

    public function test_m4_badge_dasbor_dan_laporan_hari_ini_tanpa_demo(): void
    {
        $this->loginAdmin();

        $this->createReport(['title' => 'Laporan nyata hari ini', 'status' => 'baru_masuk']);
        $this->createReport(['title' => 'Laporan demo hari ini', 'status' => 'baru_masuk', 'is_demo' => true]);

        $this->assertSame(1, $this->get(route('admin.dashboard'))->assertOk()->viewData('badgeBaru'));

        $this->get(route('admin.reports.today'))
            ->assertOk()
            ->assertSee('Laporan nyata hari ini')
            ->assertDontSee('Laporan demo hari ini');
        $this->assertSame(1, $this->get(route('admin.reports.today'))->viewData('badgeBaru'));
    }

    // ------------------------------------------------------------------
    // H17-M5 — updatePengumuman tidak bisa mengaktifkan ke-6
    // ------------------------------------------------------------------

    private function buatLimaPengumumanAktif(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Pengumuman::create([
                'title' => 'Pengumuman Aktif '.$i,
                'body' => 'Isi pengumuman aktif.',
                'is_active' => true,
            ]);
        }
    }

    public function test_m5_update_pengumuman_aktivasi_ke_6_ditolak(): void
    {
        $this->loginAdmin();
        $this->buatLimaPengumumanAktif();

        $draf = Pengumuman::create([
            'title' => 'Pengumuman Draf',
            'body' => 'Isi pengumuman draf.',
            'is_active' => false,
        ]);

        $this->put(route('admin.pengumuman.update', $draf), [
            'versi_pengumuman' => AdminController::versiPengumuman($draf->fresh()),
            'title' => 'Pengumuman Draf',
            'body' => 'Isi pengumuman draf.',
            'is_active' => '1',
        ])->assertSessionHas('error');

        $this->assertFalse((bool) $draf->fresh()->is_active);
        $this->assertSame(5, Pengumuman::active()->count());
    }

    public function test_m5_update_pengumuman_aktivasi_boleh_bila_slot_tersedia_dan_edit_aktif_tidak_diblokir(): void
    {
        $this->loginAdmin();
        $this->buatLimaPengumumanAktif();

        $draf = Pengumuman::create([
            'title' => 'Pengumuman Draf',
            'body' => 'Isi pengumuman draf.',
            'is_active' => false,
        ]);

        // Satu slot dibuka dulu — aktivasi lewat edit kini boleh.
        Pengumuman::where('title', 'Pengumuman Aktif 5')->update(['is_active' => false]);

        $this->put(route('admin.pengumuman.update', $draf), [
            'versi_pengumuman' => AdminController::versiPengumuman($draf->fresh()),
            'title' => 'Pengumuman Draf',
            'body' => 'Isi pengumuman draf.',
            'is_active' => '1',
        ])->assertSessionHas('success');
        $this->assertTrue((bool) $draf->fresh()->is_active);

        // Edit pengumuman yang SUDAH aktif saat 5 aktif — bukan
        // aktivasi baru, jadi tidak diblokir gate.
        $aktif = Pengumuman::where('title', 'Pengumuman Aktif 1')->first();
        $this->put(route('admin.pengumuman.update', $aktif), [
            'versi_pengumuman' => AdminController::versiPengumuman($aktif->fresh()),
            'title' => 'Pengumuman Aktif 1 (diubah)',
            'body' => 'Isi pengumuman aktif.',
            'is_active' => '1',
        ])->assertSessionHas('success');
        $this->assertSame(5, Pengumuman::active()->count());
    }

    // ------------------------------------------------------------------
    // H17-M6 — teks JS polling sama dengan Blade
    // ------------------------------------------------------------------

    public function test_m6_admin_js_memakai_teks_blade(): void
    {
        $js = file_get_contents(public_path('js/admin.js'));

        // ZIP #96: teks chip antrean — JS dan Blade harus sama.
        $this->assertStringContainsString('Tidak ada laporan yang menunggu pemeriksaan.', $js);
        $this->assertStringNotContainsString('Semua laporan baru sudah diperiksa.', $js);
    }

    // ------------------------------------------------------------------
    // H17-M7 + r07 — footnote dasbor jujur + sub-stat netral
    // ------------------------------------------------------------------

    public function test_m7_dan_r07_footnote_dan_sub_stat_dasbor_jujur(): void
    {
        // Hunt 21 M14: footnote sadar mode — tanpa kunci Gemini ia
        // mengaku Mode Aturan (kata kunci), bukan mengklaim "AI
        // membaca ...". Kunci dipasang eksplisit supaya tes tidak
        // bergantung .env mesin.
        config(['services.gemini.key' => null]);
        $this->loginAdmin();

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Sistem analisis berjalan dalam')
            ->assertSee('Mode Aturan')
            ->assertSee('ia memberi saran kategori, urgensi, dan dinas tujuan dari kata kunci laporan; bila analisis belum jalan atau gagal, saran itu bisa belum ada.')
            ->assertSee('Staf tetap memeriksa foto, isi, dan lokasi sendiri, lalu memutuskan.')
            ->assertSee('kecuali yang disembunyikan, laporan ditolak tampil sebagai pin abu-abu, dan laporan tanpa jangkar lokasi yang valid tidak mendapat pin')
            ->assertDontSee('AI membaca')
            ->assertDontSee('mengisi kategori dan dinas tujuan secara otomatis')
            ->assertSee('antrean menunggu tindakan admin') // H20-M8: menunggu = antrean badge
            ->assertDontSee('sudah dianalisis');
    }

    // ------------------------------------------------------------------
    // H17-M8 + r11 — label WA Riwayat + hint Lacak
    // ------------------------------------------------------------------

    private function renderTrackDetail(Report $report, ?string $waTersamar = null): string
    {
        return view('partials.track-detail', [
            'report' => $report,
            'histories' => $report->statusHistories()->orderBy('created_at')->orderBy('id')->get(),
            'statusLabels' => Report::statusLabels(),
            'stages' => $report->displayStages(),
            'waTersamar' => $waTersamar,
        ])->render();
    }

    public function test_m8_nomor_wa_tanpa_klaim_terverifikasi(): void
    {
        $report = $this->createReport(['status' => 'menunggu_admin']);
        $html = $this->renderTrackDetail($report, '08123****7890');

        $this->assertStringContainsString('Nomor WhatsApp yang dipakai saat melapor:', $html);
        $this->assertStringNotContainsString('Nomor WhatsApp terverifikasi:', $html);
    }

    public function test_r11_hint_lacak_disiapkan_untuk_diteruskan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => 'menunggu_admin']);

        // Lewat HTTP (halaman Lacak) — hint hanya tampil untuk status
        // menunggu.
        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('Laporan yang sudah diverifikasi disiapkan untuk diteruskan kepada pihak terkait.')
            ->assertDontSee('Laporan yang sudah diverifikasi akan diteruskan kepada pihak terkait.');

        // Dan di partial-nya langsung.
        $html = $this->renderTrackDetail($report);
        $this->assertStringContainsString('disiapkan untuk diteruskan kepada pihak terkait', $html);
        $this->assertStringNotContainsString('akan diteruskan kepada pihak terkait', $html);
    }

    // ------------------------------------------------------------------
    // H17-r01 — destroyStory: dua submit bersamaan, satu audit
    // ------------------------------------------------------------------

    public function test_r01_hapus_cerita_ganda_hanya_satu_audit_dan_satu_sukses(): void
    {
        $this->loginAdmin();

        $story = Story::create([
            'title' => 'Cerita Hapus Ganda',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
            'author_name' => 'Warga',
        ]);

        // Dua submit bersamaan disimulasikan dengan memanggil
        // controller langsung dua kali memakai model yang sama
        // (keduanya me-resolve cerita SEBELUM ada yang menghapus —
        // persis kondisi balapan; lewat HTTP, submit kedua akan 404
        // di route-binding dan tidak pernah menguji sentinel).
        $controller = app(AdminController::class);

        $requestPertama = Request::create('/admin/cerita/'.$story->id, 'DELETE', ['current_password' => 'admin123']);
        $controller->destroyStory($requestPertama, $story);
        $this->assertSame('Cerita berhasil dihapus.', session('success'));

        $requestKedua = Request::create('/admin/cerita/'.$story->id, 'DELETE', ['current_password' => 'admin123']);
        $controller->destroyStory($requestKedua, $story);
        $this->assertStringContainsString('sudah dihapus sebelumnya', (string) session('error'));

        $this->assertDatabaseMissing('stories', ['id' => $story->id]);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('aksi', 'hapus_cerita')->count());
    }

    // ------------------------------------------------------------------
    // H17-r02 — petaTerbatas = count(markers) === 500 sesudah jangkar
    // ------------------------------------------------------------------

    /**
     * Isi laporan massal langsung di DB (cepat untuk 500 baris).
     * $tanpaJangkar menaruh 1 laporan di kecamatan yang TIDAK ada di
     * config/district-coordinates.php (tanpa jangkar valid) sebagai
     * baris TERBARU (id tertinggi).
     */
    private function isiLaporanPeta(int $jumlah, string $awalan, bool $tanpaJangkar = false): void
    {
        $tanpaJangkarDistrict = null;

        if ($tanpaJangkar) {
            $tanpaJangkarDistrict = District::create(['name' => 'Kecamatan Tanpa Jangkar']);
            Village::create(['district_id' => $tanpaJangkarDistrict->id, 'name' => 'Desa Tanpa Jangkar']);
        }

        $baris = [];
        $sekarang = now();

        for ($i = 0; $i < $jumlah; $i++) {
            $terakhir = $tanpaJangkar && $i === $jumlah - 1;

            $baris[] = [
                'tracking_code' => $awalan.sprintf('%04d', $i),
                'public_id' => Str::random(12).sprintf('%04d', $i),
                'title' => 'Laporan peta '.$awalan.$i,
                'description' => 'Deskripsi laporan peta yang cukup panjang.',
                'category_id' => $this->category->id,
                'district_id' => $terakhir ? $tanpaJangkarDistrict->id : $this->district->id,
                'village_id' => $terakhir
                    ? $tanpaJangkarDistrict->villages()->first()->id
                    : $this->village->id,
                'address_detail' => 'RT 03 RW 01',
                'photo_path' => 'reports/contoh.jpg',
                'reporter_name' => null,
                'reporter_wa' => null,
                'status' => 'baru_masuk',
                'is_demo' => false,
                'is_hidden' => false,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        }

        DB::table('reports')->insert($baris);
    }

    public function test_r02_peta_terbatas_false_bila_satu_dari_500_tanpa_jangkar(): void
    {
        $this->loginAdmin();
        $this->isiLaporanPeta(500, 'R02A', true);

        // API: 499 marker (1 tanpa jangkar dibuang) → flag false.
        $this->getJson('/api/peta/markers')
            ->assertOk()
            ->assertJsonCount(499, 'markers')
            ->assertJsonPath('petaTerbatas', false);

        // Beranda + dasbor admin + peta admin: definisi yang sama.
        $this->assertFalse($this->get('/')->viewData('petaTerbatas'));
        $this->assertFalse($this->get(route('admin.dashboard'))->viewData('petaTerbatas'));
        $this->assertFalse($this->get(route('admin.map.index'))->viewData('petaTerbatas'));
    }

    public function test_r02_peta_terbatas_true_bila_500_marker_berjangkar(): void
    {
        $this->loginAdmin();
        // Hunt 23 r7: penanda hanya menyala bila benar terpotong —
        // 501 berjangkar, tampil 500.
        $this->isiLaporanPeta(501, 'R02B', false);

        $this->getJson('/api/peta/markers')
            ->assertOk()
            ->assertJsonCount(500, 'markers')
            ->assertJsonPath('petaTerbatas', true);

        $this->assertTrue($this->get('/')->viewData('petaTerbatas'));
        $this->assertTrue($this->get(route('admin.dashboard'))->viewData('petaTerbatas'));
        $this->assertTrue($this->get(route('admin.map.index'))->viewData('petaTerbatas'));
    }

    // ------------------------------------------------------------------
    // H17-r03 — tren: ditolak tampil ikut, tersembunyi/demo tidak
    // ------------------------------------------------------------------

    public function test_r03_tren_menghitung_ditolak_tampil_tapi_bukan_tersembunyi_atau_demo(): void
    {
        $this->loginAdmin();

        $this->createReport(['title' => 'Ditolak tampil', 'status' => 'ditolak']);
        $tersembunyi = $this->createReport(['title' => 'Ditolak tersembunyi', 'status' => 'ditolak']);
        $tersembunyi->forceFill(['is_hidden' => true])->save();
        $this->createReport(['title' => 'Demo baru', 'status' => 'baru_masuk', 'is_demo' => true]);
        $this->createReport(['title' => 'Nyata baru', 'status' => 'baru_masuk']);

        $tren = $this->get(route('admin.dashboard'))->viewData('tren');

        // Hanya "Ditolak tampil" + "Nyata baru" yang dihitung.
        $this->assertSame(2, $tren['total']);
    }

    // ------------------------------------------------------------------
    // H17-r04 — tolak dari diteruskan ditolak
    // ------------------------------------------------------------------

    public function test_r04_tolak_dari_diteruskan_ditolak_dengan_pesan_surat(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'diteruskan']);

        $this->post(route('admin.reports.reject', $report), ['alasan' => 'Alasan penolakan yang cukup panjang.'])
            ->assertSessionHas('error');

        $this->assertSame('diteruskan', $report->fresh()->status);
        $this->assertDatabaseMissing('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'ditolak',
        ]);
    }

    public function test_r04_tolak_dari_menunggu_admin_tetap_berhasil(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->post(route('admin.reports.reject', $report), ['alasan' => 'Alasan penolakan yang cukup panjang.'])
            ->assertSessionHas('success');

        $this->assertSame('ditolak', $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // H17-r05 — laporan demo tidak bisa didukung
    // ------------------------------------------------------------------

    public function test_r05_dukungan_laporan_demo_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $demo = $this->createReport(['title' => 'Laporan demo diteruskan', 'status' => 'diteruskan', 'is_demo' => true]);

        $this->post('/permasalahan/'.$demo->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan contoh tidak dapat didukung.');

        $this->assertSame(0, DB::table('report_supports')->count());
    }

    // ------------------------------------------------------------------
    // H17-r06 — statistikNyata mengecualikan demo (kedua controller)
    // ------------------------------------------------------------------

    private function panggilStatistikNyata(string $controller): array
    {
        $method = new \ReflectionMethod($controller, 'statistikNyata');
        $method->setAccessible(true);

        return $method->invoke(app($controller));
    }

    public function test_r06_statistik_nyata_mengecualikan_demo(): void
    {
        $this->createReport(['title' => 'Nyata diteruskan', 'status' => 'diteruskan']);
        $this->createReport(['title' => 'Demo diteruskan', 'status' => 'diteruskan', 'is_demo' => true]);
        $this->createReport(['title' => 'Demo baru', 'status' => 'baru_masuk', 'is_demo' => true]);
        $this->createReport(['title' => 'Nyata baru', 'status' => 'baru_masuk']);

        $home = $this->panggilStatistikNyata(HomeController::class);
        $this->assertSame(2, $home['total']['nilai']);
        $this->assertSame(1, $home['wilayah']['nilai']);
        $this->assertSame(1, $home['ditindaklanjuti']['nilai']);
        $this->assertSame(2, $home['teridentifikasi']['nilai']);

        $admin = $this->panggilStatistikNyata(AdminController::class);
        // Hunt 21 r16: total_titik = marker NON-demo saja (= 2,
        // sama definisi dengan counter hero lain); marker demo
        // yang tampil di peta dihitung terpisah di
        // total_titik_demo (= 2) dan dilabeli DATA DEMO di pil.
        // ZIP #131: dashboard sama website — mode demo menghitung
        // demo berlabel (total_titik = marker demo).
        $this->assertSame(2, $admin['total_titik']);
        $this->assertSame(0, $admin['total_titik_demo']);
        $this->assertSame(2, $admin['baru_hari_ini']);
        $this->assertSame(1, $admin['diteruskan']);
        $this->assertSame(0, $admin['selesai']);
        // H20-M8: menunggu = antrean (1 baru nyata).
        $this->assertSame(1, $admin['menunggu']);
    }

    // ------------------------------------------------------------------
    // H17-r09 — amankanSelCsv: BOM + zero-width + bidi di depan
    // ------------------------------------------------------------------

    private function amankanSelCsv(string $nilai): string
    {
        $method = new \ReflectionMethod(AdminController::class, 'amankanSelCsv');
        $method->setAccessible(true);

        return $method->invoke(app(AdminController::class), $nilai);
    }

    public function test_r09_amankan_sel_csv_strip_bom_dan_zero_width(): void
    {
        // BOM + '=' / zero-width + '=' / bidi + '=' → dinetralisasi.
        $this->assertSame("'=2+2", $this->amankanSelCsv("\u{FEFF}=2+2"));
        $this->assertSame("'=2+2", $this->amankanSelCsv("\u{200B}=2+2"));
        $this->assertSame("'=2+2", $this->amankanSelCsv("\u{202E}=2+2"));
        // Campuran: zero-width + spasi + rumus.
        $this->assertSame("'=2+2", $this->amankanSelCsv("\u{200B} =2+2"));
        // Nilai normal tetap utuh (tanpa apostrof); rumus polos
        // tetap dinetralisasi seperti sebelumnya.
        $this->assertSame('Jalan rusak', $this->amankanSelCsv('Jalan rusak'));
        $this->assertSame("'=2+2", $this->amankanSelCsv('=2+2'));
    }

    // ------------------------------------------------------------------
    // H17-r10 — pesan batas dukungan: 24 jam, bukan "besok"
    // ------------------------------------------------------------------

    public function test_r10_pesan_batas_dukungan_global_24_jam(): void
    {
        $warga = $this->masukSebagaiWarga(); // Hunt 22 M10: global per akun
        $reports = [];
        for ($i = 0; $i < 21; $i++) {
            $reports[] = $this->createReport(['title' => "Laporan dukung r10 {$i}", 'status' => 'diteruskan']);
        }

        $ipHash = hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));
        $baris = [];
        for ($i = 0; $i < 20; $i++) {
            $baris[] = [
                'report_id' => $reports[$i]->id,
                'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
                'ip_hash' => $ipHash,
                'user_id' => $warga->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('report_supports')->insert($baris);

        $this->post('/permasalahan/'.$reports[20]->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Batas dukungan akun Anda sudah tercapai (maksimal '.\App\Services\SupportService::DUKUNGAN_HARIAN_PER_AKUN.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.');
    }

    // ------------------------------------------------------------------
    // H17-r12 — hint dukungan di halaman detail
    // ------------------------------------------------------------------

    public function test_r12_hint_dukungan_menunggu_admin(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee('Dukungan dibuka setelah laporan disetujui untuk diteruskan.')
            ->assertDontSee('Dukungan dibuka setelah laporan diverifikasi admin.');
    }
}
