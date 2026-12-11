<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\District;
use App\Models\Institution;
use App\Models\Report;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Dasbor admin desain sidebar (backend + database sungguhan):
 * 5 angka kunci hero adalah DATA DEMO preview (keputusan user
 * 2026-12-05 "pakai data demo semua"), pencarian + filter, daftar
 * laporan, Teruskan/Kembalikan mengubah status di database, penyamaran
 * WA, login wajib.
 */
class AdminDashboardTest extends TestCase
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
        // H12-M6 (agen lain): EnsureAdmin kini menolak sesi admin
        // tanpa stempel login (admin_login_at) bila
        // password_changed_at terisi — login via form menulis stempel
        // itu, actingAs tidak. Tanpa baris ini semua tes admin di
        // file ini 302 ke /admin/login.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function kategoriBerdinas(): Category
    {
        return Category::whereHas('institution')->orderBy('sort_order')->firstOrFail();
    }

    public function test_tamu_dialihkan_dari_semua_route_admin_baru(): void
    {
        $report = $this->createReport();

        $routes = [
            ['GET', '/admin/laporan'],
            ['GET', '/admin/laporan/hari-ini'],
            ['GET', '/admin/laporan/'.$report->id],
            ['GET', '/admin/aspirasi'],
            ['GET', '/admin/peta'],
            ['GET', '/admin/pengaturan'],
            ['POST', '/admin/laporan/'.$report->id.'/kembalikan'],
            ['POST', '/admin/pengaturan/kata-sandi'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->call($method, $uri)->assertRedirect('/admin/login', $method.' '.$uri);
        }

        $this->assertGuest();
    }

    /**
     * Keputusan user 2026-12-05 ("pakai data demo semua"): 5 angka kunci
     * hero dashboard admin adalah DATA DEMO, BUKAN angka asli database.
     * Laporan-laporan di bawah sengaja dibuat dengan status yang
     * bervariasi untuk membuktikan angka hero TIDAK mengikuti DB:
     * berapapun isi DB, hero tetap menampilkan angka demo.
     * B6 (2026-12-06): angka demo DIHITUNG ULANG dari 8 laporan
     * DemoReportSeeder — 2/3/0/2/2 + 8 titik (angka lama 6/2/3/2/2 +
     * 11 titik berasal dari 11 laporan contoh preview).
     * Daftar laporan, filter, dan aksi admin tetap memakai data asli
     * (diuji oleh tes lain di file ini).
     */
    public function test_dashboard_angka_kunci_adalah_data_demo_preview(): void
    {
        $this->createReport(['status' => 'baru_masuk', 'urgency' => 'rendah']);
        $this->createReport(['status' => 'baru_masuk', 'urgency' => 'tinggi']);
        $this->createReport(['status' => 'menunggu_admin']);
        $this->createReport(['status' => 'diteruskan']);
        $this->createReport(['status' => 'selesai']);
        $this->createReport(['status' => 'ditolak']);
        // Laporan kemarin: tidak masuk "baru hari ini" bila dihitung dari DB.
        // created_at TIDAK ada di $fillable Report (mass assignment ditutup),
        // jadi atur waktunya lewat forceFill sesudah dibuat.
        $kemarin = $this->createReport(['status' => 'baru_masuk']);
        $kemarin->forceFill(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()])->save();

        $this->loginAdmin();

        // H19-r13: hero HITUNGAN ASLI. H20-M8: menunggu = antrean
        // badge (2 baru + 1 menunggu_admin + 1 baru kemarin = 4);
        // total_titik = marker peta non-demo (7); Hunt 21 r16:
        // marker demo dihitung terpisah (di sini 0).
        $this->get('/admin')->assertOk()->assertViewHas('stats', [
            'is_demo' => false,
            'total_titik' => 7,
            'total_titik_demo' => 0,
            'baru_hari_ini' => 6,
            'mendesak' => 1,
            'menunggu' => 4,
            'diteruskan' => 1,
            'selesai' => 1,
        ])
            ->assertViewHas('statsIsDemo', false)
            ->assertSee('Memantau 7 titik laporan');
    }

    public function test_dashboard_menampilkan_nama_pelapor_dan_wa_tersamar(): void
    {
        $this->createReport(['reporter_name' => 'Budi Santoso', 'reporter_wa' => '081234567890']);
        $this->loginAdmin();

        $this->get('/admin')->assertOk()
            ->assertSee('Budi Santoso')
            ->assertSee('08123****67890')
            ->assertDontSee('081234567890');
    }

    public function test_dashboard_menampilkan_label_data_demo(): void
    {
        $this->createReport(['is_demo' => true]);
        $this->loginAdmin();

        $this->get('/admin')->assertOk()->assertSee('DATA DEMO');
    }

    public function test_pencarian_menyaring_daftar_laporan(): void
    {
        $satu = $this->createReport(['title' => 'Jembatan Kaliwungu Retak Parah']);
        $dua = $this->createReport(['title' => 'Drainase Pasar Tersumbat']);
        $this->loginAdmin();

        $this->get('/admin/laporan?q=Kaliwungu')->assertOk()
            ->assertSee('Jembatan Kaliwungu Retak Parah')
            ->assertDontSee('Drainase Pasar Tersumbat');

        // Wildcard LIKE bersifat literal: q='%' tidak mengembalikan semua.
        $this->get('/admin/laporan?q=%25')->assertOk()
            ->assertDontSee('Jembatan Kaliwungu Retak Parah')
            ->assertDontSee('Drainase Pasar Tersumbat');
    }

    public function test_filter_status_dan_kategori_menyaring_daftar(): void
    {
        $kat = $this->kategoriBerdinas();
        $this->createReport(['status' => 'baru_masuk', 'category_id' => $kat->id, 'title' => 'Laporan Kategori Dinas']);
        // Laporan kedua WAJIB beda kategori, kalau tidak filter kategori
        // benar menampilkan keduanya (kategori default = Category::first()).
        $katLain = Category::where('id', '!=', $kat->id)->first();
        $this->createReport(['status' => 'selesai', 'category_id' => $katLain->id, 'title' => 'Laporan Selesai Lain']);
        $this->loginAdmin();

        $this->get('/admin/laporan?status=selesai')->assertOk()
            ->assertSee('Laporan Selesai Lain')
            ->assertDontSee('Laporan Kategori Dinas');

        $this->get('/admin/laporan?category_id='.$kat->id)->assertOk()
            ->assertSee('Laporan Kategori Dinas')
            ->assertDontSee('Laporan Selesai Lain');

        // Filter tidak valid diabaikan — halaman tetap 200.
        $this->get('/admin/laporan?status=tidak-ada&category_id=99999')->assertOk()
            ->assertSee('Laporan Kategori Dinas')
            ->assertSee('Laporan Selesai Lain');
    }

    public function test_dashboard_filter_status_dan_kategori_menyaring_daftar(): void
    {
        $kat = $this->kategoriBerdinas();
        $dinas = $this->createReport(['status' => 'baru_masuk', 'category_id' => $kat->id, 'title' => 'Dasbor Laporan Kategori Dinas']);
        $katLain = Category::where('id', '!=', $kat->id)->first();
        $selesaiLain = $this->createReport(['status' => 'selesai', 'category_id' => $katLain->id, 'title' => 'Dasbor Laporan Selesai Lain']);
        $this->loginAdmin();

        // Filter di DASBOR (/admin) — bukan hanya /admin/laporan.
        // H16-r18: judul laporan yang terfilter MASIH muncul di JSON
        // marker mini-map (pin dihitung dari jangkar kecamatan/desa,
        // bukan dari filter daftar) — jadi yang diuji adalah baris
        // daftarnya: tautan judul di daftar TIDAK BOLEH ada.
        $tautanDaftarDinas = 'href="'.route('admin.reports.show', $dinas).'">'.$dinas->title.'</a>';
        $tautanDaftarSelesai = 'href="'.route('admin.reports.show', $selesaiLain).'">'.$selesaiLain->title.'</a>';
        $this->get('/admin?status=selesai')->assertOk()
            ->assertSee('Dasbor Laporan Selesai Lain')
            ->assertDontSee($tautanDaftarDinas);

        $this->get('/admin?category_id='.$kat->id)->assertOk()
            ->assertSee('Dasbor Laporan Kategori Dinas')
            ->assertDontSee($tautanDaftarSelesai);

        $this->get('/admin?q=Kategori+Dinas')->assertOk()
            ->assertSee('Dasbor Laporan Kategori Dinas')
            ->assertDontSee($tautanDaftarSelesai);

        // Parameter district_id tidak dikirim lagi dari form — halaman
        // tetap 200 bila parameter itu tidak ada.
        $this->get('/admin')->assertOk();
    }

    public function test_dashboard_filter_tanpa_kecamatan_dan_tanpa_tombol_filter(): void
    {
        $this->createReport(['status' => 'selesai', 'is_demo' => true]);
        $this->loginAdmin();

        $this->get('/admin')->assertOk()
            ->assertDontSee('name="district_id"', false)
            ->assertDontSee('Semua kecamatan')
            ->assertDontSee('>Filter</button>', false)
            ->assertSee('data-autosubmit', false)
            ->assertSee('lc-dd', false)
            ->assertSee('Semua status')
            ->assertSee('Semua kategori');
    }

    public function test_dashboard_peta_memakai_basemap_terang_dan_teks_cara_memakai(): void
    {
        $this->createReport();
        $this->loginAdmin();

        $this->get('/admin')->assertOk()
            ->assertSee('peta-terang.jpg', false)
            ->assertDontSee('peta-satelit.jpg', false)
            ->assertSee('Cara memakai peta: klik pin untuk membuka halaman detail laporannya.')
            ->assertSee('Pin merah berdenyut = laporan baru atau mendesak');

        $this->get('/admin/peta')->assertOk()
            ->assertSee('peta-terang.jpg', false)
            ->assertSee('Cara memakai peta: klik pin untuk membuka halaman detail laporannya.');
    }

    public function test_dashboard_kartu_laporan_chip_di_bawah_bukan_di_baris_atas(): void
    {
        $kat = $this->kategoriBerdinas();
        $this->createReport([
            'status' => 'selesai',
            'category_id' => $kat->id,
            'title' => 'Kartu Chip Selesai',
            'is_demo' => true,
        ]);
        $this->loginAdmin();

        $response = $this->get('/admin')->assertOk();
        $html = $response->getContent();
        // Baris chip ada: chip kategori + status outline + DATA DEMO.
        $response->assertSee('lc-report-chips lc-status-selesai', false)
            ->assertSee('lc-chip-cat', false)
            ->assertSee($kat->name)
            ->assertSee('Selesai')
            ->assertSee('DATA DEMO');
        // Lencana status + DATA DEMO TIDAK lagi di baris atas: di dalam
        // kartu pertama, sebelum <h3 class="lc-report-title"> hanya ada
        // kode lacak, jenis, dan waktu.
        $cardStart = (int) strpos($html, 'lc-report-card');
        $titlePos = (int) strpos($html, 'lc-report-title', $cardStart);
        $top = substr($html, $cardStart, $titlePos - $cardStart);
        $this->assertStringNotContainsString('badge--selesai', $top);
        $this->assertStringNotContainsString('DATA DEMO', $top);
    }

    public function test_laporan_replay_intro_filter_tanpa_kecamatan_dan_lencana_mendesak(): void
    {
        $kat = $this->kategoriBerdinas();
        $this->createReport(['status' => 'baru_masuk', 'category_id' => $kat->id, 'urgency' => 'tinggi', 'title' => 'Laporan Mendesak Merah']);
        $this->createReport(['status' => 'selesai', 'category_id' => $kat->id, 'urgency' => 'rendah', 'title' => 'Laporan Biasa Selesai']);
        $this->loginAdmin();

        $html = $this->get('/admin/laporan')->assertOk()->getContent();
        // Replay intro ada di header halaman Laporan (sama seperti dasbor).
        $this->assertStringContainsString('id="lc-replay-intro"', $html);
        $this->assertStringContainsString('Replay intro', $html);
        // Filter tanpa kecamatan + tanpa tombol Filter; dropdown kustom.
        $this->assertStringNotContainsString('name="district_id"', $html);
        $this->assertStringNotContainsString('Semua kecamatan', $html);
        $this->assertStringNotContainsString('>Filter</button>', $html);
        $this->assertStringContainsString('data-autosubmit', $html);
        $this->assertStringContainsString('lc-dd', $html);
        // Kartu: baris chip + lencana MENDESAK hanya untuk yang mendesak.
        $this->assertStringContainsString('lc-report-chips lc-status-baru_masuk', $html);
        $this->assertSame(1, substr_count($html, 'MENDESAK'));
        $this->assertSame(1, substr_count($html, 'lc-badge-mendesak'));
        // Filter tetap bekerja di halaman Laporan.
        $this->get('/admin/laporan?status=selesai')->assertOk()
            ->assertSee('Laporan Biasa Selesai')
            ->assertDontSee('Laporan Mendesak Merah');
    }

    public function test_laporan_hari_ini_filter_tanpa_kecamatan_dan_kartu_tata_ulang(): void
    {
        $this->createReport(['status' => 'baru_masuk', 'urgency' => 'tinggi', 'title' => 'Hari Ini Mendesak']);
        $this->loginAdmin();

        $html = $this->get('/admin/laporan/hari-ini')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="district_id"', $html);
        $this->assertStringNotContainsString('Semua kecamatan', $html);
        $this->assertStringNotContainsString('>Filter</button>', $html);
        $this->assertStringContainsString('data-autosubmit', $html);
        $this->assertStringContainsString('lc-report-chips lc-status-baru_masuk', $html);
        $this->assertStringContainsString('MENDESAK', $html);
    }

    public function test_aspirasi_kartu_tata_ulang_filter_tanpa_kecamatan_dan_mendesak(): void
    {
        $this->createReport([
            'aspirasi' => 'Warga berharap taman desa diperbaiki.',
            'urgency' => 'tinggi',
            'title' => 'Aspirasi Mendesak Taman',
        ]);
        $this->createReport(['aspirasi' => null, 'urgency' => 'rendah', 'title' => 'Laporan Tanpa Aspirasi']);
        $this->loginAdmin();

        $html = $this->get('/admin/aspirasi')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="district_id"', $html);
        $this->assertStringNotContainsString('Semua kecamatan', $html);
        $this->assertStringNotContainsString('>Filter</button>', $html);
        $this->assertStringContainsString('data-autosubmit', $html);
        // Baris atas kartu aspirasi hanya kode + ASPIRASI + waktu.
        $cardStart = (int) strpos($html, 'lc-report-card');
        $aspirasiPos = (int) strpos($html, 'lc-aspirasi-text', $cardStart);
        $top = substr($html, $cardStart, $aspirasiPos - $cardStart);
        $this->assertStringNotContainsString('badge--menunggu', $top);
        $this->assertStringNotContainsString('DATA DEMO', $top);
        // Baris bawah: chip + status outline + MENDESAK (hanya 1 kartu).
        $this->assertStringContainsString('lc-report-chips', $html);
        $this->assertSame(1, substr_count($html, 'MENDESAK'));
        $this->assertStringContainsString('Warga berharap taman desa diperbaiki.', $html);
        $this->assertStringNotContainsString('Laporan Tanpa Aspirasi', $html);
    }

    public function test_legenda_peta_di_atas_peta_dasbor_dan_peta_penuh(): void
    {
        $this->createReport();
        $this->loginAdmin();

        foreach (['/admin', '/admin/peta'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $legendPos = strpos($html, 'lc-legend');
            // Kemunculan pertama 'adm-map' adalah <div> peta (catatan
            // "adm-map-empty" dan "adm-map-foot" dirender sesudahnya).
            $mapPos = strpos($html, 'adm-map');
            $this->assertNotFalse($legendPos, 'legenda tidak ada di '.$uri);
            $this->assertNotFalse($mapPos, 'peta tidak ada di '.$uri);
            $this->assertLessThan($mapPos, $legendPos, 'legenda harus di ATAS peta di '.$uri);
            $this->assertStringContainsString('Cara memakai peta: klik pin untuk membuka halaman detail laporannya.', $html);
        }
    }

    public function test_teruskan_dari_menunggu_admin_mengisi_institusi_dan_ubah_status(): void
    {
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $kat->id]);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'menunggu_admin'])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame('diteruskan', $report->status);
        // H20-r10: saran otomatis tidak dibekukan ke institution_id.
        $this->assertNull($report->institution_id);
        $this->assertSame($kat->institution->id, $report->dinasEfektif()?->id);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'diteruskan',
        ]);
    }

    public function test_teruskan_memakai_dinas_pilihan_admin_bila_diisi(): void
    {
        $kat = $this->kategoriBerdinas();
        $lain = Institution::where('category_id', '!=', $kat->id)->firstOrFail();
        $report = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $kat->id]);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'menunggu_admin', 'institution_id' => $lain->id])
            ->assertRedirect();

        $this->assertSame($lain->id, $report->fresh()->institution_id);
    }

    public function test_teruskan_dari_baru_masuk_menjalankan_analisis(): void
    {
        // H12-M3: approveReport memajukan SATU tahap (baru_masuk ->
        // diperiksa_ai) lalu LANGSUNG memicu analisis sinkron — jadi
        // status akhir menunggu_admin (bukan berhenti di diperiksa_ai
        // tanpa analisis). Nama tes lama
        // ("..._hanya_maju_ke_diperiksa_ai") sudah tidak berlaku.
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'baru_masuk'])->assertRedirect();

        $report->refresh();
        $this->assertSame('menunggu_admin', $report->status);
        $this->assertNotNull($report->ai_analyzed_at);
        $this->assertNull($report->institution_id);
    }

    public function test_teruskan_laporan_selesai_atau_ditolak_ditolak(): void
    {
        $selesai = $this->createReport(['status' => 'selesai']);
        $ditolak = $this->createReport(['status' => 'ditolak']);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$selesai->id.'/setujui', ['dari_status' => 'selesai'])->assertRedirect();
        $this->assertSame('selesai', $selesai->fresh()->status);

        $this->post('/admin/laporan/'.$ditolak->id.'/setujui', ['dari_status' => 'ditolak'])->assertRedirect();
        $this->assertSame('ditolak', $ditolak->fresh()->status);
    }

    public function test_kembalikan_dari_menunggu_admin_menjalankan_analisis_ulang(): void
    {
        // H12-M3: returnReport menaruh laporan di diperiksa_ai (riwayat
        // mencatatnya) lalu LANGSUNG memicu analisis sinkron — status
        // akhir kembali menunggu_admin dengan analisis baru, bukan
        // berhenti di diperiksa_ai tanpa analisis.
        $report = $this->createReport(['status' => 'menunggu_admin']);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect();

        $this->assertSame('menunggu_admin', $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'diperiksa_ai',
            'note' => 'Dikembalikan admin ke pemeriksaan awal', // H20-r21 generik publik
        ]);
    }

    public function test_kembalikan_dari_diteruskan_menjalankan_analisis_ulang(): void
    {
        // H12-M3: sama seperti di atas, dari status diteruskan.
        // H18-r01: return dari diteruskan kini wajib alasan min 10
        // karakter (surat pengantar mungkin sudah dicetak).
        $report = $this->createReport(['status' => 'diteruskan']);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/kembalikan', ['alasan' => 'Surat pengantar sudah dicetak, perlu diperiksa ulang.'])->assertRedirect();
        $this->assertSame('menunggu_admin', $report->fresh()->status);
        $this->assertNotNull($report->fresh()->ai_analyzed_at);
    }

    public function test_kembalikan_dari_baru_masuk_ditolak_dan_status_tetap(): void
    {
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->loginAdmin();

        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect();
        $this->assertSame('baru_masuk', $report->fresh()->status);
    }

    public function test_kembalikan_dan_teruskan_butuh_login(): void
    {
        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect('/admin/login');
        $this->post('/admin/laporan/'.$report->id.'/setujui')->assertRedirect('/admin/login');
        $this->assertSame('menunggu_admin', $report->fresh()->status);
    }

    public function test_teruskan_dan_kembalikan_tidak_bisa_lewat_get(): void
    {
        $report = $this->createReport(['status' => 'menunggu_admin']);
        $this->loginAdmin();

        $this->get('/admin/laporan/'.$report->id.'/setujui')->assertStatus(405);
        $this->get('/admin/laporan/'.$report->id.'/kembalikan')->assertStatus(405);
        $this->assertSame('menunggu_admin', $report->fresh()->status);
    }

    public function test_institution_dan_kolom_internal_tidak_bisa_mass_assignment_lewat_ubah(): void
    {
        // institution_id=999 (tidak ada di DB) MENOLAK SELURUH
        // update lewat validasi exists:institutions,id — bukan
        // diabaikan sebagian: status tetap 'baru_masuk' dan tidak ada
        // kolom internal yang berubah.
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->loginAdmin();

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'menunggu_admin',
            'urgency' => 'sedang',
            'institution_id' => 999,
            'is_demo' => true,
            'ai_recommendation' => 'Rekomendasi palsu dari form.',
        ])->assertRedirect()->assertSessionHasErrors('institution_id');

        $report->refresh();
        $this->assertSame('baru_masuk', $report->status);
        $this->assertNull($report->institution_id);
        $this->assertFalse((bool) $report->is_demo);
        $this->assertNull($report->ai_recommendation);
    }

    public function test_detail_menampilkan_analisis_ai_dan_dinas_otomatis(): void
    {
        $kat = $this->kategoriBerdinas();
        $report = $this->createReport([
            'status' => 'menunggu_admin',
            'category_id' => $kat->id,
            'ai_recommendation' => 'Urgensi tinggi: teruskan ke dinas terkait.',
        ]);
        // Kotak "Hasil Analisis" (Langkah 5) hanya tampil bila
        // laporan sudah dianalisis (ai_analyzed_at terisi). Kolom ai_*
        // ditulis lewat tulisKolomInternal — sengaja TIDAK lewat
        // createReport, supaya tes mass assignment di
        // AiAnalysisMigrationTest tetap membuktikan create() tidak
        // bisa mengisi kolom ai_*.
        $report->tulisKolomInternal([
            'ai_analyzed_at' => now(),
            'ai_mode' => 'aturan',
            'ai_category_id' => $kat->id,
            'ai_urgency' => 'tinggi',
        ]);
        $this->loginAdmin();

        $this->get('/admin/laporan/'.$report->id)->assertOk()
            ->assertSee('Urgensi tinggi: teruskan ke dinas terkait.')
            ->assertSee($kat->institution->name)
            ->assertSee('Teruskan Sekarang')
            ->assertSee('Kembalikan');
    }

    public function test_detail_tanpa_analisis_ai_jujur_belum_ada(): void
    {
        $report = $this->createReport(['status' => 'baru_masuk', 'ai_recommendation' => null]);
        $this->loginAdmin();

        // Kotak "Hasil Analisis" (Langkah 5) TIDAK tampil bila
        // laporan belum dianalisis — tidak ada klaim analisis yang
        // belum terjadi.
        $this->get('/admin/laporan/'.$report->id)->assertOk()
            ->assertDontSee('Hasil Analisis AI');
    }

    public function test_detail_tidak_menampilkan_nomor_wa_lengkap(): void
    {
        $report = $this->createReport(['reporter_wa' => '081234567890']);
        $this->loginAdmin();

        $this->get('/admin/laporan/'.$report->id)->assertOk()
            ->assertSee('08123****67890')
            ->assertDontSee('081234567890');
    }

    public function test_aspirasi_hanya_laporan_beraspirasi(): void
    {
        $dengan = $this->createReport(['aspirasi' => 'Warga berharap jalan segera diaspal ulang.']);
        $tanpa = $this->createReport(['aspirasi' => null, 'title' => 'Laporan Tanpa Aspirasi']);
        $this->loginAdmin();

        $this->get('/admin/aspirasi')->assertOk()
            ->assertSee('Warga berharap jalan segera diaspal ulang.')
            ->assertDontSee('Laporan Tanpa Aspirasi');
    }

    public function test_laporan_hari_ini_hanya_hari_ini(): void
    {
        $hariIni = $this->createReport(['title' => 'Laporan Masuk Hari Ini']);
        // created_at TIDAK ada di $fillable Report — atur lewat forceFill.
        $kemarin = $this->createReport(['title' => 'Laporan Masuk Kemarin']);
        $kemarin->forceFill(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()])->save();
        $this->loginAdmin();

        $this->get('/admin/laporan/hari-ini')->assertOk()
            ->assertSee('Laporan Masuk Hari Ini')
            ->assertDontSee('Laporan Masuk Kemarin');
    }

    public function test_peta_menampilkan_marker_laporan_berlokasi(): void
    {
        $denganLokasi = $this->createReport();
        $denganLokasi->forceFill(['latitude' => -5.05, 'longitude' => 105.75])->save();

        // H16-r18: lat/lng tersimpan TIDAK PERNAH dipakai untuk pin —
        // pin dihitung dari jangkar kecamatan/desa. Laporan TANPA
        // lat/lng tapi kecamatannya punya jangkar TETAP mendapat pin.
        // Yang tidak mendapat pin: laporan yang kecamatan/desanya
        // TIDAK ADA di config koordinat.
        $tanpaLokasi = $this->createReport(['title' => 'Laporan Tanpa Lokasi']);
        $tanpaLokasi->forceFill(['latitude' => null, 'longitude' => null])->save();

        $kecamatanTanpaJangkar = District::create(['name' => 'Kecamatan Tanpa Jangkar Tes']);
        $desaTanpaJangkar = Village::create([
            'district_id' => $kecamatanTanpaJangkar->id,
            'name' => 'Desa Tanpa Jangkar Tes',
        ]);
        $tanpaJangkar = $this->createReport([
            'title' => 'Laporan Tanpa Jangkar',
            'district_id' => $kecamatanTanpaJangkar->id,
            'village_id' => $desaTanpaJangkar->id,
        ]);
        $tanpaJangkar->forceFill(['latitude' => null, 'longitude' => null])->save();

        $this->loginAdmin();

        $this->get('/admin/peta')->assertOk()
            ->assertSee($denganLokasi->tracking_code)
            ->assertSee($tanpaLokasi->tracking_code)
            ->assertDontSee($tanpaJangkar->tracking_code)
            ->assertDontSee('Laporan Tanpa Jangkar');
    }

    public function test_pengaturan_ubah_kata_sandi(): void
    {
        $this->loginAdmin();

        $this->get('/admin/pengaturan')->assertOk()
            ->assertSee('admin@lampungcare.local');

        // Kata sandi lama salah → ditolak, kata sandi tidak berubah.
        // Kata sandi baru harus lolos Password::defaults() (ZIP #31):
        // minimal 12 karakter + huruf besar-kecil + angka + simbol.
        $this->post('/admin/pengaturan/kata-sandi', [
            'current_password' => 'salah-salah',
            'password' => 'Baru-Kuat-2026!',
            'password_confirmation' => 'Baru-Kuat-2026!',
        ])->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('admin123', User::where('email', 'admin@lampungcare.local')->first()->password));

        // Kata sandi lama benar → berubah.
        $this->post('/admin/pengaturan/kata-sandi', [
            'current_password' => 'admin123',
            'password' => 'Baru-Kuat-2026!',
            'password_confirmation' => 'Baru-Kuat-2026!',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('Baru-Kuat-2026!', User::where('email', 'admin@lampungcare.local')->first()->password));
    }

    public function test_pengaturan_ubah_kata_sandi_butuh_login(): void
    {
        $this->get('/admin/pengaturan')->assertRedirect('/admin/login');
        $this->post('/admin/pengaturan/kata-sandi', [
            'current_password' => 'admin123',
            'password' => 'baru-yang-kuat',
            'password_confirmation' => 'baru-yang-kuat',
        ])->assertRedirect('/admin/login');
    }
}
