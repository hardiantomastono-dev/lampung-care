<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoReportSeeder;
use Database\Seeders\DemoStorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Test fitur BRIEF-FITUR (2026-12-04): Pantau, Detail, Dukung Aspirasi,
 * Cerita, filter peta, tracking 6 tahap, admin diperluas, demo:clear.
 */
class FiturBaruTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // S-08: InstitutionSeeder ikut di-seed (seperti semua kelas
        // test admin lain) — pemetaan produksi: semua kategori
        // kecuali "Lainnya" punya dinas otomatis. Tanpa ini,
        // penerusan dari menunggu_admin selalu gagal validasi dinas
        // karena tidak ada kategori yang punya institusi.
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        $this->seedLookupData();
    }


    /** Admin untuk aksi dasbor (kata sandi dibuat di sini, khusus test). */
    private function loginAdmin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->password = Hash::make('rahasia-admin-test');
        $admin->save();

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    // ------------------------------------------------------------------
    // 1. Dashboard Pantau Lampung — DIHAPUS 2026-12-06 atas permintaan
    //    user ("pantau buang aja"): /pantau kini 404.
    // ------------------------------------------------------------------

    public function test_pantau_dihapus_404(): void
    {
        $this->get('/pantau')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // 2. Detail Permasalahan
    // ------------------------------------------------------------------

    public function test_detail_laporan_tampil_narasi_tanpa_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Status disetujui (diteruskan — opsi 1, 2026-12-07): narasi hanya tampil di
        // detail publik sesudah disetujui —
        // laporan baru_masuk menyembunyikan kronologi/dampak/aspirasi.
        $report = $this->createReport([
            'kronologi' => 'Kronologi unik jembatan retak.',
            'dampak' => 'Dampak unik anak terlambat sekolah.',
            'aspirasi' => 'Aspirasi unik perbaiki segera.',
            'urgency' => 'tinggi',
            'status' => 'diteruskan',
        ]);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee($report->title)
            ->assertSee('Kronologi unik jembatan retak.')
            ->assertSee('Dampak unik anak terlambat sekolah.')
            ->assertSee('Aspirasi unik perbaiki segera.')
            ->assertSee('Mengapa Permasalahan Ini Penting?')
            ->assertSee('Urgensi: Tinggi')
            ->assertSee('Dukung Aspirasi')
            ->assertSee('0')
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee('RT 03 RW 01');
    }

    public function test_detail_kode_format_salah_404(): void
    {
        $this->get('/permasalahan/salah')->assertNotFound();
        $this->get('/permasalahan/LC-AAAAAAAA')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // 3. Dukung Aspirasi (anti-abuse)
    // ------------------------------------------------------------------

    public function test_dukung_pertama_berhasil_kedua_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // R11-17: dukungan diblokir sampai laporan disetujui.
        $report = $this->createReport(['status' => 'diteruskan']);

        // Dukungan pertama: tercatat, cookie token disetel.
        $response = $this->post('/permasalahan/'.$report->public_id.'/dukung');
        $response->assertRedirect();
        $this->assertSame(1, ReportSupport::count());
        $this->assertNotNull($response->getCookie('lc_support'));

        // Token mentah TIDAK tersimpan di database (hanya hash SHA-256).
        $dukungan = ReportSupport::first();
        $this->assertSame(64, strlen($dukungan->token_hash));
        $this->assertSame(64, strlen($dukungan->ip_hash));
        $this->assertNotSame($response->getCookie('lc_support')->getValue(), $dukungan->token_hash);

        // Dukungan kedua dari browser yang sama (cookie sama): ditolak,
        // jumlah tetap 1, pesan "sudah mendukung".
        $token = $response->getCookie('lc_support')->getValue();
        $this->withCookie('lc_support', $token)
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertRedirect();
        $this->assertSame(1, ReportSupport::count());

        // Halaman detail kini menampilkan "Sudah Didukung" (nonaktif).
        $this->withCookie('lc_support', $token)
            ->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee('Sudah Didukung')
            ->assertSee('1');
    }

    public function test_dukung_browser_lain_ip_sama_hari_sama_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // A34: dukungan dibatasi sekali sehari per laporan per IP-hash
        // (server-side) — browser LAIN dari IP yang sama di hari yang
        // sama TIDAK bisa mendukung laporan yang sama lagi, meski
        // cookie-nya berbeda. Hunt 21 r12: akun yang sama kini
        // tertahan lebih dulu oleh ikatan akun, pesannya
        // "sebelumnya" (batas IP tetap berlaku untuk akun lain).
        // R11-17: dukungan diblokir sampai laporan disetujui.
        $report = $this->createReport(['status' => 'diteruskan']);

        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_success');

        $this->withCookie('lc_support', str_repeat('b', 64))
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');

        $this->assertSame(1, ReportSupport::count());
    }

    public function test_dukung_laporan_lain_ip_sama_hari_sama_boleh(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // A34: batas harian itu PER LAPORAN — IP yang sama tetap boleh
        // mendukung laporan LAIN di hari yang sama.
        // R11-17: dukungan diblokir sampai laporan disetujui.
        $pertama = $this->createReport(['title' => 'Laporan dukung A34 pertama', 'status' => 'diteruskan']);
        $kedua = $this->createReport(['title' => 'Laporan dukung A34 kedua', 'status' => 'diteruskan']);

        $this->post('/permasalahan/'.$pertama->public_id.'/dukung')
            ->assertSessionHas('support_success');

        $this->withCookie('lc_support', str_repeat('c', 64))
            ->post('/permasalahan/'.$kedua->public_id.'/dukung')
            ->assertSessionHas('support_success');

        $this->assertSame(2, ReportSupport::count());
    }

    public function test_dukung_laporan_ditolak_tidak_bisa(): void
    {
        $report = $this->createReport(['status' => 'ditolak']);

        $this->post('/permasalahan/'.$report->public_id.'/dukung');
        $this->assertSame(0, ReportSupport::count());
    }

    public function test_dukung_throttle_10_per_jam_per_ip(): void
    {
        // 10 dukungan ke 10 laporan berbeda (token berbeda tiap request
        // = browser berbeda) dari IP yang sama: lolos. Ke-11: 429.
        for ($i = 0; $i < 10; $i++) {
            $report = $this->createReport(['title' => 'Laporan throttle '.$i]);
            $this->withCookie('lc_support', str_repeat((string) ($i % 10), 64))
                ->post('/permasalahan/'.$report->public_id.'/dukung')
                ->assertRedirect();
        }

        $report = $this->createReport(['title' => 'Laporan throttle ke-11']);
        $this->withCookie('lc_support', str_repeat('z', 64))
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // 4. Cerita Masyarakat + seeder demo
    // ------------------------------------------------------------------

    public function test_cerita_demo_tampil_dengan_label(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Halaman /cerita DIHAPUS (A31) — cerita demo kini tampil di
        // seksi "Cerita Warga" beranda (label DATA DEMO tetap ada).
        // Beranda menampilkan 2 kartu (dua cerita terbit terbaru,
        // ZIP #93): "Berkilo-kilo Meter Demi Satu Ruang Kelas" +
        // "Jalan Pulang yang Makin Dalam Lubangnya"; cerita demo
        // ketiga tetap ada di database, hanya tidak tampil di beranda.
        $this->seed(DemoStorySeeder::class);

        $this->get('/')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Berkilo-kilo Meter Demi Satu Ruang Kelas')
            ->assertSee('Jalan Pulang yang Makin Dalam Lubangnya')
            ->assertSee('DATA DEMO')
            ->assertDontSee('Menyeberang Jembatan Sebelum Matahari Terbit');
        $this->assertSame(3, Story::where('is_demo', true)->count());
    }

    public function test_admin_crud_cerita_dan_terbit_tarik(): void
    {
        $this->loginAdmin();

        // Buat sebagai draf: tidak tampil di publik (seksi beranda).
        $this->post('/admin/cerita', [
            'title' => 'Cerita Admin Baru',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
            'author_name' => 'Warga Uji',
        ])->assertRedirect(route('admin.stories.index'));
        $this->get('/')->assertOk()->assertDontSee('Cerita Admin Baru');

        // Terbitkan: tampil di publik.
        $story = Story::where('title', 'Cerita Admin Baru')->firstOrFail();
        $this->post('/admin/cerita/'.$story->id.'/terbit')->assertRedirect();
        $this->get('/')->assertOk()->assertSee('Cerita Admin Baru');

        // Tarik: hilang lagi dari publik.
        $this->post('/admin/cerita/'.$story->id.'/tarik')->assertRedirect();
        $this->get('/')->assertOk()->assertDontSee('Cerita Admin Baru');

        // Hapus (H16-M4: hapus permanen wajib konfirmasi kata sandi).
        $this->delete('/admin/cerita/'.$story->id, [
            'current_password' => 'rahasia-admin-test',
        ])->assertRedirect();
        $this->assertNull(Story::find($story->id));
    }

    public function test_admin_cerita_guest_dialihkan_ke_login(): void
    {
        $this->get('/admin/cerita')->assertRedirect('/admin/login');
        $this->post('/admin/cerita', [])->assertRedirect('/admin/login');
    }

    // ------------------------------------------------------------------
    // 5. Peta interaktif: filter benar-benar menyaring marker
    // ------------------------------------------------------------------

    public function test_peta_filter_kategori_urgensi_status_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $jalan = $this->createReport([
            'title' => 'Jalan Filter',
            'category_id' => $this->category->id,
            'urgency' => 'tinggi',
            'status' => 'baru_masuk',
            'latitude' => -5.0,
            'longitude' => 105.6,
        ]);
        $lain = $this->createReport([
            'title' => 'Laporan Filter Lain',
            'category_id' => $this->otherCategory->id,
            'urgency' => 'rendah',
            'status' => 'selesai',
            'latitude' => -5.1,
            'longitude' => 105.7,
        ]);

        // Tanpa filter: keduanya ada.
        $semua = $this->getJson('/api/peta/markers')->json('markers');
        $this->assertCount(2, $semua);

        // Filter kategori: hanya yang cocok. A48 (ZIP #34): marker
        // TANPA 'kode' — identifikasi lewat 'public_id' +
        // 'detail_url', dan ketiadaan 'kode' dijaga. 'id' internal
        // DIHAPUS dari respons (2026-12-07, opsi 2): ID berurutan
        // membocorkan jumlah total laporan.
        $res = $this->getJson('/api/peta/markers?category_id='.$this->category->id)->json('markers');
        $this->assertCount(1, $res);
        // H10-10(a): laporan baru_masuk judulnya diganti teks pengganti
        // di marker — filter tetap dibuktikan lewat public_id.
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $res[0]['judul']);
        $this->assertSame($jalan->public_id, $res[0]['public_id']);
        $this->assertArrayNotHasKey('id', $res[0]);
        $this->assertStringContainsString($jalan->public_id, $res[0]['detail_url']);
        $this->assertArrayNotHasKey('kode', $res[0]);

        // Filter urgensi + status + kecamatan digabung.
        $res = $this->getJson('/api/peta/markers?urgency=tinggi&status=baru_masuk&district_id='.$this->district->id)->json('markers');
        $this->assertCount(1, $res);

        // Filter yang tidak cocok: kosong.
        $res = $this->getJson('/api/peta/markers?urgency=rendah&status=baru_masuk')->json('markers');
        $this->assertCount(0, $res);

        // Nilai filter tidak valid: diabaikan, bukan 500.
        $this->getJson('/api/peta/markers?urgency=super&status=ngawur&district_id=abc&category_id=-1')
            ->assertOk();
        // H12-r20: urutan marker deterministik terbaru-dulu (id desc)
        // — $lain dibuat sesudah $jalan, jadi $lain di indeks 0.
        $this->assertSame($lain->public_id, $this->getJson('/api/peta/markers')->json('markers.0.public_id'));
        $this->assertSame($jalan->public_id, $this->getJson('/api/peta/markers')->json('markers.1.public_id'));

        // Halaman /peta DIHAPUS (A31) — peta + chip filter kini di
        // beranda; legenda lama ("Menunggu Verifikasi"/"Dalam Proses")
        // ikut hilang bersama halaman itu.
        $this->get('/')->assertOk()
            ->assertSee('Semua')
            ->assertSee('Kesehatan')
            ->assertSee('Kebersihan &amp; Lingkungan', false)
            ->assertSee('Legenda')
            ->assertSee('Batas Lampung Timur');
    }

    public function test_peta_filter_status_ditolak_diabaikan_bukan_daftar_kosong(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ?status=ditolak diperlakukan sebagai tanpa filter status:
        // marker laporan berproses tetap ada, laporan ditolak tetap
        // tidak tampil — sama seperti daftar publik.
        $this->createReport([
            'title' => 'Laporan Peta Berproses',
            'status' => 'baru_masuk',
            'latitude' => -5.0,
            'longitude' => 105.6,
        ]);
        $this->createReport([
            'title' => 'Laporan Peta Ditolak',
            'status' => 'ditolak',
            'latitude' => -5.1,
            'longitude' => 105.7,
        ]);

        $markers = $this->getJson('/api/peta/markers?status=ditolak')->json('markers');
        $this->assertCount(1, $markers);
        // H10-10(a): laporan baru_masuk judulnya diganti teks pengganti.
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $markers[0]['judul']);
    }

    // ------------------------------------------------------------------
    // 6. Pelacakan 6 tahap
    // ------------------------------------------------------------------

    public function test_lacak_enam_tahap_untuk_tiap_status(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $kasus = [
            'baru_masuk' => ['Laporan diterima', 'Menunggu verifikasi', 'Menunggu verifikasi admin', 'Disetujui admin untuk diteruskan', 'Menunggu diteruskan ke instansi', 'Selesai'],
            'diperiksa_ai' => ['Laporan diterima', 'Menunggu verifikasi', 'Menunggu verifikasi admin', 'Disetujui admin untuk diteruskan', 'Menunggu diteruskan ke instansi', 'Selesai'],
            'menunggu_admin' => ['Laporan diterima', 'Menunggu verifikasi', 'Menunggu verifikasi admin', 'Disetujui admin untuk diteruskan', 'Menunggu diteruskan ke instansi', 'Selesai'],
            'diteruskan' => ['Laporan diterima', 'Menunggu verifikasi', 'Menunggu verifikasi admin', 'Disetujui admin untuk diteruskan', 'Menunggu diteruskan ke instansi', 'Selesai'],
            'selesai' => ['Laporan diterima', 'Menunggu verifikasi', 'Menunggu verifikasi admin', 'Disetujui admin untuk diteruskan', 'Menunggu diteruskan ke instansi', 'Selesai'],
        ];

        foreach ($kasus as $status => $label) {
            $report = $this->createReport(['status' => $status]);
            $stages = $report->displayStages();
            $this->assertCount(6, $stages, "Status {$status} harus punya 6 tahap.");
            $this->assertSame($label, array_column($stages, 'label'));
        }

        // Selesai: semua tahap done. Baru masuk: tahap 1 aktif
        // (berkedip). Menunggu admin: tahap 1–2 done, tahap 3 aktif
        // (berkedip) — tahap aktif TIDAK dihitung selesai supaya
        // dot-nya dapat class 'act' dan animasi trk-pulse jalan.
        $this->assertSame(['done', 'done', 'done', 'done', 'done', 'done'],
            array_column($this->createReport(['status' => 'selesai'])->displayStages(), 'state'));
        $this->assertSame(['active', 'pending', 'pending', 'pending', 'pending', 'pending'],
            array_column($this->createReport(['status' => 'baru_masuk'])->displayStages(), 'state'));
        $this->assertSame(['done', 'done', 'active', 'pending', 'pending', 'pending'],
            array_column($this->createReport(['status' => 'menunggu_admin'])->displayStages(), 'state'));

        // Halaman lacak menampilkan keenam label.
        $report = $this->createReport(['status' => 'selesai']);
        $this->get('/lacak/'.$report->tracking_code)->assertOk()
            ->assertSee('Selesai')
            ->assertSee('Menunggu diteruskan ke instansi');
    }

    // ------------------------------------------------------------------
    // 7. Dashboard admin diperluas
    // ------------------------------------------------------------------

    public function test_admin_dashboard_tampil_statistik(): void
    {
        $this->loginAdmin();
        $this->createReport();

        // Dasbor baru (desain sidebar, 2026-12-05): lima angka kunci +
        // daftar Laporan Masuk, bukan label dasbor lama.
        $this->get('/admin')->assertOk()
            ->assertSee('Dashboard Admin')
            ->assertSee('Baru Hari Ini')
            ->assertSee('Mendesak')
            ->assertSee('Menunggu Admin')
            ->assertSee('Diteruskan')
            ->assertSee('Selesai')
            ->assertSee('Laporan Masuk');

        // Tautan cerita pindah ke halaman Pengaturan.
        $this->get('/admin/pengaturan')->assertOk()
            ->assertSee('Kelola Cerita Lampung Care');
    }

    public function test_admin_setujui_maju_satu_tahap(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'menunggu_admin'])->assertRedirect();
        $this->assertSame('diteruskan', $report->fresh()->status);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'diteruskan',
        ]);
    }

    public function test_admin_tolak_wajib_alasan(): void
    {
        $this->loginAdmin();
        $report = $this->createReport();

        // Tanpa alasan: gagal validasi, status tidak berubah.
        $this->post('/admin/laporan/'.$report->id.'/tolak', ['alasan' => 'pendek'])
            ->assertSessionHasErrors('alasan');
        $this->assertSame('baru_masuk', $report->fresh()->status);

        // Dengan alasan: ditolak + tercatat di riwayat.
        $this->post('/admin/laporan/'.$report->id.'/tolak', ['alasan' => 'Foto tidak menunjukkan lokasi yang jelas.'])
            ->assertRedirect();
        $this->assertSame('ditolak', $report->fresh()->status);
    }

    public function test_admin_ubah_status_urgensi_narasi(): void
    {
        // Peta transisi melarang lompatan status: 'baru_masuk' TIDAK
        // bisa langsung ke 'diteruskan' — jalurnya baru_masuk ->
        // diperiksa_ai -> menunggu_admin -> diteruskan. Uji ubah
        // status+urgensi+narasi dari 'menunggu_admin' (satu langkah
        // sah menuju 'diteruskan').
        $this->loginAdmin();
        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'diteruskan',
            'urgency' => 'tinggi',
            'kronologi' => 'Kronologi dari admin.',
            'dampak' => 'Dampak dari admin.',
            'aspirasi' => 'Aspirasi dari admin.',
            'note' => 'Diteruskan ke Dinas PUPR.',
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect(route('admin.dashboard'));

        $report = $report->fresh();
        $this->assertSame('diteruskan', $report->status);
        $this->assertSame('tinggi', $report->urgency);
        $this->assertSame('Kronologi dari admin.', $report->kronologi);

        // Form ubah hanya untuk admin: guest dialihkan.
        $this->post('/admin/logout');
        $this->get('/admin/laporan/'.$report->id.'/ubah')->assertRedirect('/admin/login');
        $this->put('/admin/laporan/'.$report->id, ['status' => 'selesai', 'urgency' => 'rendah'])
            ->assertRedirect('/admin/login');
    }

    public function test_admin_ubah_status_tidak_valid_ditolak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport();

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'ngawur',
            'urgency' => 'tinggi',
        ])->assertSessionHasErrors('status');
        $this->assertSame('baru_masuk', $report->fresh()->status);
    }

    public function test_admin_ganti_foto_dibersihkan_dan_foto_lama_dihapus(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['photo_path' => 'reports/lama.jpg']);
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('reports/lama.jpg', 'isi-lama');

        $this->post('/admin/laporan/'.$report->id.'/foto', [
            'photo' => $this->realSmallJpeg('foto-baru.jpg'),
        ])->assertRedirect();

        $report = $report->fresh();
        $this->assertNotSame('reports/lama.jpg', $report->photo_path);
        $this->assertStringStartsWith('reports/', $report->photo_path);
        $this->assertFalse(\Illuminate\Support\Facades\Storage::disk('public')->exists('reports/lama.jpg'));
        // H20-r06: foto pengganti masuk disk privat 'foto'.
        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('foto')->exists($report->photo_path));
    }

    public function test_admin_ganti_foto_bukan_gambar_ditolak(): void
    {
        $this->loginAdmin();
        $report = $this->createReport();

        $this->post('/admin/laporan/'.$report->id.'/foto', [
            'photo' => \Illuminate\Http\UploadedFile::fake()->create('jahat.php', 100, 'text/php'),
        ])->assertSessionHasErrors('photo');
        $this->assertSame('reports/contoh.jpg', $report->fresh()->photo_path);
    }

    // ------------------------------------------------------------------
    // demo:clear menghapus SEMUA data demo (laporan + dukungan + cerita)
    // ------------------------------------------------------------------

    public function test_demo_clear_hapus_laporan_dukungan_dan_cerita_demo(): void
    {
        $this->seed(DemoReportSeeder::class);
        $this->seed(DemoStorySeeder::class);

        $demo = Report::where('tracking_code', 'LC-DEMO0001')->firstOrFail();
        ReportSupport::create([
            'report_id' => $demo->id,
            'token_hash' => hash('sha256', 'token-demo'),
            'ip_hash' => hash('sha256', '127.0.0.1'),
        ]);
        // Laporan asli + cerita asli harus selamat.
        $asli = $this->createReport(['title' => 'Laporan Asli Selamat']);
        $ceritaAsli = Story::create([
            'title' => 'Cerita Asli Selamat',
            'body' => str_repeat('Isi cerita asli. ', 10),
            'published_at' => now(),
        ]);

        $this->artisan('demo:clear')->assertExitCode(0);

        $this->assertSame(0, Report::where('is_demo', true)->count());
        $this->assertSame(0, Story::where('is_demo', true)->count());
        $this->assertSame(0, ReportSupport::count());
        $this->assertNotNull(Report::find($asli->id));
        $this->assertNotNull(Story::find($ceritaAsli->id));
    }
        // ------------------------------------------------------------------
    // Hunt: XSS, mass assignment, CSRF pada kode baru
    // ------------------------------------------------------------------

    public function test_hunt_detail_escape_judul_dan_narasi_berbahaya(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $jahat = '<script>alert(1)</script> jembatan';
        // Status disetujui (diteruskan — opsi 1, 2026-12-07): kronologi/dampak hanya
        // tampil di detail publik sesudah disetujui — tanpa ini, yang
        // diuji hanya judulnya.
        $report = $this->createReport([
            'title' => $jahat,
            'kronologi' => 'Kronologi <img src=x onerror=alert(2)> berbahaya.',
            'dampak' => 'Dampak <a href="javascript:alert(3)">klik</a> berbahaya.',
            'status' => 'diteruskan',
        ]);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertDontSee($jahat, false)
            ->assertDontSee('<img src=x onerror=alert(2)>', false)
            // Tag <a href="javascript:..."> harus tampil sebagai TEKS
            // ter-escape, bukan sebagai tautan hidup: substring
            // 'javascript:alert(3)' sendiri memang tetap ada di dalam
            // teks yang ter-escape (itu tidak berbahaya).
            ->assertDontSee('<a href="javascript:alert(3)">', false)
            ->assertSee('&lt;a href=&quot;javascript:alert(3)&quot;&gt;', false)
            ->assertSee(e($jahat), false);
    }

    public function test_hunt_marker_json_tidak_mengandung_html_mentah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => '<script>alert(1)</script> jalan',
            'latitude' => -5.0,
            'longitude' => 105.6,
        ]);

        $body = $this->getJson('/api/peta/markers')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
    }

    public function test_hunt_admin_tidak_bisa_mass_assignment_is_demo_dan_kode(): void
    {
        $this->loginAdmin();
        $report = $this->createReport();

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'diteruskan',
            'urgency' => 'tinggi',
            'is_demo' => true,
            'tracking_code' => 'LC-DIUBAH01',
            'reporter_name' => 'Nama Diubah',
        ])->assertRedirect();

        $report = $report->fresh();
        $this->assertFalse($report->is_demo);
        $this->assertNotSame('LC-DIUBAH01', $report->tracking_code);
        $this->assertSame('Budi Santoso', $report->reporter_name);
    }

    public function test_hunt_cerita_admin_tidak_bisa_set_is_demo(): void
    {
        $this->loginAdmin();

        $this->post('/admin/cerita', [
            'title' => 'Cerita Coba Is Demo',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
            'is_demo' => true,
        ])->assertRedirect();

        $this->assertFalse(Story::where('title', 'Cerita Coba Is Demo')->firstOrFail()->is_demo);
    }

    public function test_hunt_form_admin_dan_dukung_memuat_token_csrf(): void
    {
        $report = $this->createReport(['status' => 'diteruskan']);

        $this->masukSebagaiWarga();
        $this->get('/permasalahan/'.$report->public_id)->assertOk()->assertSee('_token', false);

        $this->loginAdmin();
        $this->get('/admin/laporan/'.$report->id.'/ubah')->assertOk()->assertSee('_token', false);
    }

}
