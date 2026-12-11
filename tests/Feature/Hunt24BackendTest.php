<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use App\Models\Village;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use App\Support\Tombol419;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 24 pekerja BACKEND (ZIP #112): definisi demo lama satu sumber
 * (A-S1/B-S1), lockForUpdate AI + sisa check-then-write (A-S2/B-S2,
 * A-r01/B-r3 — no-op di SQLite, jalur-jalurnya dilewati tes asap di
 * sini), escape LIKE admin (A-r02), negasi AI batas kalimat (B-r1),
 * batas pemindaian marker (B-r2), intended must_change (B-r4),
 * handler/peta 419 (C-r05), salah ketik "tertua Anda" (C-r08).
 */
class Hunt24BackendTest extends TestCase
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

    private function akunDemo(): User
    {
        $demo = User::factory()->create(['email' => 'demo@lampungcare.local']);
        $demo->forceFill(['is_demo' => true])->save();

        return $demo->fresh();
    }

    private function loginAdmin(bool $super = false, bool $mustChange = false): User
    {
        $admin = User::factory()->create([
            'email' => 'admin-uji@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $admin->forceFill([
            'is_super_admin' => $super,
            'must_change_password' => $mustChange,
        ])->save();
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    /** Laporan lama akun demo: milik akun demo, flag is_demo masih false. */
    private function laporanDemoLama(User $demo, array $overrides = []): Report
    {
        return $this->createReport(array_merge([
            'user_id' => $demo->id,
            'is_demo' => false,
            'status' => Report::STATUS_ADMIN,
        ], $overrides));
    }

    // ---------- A-S1/B-S1: satu definisi demo lama ----------

    public function test_demo_lama_scope_dan_blokir_approve_complete_surat_dukung(): void
    {
        $demo = $this->akunDemo();
        $lama = $this->laporanDemoLama($demo, ['title' => 'Laporan Demo Lama Uji Blokir']);
        $asli = $this->createReport(['title' => 'Laporan Asli Uji Blokir', 'status' => Report::STATUS_ADMIN]);

        // Satu definisi: helper + kedua scope sepakat.
        $this->assertTrue($lama->fresh()->isDemoEfektif());
        $this->assertFalse($asli->fresh()->isDemoEfektif());
        $this->assertSame([$lama->id], Report::demoEfektif()->pluck('id')->all());
        $this->assertSame([$asli->id], Report::bukanDemoEfektif()->pluck('id')->all());

        // Dukungan warga tertolak.
        $this->masukSebagaiWarga();
        $teruskan = $this->laporanDemoLama($demo, [
            'title' => 'Laporan Demo Lama Sudah Diteruskan',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $this->post('/permasalahan/'.$teruskan->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan contoh tidak dapat didukung.');
        $this->assertSame(0, $teruskan->supports()->count());

        // Approve + complete + surat tertolak untuk demo lama.
        $this->flushSession();
        $this->loginAdmin();

        $this->post(route('admin.reports.approve', $lama), ['dari_status' => Report::STATUS_ADMIN])
            ->assertSessionHas('error', 'Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.');
        $this->assertSame(Report::STATUS_ADMIN, $lama->fresh()->status);

        $this->post(route('admin.reports.complete', $teruskan))
            ->assertSessionHas('error', 'Laporan contoh (DATA DEMO) tidak dapat ditandai selesai.');
        $this->assertSame(Report::STATUS_TERUSKAN, $teruskan->fresh()->status);

        $this->get(route('admin.reports.surat-pengantar', $teruskan))
            ->assertSessionHas('error', 'Surat pengantar tidak bisa dibuat untuk laporan demo.');
        $this->postJson(route('admin.reports.surat-pengantar.cetak', $teruskan))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_demo_lama_keluar_publik_sesudah_latch_daftar_detail_peta_statistik(): void
    {
        $demo = $this->akunDemo();
        $lama = $this->laporanDemoLama($demo, [
            'title' => 'Judul Demo Lama Yang Harus Keluar',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $asli = $this->createReport([
            'title' => 'Judul Asli Yang Tetap Tampil',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        Setting::nyalakanDemoLatch();

        $this->masukSebagaiWarga();

        // ZIP #130: demo lama tetap tampil berlabel.
        $this->get('/permasalahan')->assertOk()
            ->assertSee('Judul Demo Lama Yang Harus Keluar');

        $this->get('/permasalahan/'.$lama->public_id)->assertOk();
        $this->get('/permasalahan/'.$asli->public_id)->assertOk();

        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');
        $this->assertSame([$lama->public_id], collect($markers)->pluck('public_id')->all());

        // Statistik + Terbaru beranda menghitung demo berlabel.
        $beranda = $this->get('/')->assertOk();
        $this->assertSame(1, $beranda->viewData('stats')['total']['nilai']);
        $this->assertSame(
            [$lama->id],
            collect($beranda->viewData('latestReports'))->pluck('id')->all()
        );
    }

    public function test_migrasi_backfill_demo_lama_idempoten(): void
    {
        $demo = $this->akunDemo();
        $lama = $this->laporanDemoLama($demo);
        $asli = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $bertanda = $this->createReport(['is_demo' => true, 'status' => Report::STATUS_ADMIN]);

        $migrasi = require database_path('migrations/2026_12_09_170000_backfill_is_demo_laporan_akun_demo.php');
        $migrasi->up();
        $migrasi->up(); // idempoten: jalan kedua tidak mengubah apa pun

        $this->assertTrue((bool) $lama->fresh()->is_demo);
        $this->assertFalse((bool) $asli->fresh()->is_demo);
        $this->assertTrue((bool) $bertanda->fresh()->is_demo);

        // Rollback sengaja no-op (tidak mengosongkan flag siapa pun).
        $migrasi->down();
        $this->assertTrue((bool) $lama->fresh()->is_demo);
    }

    // ---------- A-r02: escape LIKE pencarian admin ----------

    public function test_pencarian_admin_like_literal_persen_garis_bawah_tanda_seru(): void
    {
        $this->createReport(['title' => 'Diskon 100%_x! untuk warga desa']);
        $this->createReport(['title' => 'Diskon 1000axx untuk warga desa']);
        $this->createReport(['title' => 'Kode a_b pada papan nama']);
        $this->createReport(['title' => 'Kode acb pada papan nama']);

        $this->loginAdmin();

        $hasil = $this->get('/admin/laporan?q='.urlencode('100%_x!'))->assertOk();
        $this->assertSame(
            ['Diskon 100%_x! untuk warga desa'],
            collect($hasil->viewData('reports')->items())->pluck('title')->all()
        );

        $hasil = $this->get('/admin/laporan?q='.urlencode('a_b'))->assertOk();
        $this->assertSame(
            ['Kode a_b pada papan nama'],
            collect($hasil->viewData('reports')->items())->pluck('title')->all()
        );
    }

    // ---------- B-r1: negasi AI ----------

    public function test_negasi_ai_tidak_menyeberang_batas_dan_kata_baru_dikenal(): void
    {
        $urgensi = new UrgencyAssessor;
        $klasifikasi = new ReportClassifier;
        $buat = fn (string $judul, string $deskripsi) => (new Report)->forceFill([
            'title' => $judul,
            'description' => $deskripsi,
            'is_darurat' => false,
        ]);

        // Negasi di akhir judul tidak menegasikan kata pertama deskripsi.
        $laporan = $buat('Warga tidak tahan lagi', 'Banjir merendam jalan desa sejak semalam.');
        $this->assertSame('tinggi', $urgensi->assess($laporan)['urgency']);
        $this->assertSame('infrastruktur', $klasifikasi->suggest($laporan)['category_slug']);

        // Negasi di kalimat sebelumnya tidak menyeberang titik.
        $laporan = $buat('Kondisi desa kami', 'Warga tidak panik. Banjir merendam jalan desa.');
        $this->assertSame('tinggi', $urgensi->assess($laporan)['urgency']);

        // Negasi baru: belum/nggak/tak/tiada.
        foreach ([
            ['Belum ada korban jiwa di lokasi', 'Petugas memeriksa lokasi kejadian bersama warga setempat.'],
            ['Nggak ada banjir di desa kami', 'Jalan desa kering dan warga beraktivitas seperti biasa.'],
            ['Tak ada longsor di tebing desa', 'Tebing terlihat aman dan warga tetap waspada.'],
            ['Korban tiada di lokasi kejadian', 'Petugas memeriksa lokasi kejadian bersama warga setempat.'],
            ['Kondisi lokasi kejadian', 'Korban jiwa belum ada menurut petugas di lapangan.'],
        ] as [$judul, $deskripsi]) {
            $this->assertSame(
                'sedang',
                $urgensi->assess($buat($judul, $deskripsi))['urgency'],
                "judul: {$judul}"
            );
        }

        // Regresi lama tetap: negasi sesudah non-eksistensial bukan negasi,
        // frasa eksistensial sesudah tetap menegasikan.
        $this->assertSame('tinggi', $urgensi->assess(
            $buat('Banjir tidak surut', 'Air masih menggenangi rumah warga sejak kemarin.')
        )['urgency']);
        $this->assertSame('sedang', $urgensi->assess(
            $buat('Kondisi lokasi', 'Korban jiwa tidak ada menurut petugas di lapangan.')
        )['urgency']);
    }

    // ---------- B-r2: batas pemindaian marker ----------

    public function test_pemindaian_marker_berhenti_di_batas_potongan(): void
    {
        $this->masukSebagaiWarga();
        $this->getJson('/api/peta/markers')->assertOk()
            ->assertJsonPath('petaTerbatas', false);

        // 5.001 laporan tanpa jangkar (kecamatan tidak ada di config
        // koordinat): pemindaian berhenti sesudah 10 potongan dan
        // penanda terbatas menyala karena masih ada baris belum dipindai.
        $tanpaJangkar = District::create(['name' => 'Kecamatan Tanpa Jangkar Uji']);
        $desaTanpaJangkar = Village::create([
            'district_id' => $tanpaJangkar->id,
            'name' => 'Desa Tanpa Jangkar Uji',
        ]);
        $sekarang = now();
        $baris = [];
        for ($i = 1; $i <= 5001; $i++) {
            $baris[] = [
                'category_id' => $this->category->id,
                'district_id' => $tanpaJangkar->id,
                'village_id' => $desaTanpaJangkar->id,
                'title' => 'Laporan tanpa jangkar '.$i,
                'description' => 'Deskripsi laporan tanpa jangkar untuk uji batas pemindaian marker.',
                'address_detail' => 'RT 01 RW 01',
                'reporter_name' => 'Uji',
                'reporter_wa' => '081234567890',
                'photo_path' => 'placeholder.jpg',
                'status' => Report::STATUS_ADMIN,
                'tracking_code' => 'LC-U'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
                'public_id' => 'UJI'.str_pad((string) $i, 13, '0', STR_PAD_LEFT),
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
            if (count($baris) === 1000) {
                DB::table('reports')->insert($baris);
                $baris = [];
            }
        }
        if ($baris !== []) {
            DB::table('reports')->insert($baris);
        }

        $respons = $this->getJson('/api/peta/markers')->assertOk();
        $respons->assertJsonPath('petaTerbatas', true);
        $this->assertSame([], $respons->json('markers'));
    }

    // ---------- B-r4: intended must_change ----------

    public function test_intended_must_change_json_tidak_menimpa_dan_post_admin_menyimpan(): void
    {
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->loginAdmin(mustChange: true);

        // Fetch JSON latar (Referer beranda) tidak menimpa intended segar.
        $this->withSession([
            'url.intended' => '/permasalahan',
            'url.intended_guard' => 'web',
            'url.intended_pada' => now()->timestamp,
        ])->withHeaders(['Referer' => url('/')])
            ->getJson('/api/peta/markers')
            ->assertStatus(403)
            ->assertSessionHas('url.intended', '/permasalahan');

        // POST admin yang tertolak must_change menyimpan halaman form-nya.
        $this->post(route('admin.reports.approve', $laporan), ['dari_status' => Report::STATUS_ADMIN])
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('url.intended', '/admin/laporan/'.$laporan->id);
        $this->assertSame(Report::STATUS_ADMIN, $laporan->fresh()->status);
    }

    // ---------- C-r05: peta/handler 419 ----------

    public function test_tombol419_kode_masuk_dukung_keluar_dan_label_admin(): void
    {
        $this->assertSame(
            [['route' => 'auth.login', 'label' => 'Kembali ke Masuk (mulai lagi untuk kode baru)', 'class' => 'btn btn-secondary']],
            Tombol419::tombol('masuk/kode')
        );
        $this->assertSame('Kembali ke Masuk (mulai lagi untuk kode baru)', Tombol419::tombol('masuk/kode/kirim-ulang')[0]['label']);
        $this->assertSame(
            [['route' => 'reports.index', 'label' => 'Kembali ke Daftar Permasalahan', 'class' => 'btn btn-secondary']],
            Tombol419::tombol('permasalahan/AbCd1234EfGh5678/dukung')
        );
        $this->assertSame('auth.login', Tombol419::tombol('keluar')[0]['route']);
        $this->assertSame(
            [['route' => 'admin.dashboard', 'label' => 'Kembali ke Dashboard (masuk lagi bila sesi habis)', 'class' => 'btn btn-secondary']],
            Tombol419::tombol('admin/laporan/1/setujui')
        );
        $this->assertSame('admin.login', Tombol419::tombol('admin/login')[0]['route']);
        $this->assertSame('reports.create', Tombol419::tombol('lapor')[0]['route']);

        // Handler 419 meneruskan peta yang sama ke view.
        Route::post('/admin/uji-419', fn () => abort(419));
        $this->post('/admin/uji-419')->assertStatus(419)
            ->assertSee('Kembali ke Dashboard (masuk lagi bila sesi habis)');
    }

    // ---------- C-r08 + asap jalur lockForUpdate ----------

    public function test_pesan_tertua_anda_dan_jalur_lock_tetap_jalan(): void
    {
        foreach (['ReportController', 'SupportController'] as $controller) {
            $isi = file_get_contents(app_path("Http/Controllers/{$controller}.php"));
            $this->assertStringNotContainsString('tertuamu', $isi);
            $this->assertStringContainsString('tertua Anda', $isi);
        }

        // Analisis AI (tulis + pemulihan ber-lockForUpdate) tetap jalan.
        $laporan = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->assertTrue(app(AiAgentService::class)->analyze($laporan->fresh()));
        $this->assertSame(Report::STATUS_ADMIN, $laporan->fresh()->status);

        // Cerita terbit/tarik + pengumuman nonaktif (ber-lockForUpdate).
        $this->loginAdmin(super: true);
        $cerita = Story::create([
            'title' => 'Cerita Uji Hunt 24',
            'body' => str_repeat('Isi cerita uji hunt dua puluh empat. ', 3),
        ]);
        $this->post(route('admin.stories.publish', $cerita))->assertSessionHas('success');
        $this->assertNotNull($cerita->fresh()->published_at);
        $this->post(route('admin.stories.unpublish', $cerita))->assertSessionHas('success');
        $this->assertNull($cerita->fresh()->published_at);

        $pengumuman = Pengumuman::create([
            'title' => 'Pengumuman Uji Hunt 24',
            'body' => 'Isi pengumuman uji.',
            'is_active' => true,
        ]);
        $this->post(route('admin.pengumuman.deactivate', $pengumuman))->assertSessionHas('success');
        $this->assertFalse((bool) $pengumuman->fresh()->is_active);

        // Ubah peran staf (ber-lockForUpdate) oleh Admin Utama.
        $staf = User::factory()->create(['role' => 'admin', 'peran' => User::PERAN_PENGAMAT]);
        $this->put(route('admin.admins.peran', $staf), [
            'peran' => User::PERAN_MODERATOR,
            'current_password' => self::SANDI,
        ])->assertSessionHas('success');
        $this->assertSame(User::PERAN_MODERATOR, $staf->fresh()->peran);
    }
}
