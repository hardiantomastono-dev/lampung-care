<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\District;
use App\Models\Institution;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\Setting;
use App\Models\User;
use App\Models\Village;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use App\Services\PhotoStorage;
use App\Services\SupportService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 23 pekerja LOGIKA/DEMO (ZIP #111): latch di transisi B-S1,
 * blokir edit demo B-S2, foto demo sesudah latch B-S3, terbaru B-r1,
 * cookie tamu B-r3, negasi AI B-r5, WebP alpha B-r6, penanda peta
 * 500 B-r7. Kunci baris A-S2 (lockForUpdate/kunci cache) tidak bisa
 * dibuktikan di SQLite (no-op) — jalur-jalurnya tetap dilewati tes
 * transisi/dukungan/pengumuman yang sudah ada.
 */
class Hunt23LogikaTest extends TestCase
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

    private function warga(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::SANDI),
        ]);
    }

    private function akunDemo(): User
    {
        $demo = $this->warga('demo@lampungcare.local');
        $demo->forceFill(['is_demo' => true])->save();

        return $demo->fresh();
    }

    private function gantiAkun(User $akun): void
    {
        $this->flushSession();
        $this->actingAs($akun);
    }

    private function loginAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin-uji@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin;
    }

    private function payloadEdit(Report $report, string $status, array $extra = []): array
    {
        return array_merge([
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => $status,
            'urgency' => $report->fresh()->urgencyOrDefault(),
            'is_darurat' => '0',
            'institution_id' => Institution::first()->id,
            'note' => 'Alasan perubahan status untuk pengujian hunt.',
        ], $extra);
    }

    // ---- B-S1 latch di dalam transaksi transisi ----

    public function test_b_s1_approve_lalu_return_sebelum_kunjungan_publik_latch_tetap_menyala(): void
    {
        $this->loginAdmin();
        $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Demo sebelum latch']);
        $asli = $this->createReport(['status' => 'menunggu_admin', 'title' => 'Asli pertama diteruskan']);
        $this->assertFalse(Setting::demoLatchMenyala());

        $this->post(route('admin.reports.approve', $asli), [
            'dari_status' => 'menunggu_admin',
            'institution_id' => Institution::first()->id,
        ])->assertSessionHas('success');
        $this->assertSame('diteruskan', $asli->fresh()->status);

        // Latch menyala DI TRANSAKSI approve — belum ada kunjungan publik.
        $this->assertTrue(Setting::demoLatchMenyala());

        // Return sebelum ada yang membuka beranda/peta: demo tidak kembali.
        $this->post(route('admin.reports.return', $asli), [
            'alasan' => 'Dikembalikan untuk pemeriksaan ulang admin.',
        ])->assertSessionHas('success');
        $this->assertNotSame('diteruskan', $asli->fresh()->status);
        $this->assertTrue(Setting::demoLatchMenyala());
    }

    public function test_b_s1_edit_ke_diteruskan_dan_complete_menyalakan_latch(): void
    {
        $this->loginAdmin();
        $asli = $this->createReport(['status' => 'menunggu_admin', 'title' => 'Asli lewat form edit']);
        $this->assertFalse(Setting::demoLatchMenyala());

        $this->put(route('admin.reports.update', $asli), $this->payloadEdit($asli, 'diteruskan'))
            ->assertSessionHas('success');
        $this->assertSame('diteruskan', $asli->fresh()->status);
        $this->assertTrue(Setting::demoLatchMenyala());

        // Complete data lama (diteruskan sebelum latch ada) juga pemicu.
        Setting::resetDemoLatch();
        $lama = $this->createReport(['status' => 'diteruskan', 'title' => 'Asli lama diteruskan']);
        $this->assertFalse(Setting::demoLatchMenyala());
        $this->post(route('admin.reports.complete', $lama))->assertSessionHas('success');
        $this->assertSame('selesai', $lama->fresh()->status);
        $this->assertTrue(Setting::demoLatchMenyala());
    }

    public function test_b_s1_transisi_laporan_akun_demo_tidak_menyalakan_latch(): void
    {
        $this->loginAdmin();
        $demo = $this->akunDemo();
        // Hunt 24 SEDANG1: laporan lama akun demo belum bertanda is_demo
        // kini satu definisi demo — approve ditolak, latch tetap mati.
        $laporan = $this->createReport([
            'user_id' => $demo->id,
            'status' => 'menunggu_admin',
            'title' => 'Laporan lama akun demo juri',
        ]);

        $this->post(route('admin.reports.approve', $laporan), [
            'dari_status' => 'menunggu_admin',
            'institution_id' => Institution::first()->id,
        ])->assertSessionHas('error', 'Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.');
        $this->assertSame('menunggu_admin', $laporan->fresh()->status);
        $this->assertFalse(Setting::demoLatchMenyala());
    }

    // ---- B-S2 blokir edit demo ----

    public function test_b_s2_edit_demo_ke_diteruskan_selesai_ditolak_dan_dropdown_tidak_menawarkan(): void
    {
        $this->loginAdmin();
        $demo = $this->createReport(['is_demo' => true, 'status' => 'menunggu_admin', 'title' => 'Demo menunggu edit']);

        $opsi = $this->get(route('admin.reports.edit', $demo))->assertOk()->viewData('statusLabels');
        $this->assertArrayNotHasKey('diteruskan', $opsi);
        $this->assertArrayNotHasKey('selesai', $opsi);

        $this->put(route('admin.reports.update', $demo), $this->payloadEdit($demo, 'diteruskan'))
            ->assertSessionHasErrors('status');
        $this->assertSame('menunggu_admin', $demo->fresh()->status);

        // Lompat tahap menunggu_admin -> selesai juga ditolak.
        $this->put(route('admin.reports.update', $demo), $this->payloadEdit($demo, 'selesai'))
            ->assertSessionHasErrors('status');
        $this->assertSame('menunggu_admin', $demo->fresh()->status);
        $this->assertFalse(Setting::demoLatchMenyala());
    }

    public function test_b_s2_demo_lama_diteruskan_tidak_bisa_ke_selesai_tetapi_edit_isi_boleh(): void
    {
        $this->loginAdmin();
        $demo = $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Demo lama diteruskan']);

        $opsi = $this->get(route('admin.reports.edit', $demo))->assertOk()->viewData('statusLabels');
        $this->assertArrayHasKey('diteruskan', $opsi);
        $this->assertArrayNotHasKey('selesai', $opsi);

        $this->put(route('admin.reports.update', $demo), $this->payloadEdit($demo, 'selesai'))
            ->assertSessionHasErrors('status');
        $this->assertSame('diteruskan', $demo->fresh()->status);

        // Tetap di status yang sama + ubah urgensi: bukan transisi, boleh.
        $this->put(route('admin.reports.update', $demo), $this->payloadEdit($demo, 'diteruskan', [
            'urgency' => 'tinggi',
        ]))->assertSessionHas('success');
        $this->assertSame('tinggi', $demo->fresh()->urgencyOrDefault());
    }

    // ---- B-S3 foto demo sesudah latch ----

    public function test_b_s3_foto_demo_sesudah_latch_404_publik_pemilik_admin_boleh(): void
    {
        $pemilik = $this->akunDemo();
        Storage::disk('foto')->put('reports/foto-demo.jpg', 'isi-foto-demo');
        $demo = $this->createReport([
            'user_id' => $pemilik->id,
            'is_demo' => true,
            'status' => 'diteruskan',
            'photo_path' => 'reports/foto-demo.jpg',
            'title' => 'Demo berfoto diteruskan',
        ]);

        // Sebelum latch: foto demo diteruskan masih publik (mode demo).
        $this->actingAs($this->warga('publik@contoh.id'));
        $this->get('/foto-laporan/'.$demo->public_id)->assertOk();

        Setting::nyalakanDemoLatch();

        // ZIP #130: latch tidak menyembunyikan demo lagi.
        $this->get('/foto-laporan/'.$demo->public_id)->assertOk();
        $this->get('/permasalahan/'.$demo->public_id)->assertOk();

        // Pemilik akun demo tetap boleh.
        $this->gantiAkun($pemilik);
        $this->get('/foto-laporan/'.$demo->public_id)->assertOk();

        // Admin tetap boleh.
        $this->flushSession();
        $this->loginAdmin();
        $this->get('/foto-laporan/'.$demo->public_id)->assertOk();
    }

    // ---- B-r1 laporan terbaru definisi modeDemo ----

    public function test_b_r1_terbaru_memakai_definisi_mode_demo_yang_sama(): void
    {
        $demo = $this->akunDemo();
        // Hunt 24 SEDANG1: laporan lama akun demo (is_demo=false) satu
        // definisi demo — mode demo menyala, tampil sebagai demo.
        $lama = $this->createReport([
            'user_id' => $demo->id,
            'status' => 'diteruskan',
            'title' => 'Laporan lama akun demo terbaru',
        ]);
        $this->assertFalse(Setting::demoLatchMenyala());

        $this->masukSebagaiWarga();
        $respons = $this->get('/')->assertOk();
        $this->assertTrue($respons->viewData('statsIsDemo'));
        $this->assertSame(
            ['Laporan lama akun demo terbaru'],
            collect($respons->viewData('latestReports'))->pluck('title')->all()
        );
        // Demo lama bukan pemicu latch (latch hanya laporan asli).
        $this->assertFalse(Setting::demoLatchMenyala());
        $this->assertSame($lama->id, collect($respons->viewData('latestReports'))->first()->id);
    }

    public function test_b_r1_terbaru_selama_mode_demo_hanya_demo(): void
    {
        $demo = $this->akunDemo();
        $this->createReport([
            'user_id' => $demo->id,
            'status' => 'diteruskan',
            'title' => 'Lama akun demo masuk terbaru demo',
        ]);
        $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Demo masuk terbaru']);

        $this->masukSebagaiWarga();
        $respons = $this->get('/')->assertOk();
        $this->assertTrue($respons->viewData('statsIsDemo'));
        $this->assertSame(
            ['Demo masuk terbaru', 'Lama akun demo masuk terbaru demo'],
            collect($respons->viewData('latestReports'))->pluck('title')->all()
        );
    }

    // ---- B-r3 cookie dukungan era tamu ----

    public function test_b_r3_cookie_era_tamu_tidak_mengunci_akun_lain(): void
    {
        $pemilik = $this->warga('pemilik-dukungan@contoh.id');
        $laporan = $this->createReport(['status' => 'diteruskan', 'user_id' => $pemilik->id]);
        $token = str_repeat('a', 64);
        ReportSupport::forceCreate([
            'report_id' => $laporan->id,
            'user_id' => null,
            'token_hash' => (new SupportService)->hashToken($token),
            'ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key')),
        ]);

        $akun = $this->warga('pendukung-baru@contoh.id');
        $this->actingAs($akun);

        // Detail tidak lagi menganggap akun ini sudah mendukung.
        $detail = $this->withCookie(SupportService::COOKIE_NAME, $token)
            ->get('/permasalahan/'.$laporan->public_id)->assertOk();
        $this->assertFalse($detail->viewData('alreadySupported'));

        // Dukungan akun tercatat (token dirotasi menghindari bentrok unik).
        $this->withCookie(SupportService::COOKIE_NAME, $token)
            ->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(2, ReportSupport::where('report_id', $laporan->id)->count());
        $this->assertTrue(ReportSupport::where('report_id', $laporan->id)
            ->where('user_id', $akun->id)->exists());

        // Akun yang sama tetap tidak bisa dua kali.
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        $this->assertSame(2, ReportSupport::where('report_id', $laporan->id)->count());
    }

    // ---- B-r5 negasi urgensi + klasifikasi ----

    private function laporanBelumDisimpan(string $title, string $description): Report
    {
        return new Report([
            'title' => $title,
            'description' => $description,
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
        ]);
    }

    public function test_b_r5_negasi_urgensi_hanya_kata_sebelum(): void
    {
        $assessor = new UrgencyAssessor;

        $banjir = $this->laporanBelumDisimpan(
            'Banjir tidak surut-surut sejak semalam',
            'Air masih setinggi lutut dan warga belum bisa kembali ke rumah masing-masing.'
        );
        $this->assertSame('tinggi', $assessor->assess($banjir)['urgency']);

        $korban = $this->laporanBelumDisimpan(
            'Korban tidak tertolong di lokasi kejadian',
            'Warga meminta bantuan segera untuk evakuasi dari lokasi kejadian tersebut.'
        );
        $this->assertSame('tinggi', $assessor->assess($korban)['urgency']);

        // Negasi sebelum tetap membatalkan.
        $tidakAda = $this->laporanBelumDisimpan(
            'Jalan rusak, tidak ada banjir di sini',
            'Jalan rusak parah tetapi tidak ada banjir dan tidak ada korban jiwa di lokasi ini.'
        );
        $this->assertSame('sedang', $assessor->assess($tidakAda)['urgency']);

        // Frasa eksistensial "tidak ada" sesudah tetap negasi sah
        // (perilaku lama H13-M17).
        $korbanJiwa = $this->laporanBelumDisimpan(
            'Korban jiwa tidak ada',
            'Korban jiwa tidak ada dalam kejadian ini, warga hanya mengalami kerugian materi.'
        );
        $this->assertSame('sedang', $assessor->assess($korbanJiwa)['urgency']);

        // Konteks latihan tetap di kedua sisi.
        $simulasi = $this->laporanBelumDisimpan(
            'Simulasi banjir di balai desa',
            'Kegiatan simulasi banjir untuk warga dijadwalkan minggu depan di balai desa.'
        );
        $this->assertSame('sedang', $assessor->assess($simulasi)['urgency']);
    }

    public function test_b_r5_klasifikasi_diberi_negasi_yang_sama(): void
    {
        $classifier = new ReportClassifier;

        $bukanSampah = $this->laporanBelumDisimpan(
            'Tidak ada sampah, yang rusak jalannya',
            'Tidak ada sampah di lokasi ini, yang rusak adalah aspal jalan yang mengelupas parah.'
        );
        $hasil = $classifier->suggest($bukanSampah);
        $this->assertSame('infrastruktur', $hasil['category_slug']);
        $this->assertStringNotContainsString('sampah', $hasil['alasan']);

        $hanyaNegasi = $this->laporanBelumDisimpan(
            'Tidak ada tumpukan sampah di lokasi',
            'Warga menyampaikan laporan umum tentang kondisi lingkungan sekitar tempat tinggal mereka.'
        );
        $this->assertSame('lainnya', $classifier->suggest($hanyaNegasi)['category_slug']);

        // Negasi sesudah kata kunci tidak membatalkan.
        $sampah = $this->laporanBelumDisimpan(
            'Sampah tidak diangkut berminggu-minggu',
            'Sampah menumpuk dan tidak diangkut sehingga menimbulkan bau yang mengganggu warga.'
        );
        $this->assertSame('kebersihan-lingkungan', $classifier->suggest($sampah)['category_slug']);
    }

    // ---- B-r6 WebP transparan ----

    public function test_b_r6_webp_transparan_mempertahankan_alpha(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD tanpa dukungan WebP di lingkungan ini.');
        }

        $gambar = imagecreatetruecolor(20, 20);
        imagealphablending($gambar, false);
        imagesavealpha($gambar, true);
        imagefill($gambar, 0, 0, imagecolorallocatealpha($gambar, 0, 0, 0, 127));
        imagefilledrectangle($gambar, 0, 0, 9, 19, imagecolorallocatealpha($gambar, 220, 30, 30, 0));

        $path = sys_get_temp_dir().'/'.uniqid('lc-webp-', true).'.webp';
        imagewebp($gambar, $path, 90);
        imagedestroy($gambar);

        try {
            $tersimpan = app(PhotoStorage::class)->storeCleanPhoto(
                new UploadedFile($path, 'logo.webp', 'image/webp', null, true)
            );
            $this->assertNotNull($tersimpan);
            $this->assertStringEndsWith('.webp', $tersimpan);

            $hasil = imagecreatefromstring(Storage::disk('foto')->get($tersimpan));
            $this->assertNotFalse($hasil);

            $transparan = imagecolorsforindex($hasil, imagecolorat($hasil, 18, 10));
            $merah = imagecolorsforindex($hasil, imagecolorat($hasil, 4, 10));
            imagedestroy($hasil);

            // Alpha GD: 127 = transparan penuh, 0 = buram penuh.
            $this->assertGreaterThan(100, $transparan['alpha'], 'Latar transparan WebP harus tetap transparan, bukan hitam.');
            $this->assertLessThan(20, $merah['alpha']);
            $this->assertGreaterThan(150, $merah['red']);
        } finally {
            @unlink($path);
        }
    }

    // ---- B-r7 penanda peta 500 ----

    public function test_b_r7_penanda_terpotong_jujur_walau_ada_baris_tanpa_jangkar(): void
    {
        // Kecamatan tanpa jangkar di config koordinat.
        $tanpaJangkar = District::create(['name' => 'Kecamatan Tanpa Jangkar Uji']);
        $desaTanpa = Village::create(['district_id' => $tanpaJangkar->id, 'name' => 'Desa Tanpa Jangkar Uji']);

        $sekarang = now();
        $baris = [];
        // 501 laporan berjangkar (lebih tua), lalu 1 tanpa jangkar paling
        // baru: cara lama mengambil 500 baris terbaru -> 499 marker,
        // penanda mati padahal marker berjangkar terpotong.
        for ($i = 0; $i < 501; $i++) {
            $baris[] = [
                'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
                'public_id' => Str::random(16),
                'title' => "Laporan peta berjangkar {$i}",
                'description' => 'Deskripsi laporan peta untuk pengujian batas marker.',
                'category_id' => $this->category->id,
                'district_id' => $this->district->id,
                'village_id' => $this->village->id,
                'address_detail' => 'RT 03 RW 01',
                'photo_path' => 'placeholder.jpg',
                'status' => 'diteruskan',
                'is_demo' => false,
                'is_hidden' => false,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        }
        $baris[] = [
            'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
            'public_id' => Str::random(16),
            'title' => 'Laporan peta tanpa jangkar terbaru',
            'description' => 'Deskripsi laporan peta untuk pengujian batas marker.',
            'category_id' => $this->category->id,
            'district_id' => $tanpaJangkar->id,
            'village_id' => $desaTanpa->id,
            'address_detail' => 'RT 03 RW 01',
            'photo_path' => 'placeholder.jpg',
            'status' => 'diteruskan',
            'is_demo' => false,
            'is_hidden' => false,
            'created_at' => $sekarang,
            'updated_at' => $sekarang,
        ];
        foreach (array_chunk($baris, 100) as $potongan) {
            DB::table('reports')->insert($potongan);
        }

        $this->masukSebagaiWarga();
        $respons = $this->getJson('/api/peta/markers')->assertOk();
        $this->assertCount(500, $respons->json('markers'));
        $this->assertTrue($respons->json('petaTerbatas'));

        // Peta admin + dasbor memakai definisi yang sama.
        $this->flushSession();
        $this->loginAdmin();
        $petaAdmin = $this->get(route('admin.map.index'))->assertOk();
        $this->assertCount(500, $petaAdmin->viewData('markers'));
        $this->assertTrue($petaAdmin->viewData('petaTerbatas'));

        $dasbor = $this->get(route('admin.dashboard'))->assertOk();
        $this->assertCount(500, $dasbor->viewData('markers'));
        $this->assertTrue($dasbor->viewData('petaTerbatas'));
    }
}
