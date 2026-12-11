<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use App\Services\SupportService;
use App\Services\WaGatewayOtpSender;
use App\Http\Controllers\HomeController;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes perbaikan Hunt 16 — bagian PHP/JS lain (di luar AdminController
 * dan blade): M5 ada di DeployCheckTest; r02, M6, M7, r07, r12, r17,
 * r18, r22, r28, r30 dikunci di sini.
 */
class Hunt16PerbaikanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    // ------------------------------------------------------------------
    // H16-r02 — batas dukungan jendela geser 24 jam (bukan hari kalender)
    // ------------------------------------------------------------------

    private function ipHashUji(): string
    {
        return hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));
    }

    private function isiDukungan(int $jumlah, string $ipHash, Report $report, int $jamLalu, ?int $userId = null): void
    {
        // Query builder (bukan create()): 'created_at' TIDAK ada di
        // $fillable ReportSupport, jadi create() diam-diam membuang
        // stempel yang dilewatkan dan barisnya tercatat "sekarang".
        $baris = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $baris[] = [
                'report_id' => $report->id,
                'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
                'ip_hash' => $ipHash,
                'user_id' => $userId,
                'created_at' => now()->subHours($jamLalu),
                'updated_at' => now()->subHours($jamLalu),
            ];
        }

        DB::table('report_supports')->insert($baris);
    }

    public function test_r02_batas_global_dukungan_menghitung_24_jam_terakhir(): void
    {
        $service = new SupportService();
        $ipHash = $this->ipHashUji();
        $report = $this->createReport(['status' => 'diteruskan']);

        // 20 dukungan 23 jam lalu MASIH dalam jendela 24 jam → batas tercapai.
        $this->isiDukungan(20, $ipHash, $report, 23);
        $this->assertTrue($service->melewatiBatasGlobalHarian($ipHash));

        // 20 dukungan 25 jam lalu SUDAH di luar jendela → batas bebas.
        ReportSupport::query()->delete();
        $this->isiDukungan(20, $ipHash, $report, 25);
        $this->assertFalse($service->melewatiBatasGlobalHarian($ipHash));
    }

    public function test_r02_batas_per_laporan_dukungan_menghitung_24_jam_terakhir(): void
    {
        // Hunt 22 M10: batas per-laporan-per-IP dilonggarkan untuk akun
        // berbeda (jaringan bersama) — yang mengikat unik per akun.
        $warga = $this->masukSebagaiWarga();
        $report = $this->createReport(['status' => 'diteruskan']);
        $ipHash = $this->ipHashUji();

        // Dukungan akun LAIN 23 jam lalu dari IP sama → akun ini tetap boleh.
        $lain = User::factory()->create();
        $this->isiDukungan(1, $ipHash, $report, 23, $lain->id);
        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(2, ReportSupport::count());

        // Akun yang sama mendukung lagi → ditolak unik per akun.
        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        $this->assertSame(2, ReportSupport::count());
    }

    public function test_r02_batas_global_dukungan_lewat_http_menghitung_24_jam_terakhir(): void
    {
        $warga = $this->masukSebagaiWarga(); // Hunt 22 M10: global per akun
        $reports = [];
        for ($i = 0; $i < 21; $i++) {
            $reports[] = $this->createReport(['title' => "Laporan dukung r02 {$i}", 'status' => 'diteruskan']);
        }

        $ipHash = $this->ipHashUji();

        // 20 dukungan akun ini 23 jam lalu di 20 laporan lain → tercapai.
        for ($i = 0; $i < 20; $i++) {
            $this->isiDukungan(1, $ipHash, $reports[$i], 23, $warga->id);
        }
        $this->post('/permasalahan/'.$reports[20]->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Batas dukungan akun Anda sudah tercapai (maksimal '.SupportService::DUKUNGAN_HARIAN_PER_AKUN.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.');
        $this->assertSame(20, ReportSupport::count());

        // 20 dukungan 25 jam lalu → boleh lagi.
        ReportSupport::query()->delete();
        for ($i = 0; $i < 20; $i++) {
            $this->isiDukungan(1, $ipHash, $reports[$i], 25, $warga->id);
        }
        $this->post('/permasalahan/'.$reports[20]->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(21, ReportSupport::count());
    }

    // ------------------------------------------------------------------
    // H16-M6 — "ditandai selesai", bukan "selesai ditangani"
    // ------------------------------------------------------------------

    public function test_m6_dukung_laporan_selesai_pesan_ditandai_selesai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => 'selesai']);

        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan ini sudah ditandai selesai, sehingga dukungan sudah ditutup.');
        $this->assertDatabaseCount('report_supports', 0);
    }

    // ------------------------------------------------------------------
    // H16-M7 — label status sadar-mode
    // ------------------------------------------------------------------

    public function test_m7_label_status_diperiksa_analisis_bukan_ai(): void
    {
        $this->assertSame('Diperiksa (Analisis)', Report::statusLabels()[Report::STATUS_AI]);
        // Label publik tetap 'Menunggu Verifikasi' (tanpa kata AI).
        $this->assertSame('Menunggu Verifikasi', Report::publicStatusLabels()[Report::STATUS_AI]);
    }

    // ------------------------------------------------------------------
    // H16-r07 — WaGatewayOtpSender menolak URL non-https
    // (diubah H17-M2: penolakan PINDAH dari konstruktor ke send())
    // ------------------------------------------------------------------

    public function test_r07_gateway_url_http_ditolak_saat_konstruksi(): void
    {
        // H17-M2: konstruktor yang melempar membuat SEMUA route
        // AuthController 500 (controller meng-inject OtpSender di
        // konstruktornya) — konstruktor kini TIDAK melempar; send()
        // yang gagal tertutup (return false) bila URL bukan https.
        config(['otp.wa_gateway.url' => 'http://gateway.example/kirim']);

        $sender = new WaGatewayOtpSender();
        $this->assertInstanceOf(WaGatewayOtpSender::class, $sender);
        $this->assertFalse($sender->send('081234567890', '123456', 'warga@contoh.id'));
    }

    public function test_r07_gateway_url_https_dan_kosong_diizinkan(): void
    {
        config(['otp.wa_gateway.url' => 'https://gateway.example/kirim']);
        $this->assertInstanceOf(WaGatewayOtpSender::class, new WaGatewayOtpSender());

        config(['otp.wa_gateway.url' => '']);
        $this->assertInstanceOf(WaGatewayOtpSender::class, new WaGatewayOtpSender());
    }

    // ------------------------------------------------------------------
    // H16-r12 — scopeMenumpuk mengecualikan demo
    // ------------------------------------------------------------------

    public function test_r12_laporan_demo_tidak_menumpuk(): void
    {
        // Laporan demo: baru_masuk + urgensi tinggi + 5 hari
        // (ambang darurat 3 hari) — menumpuk bila demo ikut dihitung.
        $demo = $this->createReport([
            'is_demo' => true,
            'urgency' => 'tinggi',
            'status' => 'baru_masuk',
        ]);
        $demo->created_at = now()->subDays(5);
        $demo->save();

        $this->assertSame(0, Report::menumpuk()->count());

        // Laporan nyata dengan kondisi sama TETAP menumpuk.
        $nyata = $this->createReport([
            'is_demo' => false,
            'urgency' => 'tinggi',
            'status' => 'baru_masuk',
        ]);
        $nyata->created_at = now()->subDays(5);
        $nyata->save();

        $this->assertSame(1, Report::menumpuk()->count());
        $this->assertTrue(Report::menumpuk()->whereKey($nyata->id)->exists());
    }

    // ------------------------------------------------------------------
    // H16-r17 — note sistem 'Diverifikasi awal' tetap tampil di /lacak
    // ------------------------------------------------------------------

    public function test_r17_catatan_sistem_lompat_analisis_tetap_tampil_di_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Riwayat: baru_masuk (sistem) → menunggu_admin (sistem,
        // satu entri — lompatan analisis standar 0→2).
        $report = $this->createReport();
        $report->forceFill(['status' => 'menunggu_admin'])->save();
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_ADMIN,
            'note' => 'Diverifikasi awal, menunggu persetujuan admin',
            'admin_id' => null,
        ]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('Diverifikasi awal, menunggu persetujuan admin');
    }

    public function test_r17_catatan_lompat_yang_ditulis_admin_tetap_disembunyikan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Lompatan BUKAN analisis standar (baru_masuk → diteruskan,
        // 0→3) yang ditulis admin: alasannya tetap disembunyikan
        // dari /lacak (H12-r25).
        $report = $this->createReport();
        $report->forceFill(['status' => 'diteruskan'])->save();
        $admin = User::factory()->create();

        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_TERUSKAN,
            'note' => 'Alasan lompat internal admin',
            'admin_id' => $admin->id,
        ]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('Alasan lompat internal admin');
    }

    // ------------------------------------------------------------------
    // H16-r18 — marker tanpa lat/lng tersimpan tetap tampil (jangkar)
    // H16-r30 — flag petaTerbatas di JSON + beranda
    // ------------------------------------------------------------------

    public function test_r18_marker_tanpa_lat_lng_tersimpan_tetap_tampil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();
        $this->assertNull($report->fresh()->latitude);
        $this->assertNull($report->fresh()->longitude);

        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');

        $this->assertNotNull(
            collect($markers)->firstWhere('public_id', $report->public_id),
            'Laporan dengan lat/lng null tapi kecamatan berjangkar harus tetap punya pin.'
        );
    }

    public function test_r30_peta_tidak_terbatas_bila_di_bawah_500(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport();

        $json = $this->getJson('/api/peta/markers')->assertOk()->json();

        $this->assertArrayHasKey('petaTerbatas', $json);
        $this->assertFalse($json['petaTerbatas']);
    }

    public function test_r30_peta_terbatas_bila_menyentuh_500(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->buatLaporanMassal(501);

        $json = $this->getJson('/api/peta/markers')->assertOk()->json();

        $this->assertCount(500, $json['markers']);
        $this->assertTrue($json['petaTerbatas']);
    }

    public function test_r30_beranda_meneruskan_flag_peta_terbatas(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/')->assertOk()->assertViewHas('petaTerbatas', false);

        $this->buatLaporanMassal(501);

        $this->get('/')->assertOk()->assertViewHas('petaTerbatas', true);
    }

    /** Sisip massal (tanpa model) supaya 501 baris cepat dibuat. */
    private function buatLaporanMassal(int $jumlah): void
    {
        $baris = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $baris[] = [
                'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
                'public_id' => Str::random(16),
                'title' => "Laporan massal {$i} jalan rusak",
                'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
                'category_id' => $this->category->id,
                'district_id' => $this->district->id,
                'village_id' => $this->village->id,
                'address_detail' => 'RT 03 RW 01, dekat balai desa',
                'photo_path' => 'reports/contoh.jpg',
                'reporter_name' => Crypt::encryptString('Budi Santoso'),
                'reporter_wa' => Crypt::encryptString('081234567890'),
                'status' => 'baru_masuk',
                'is_demo' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('reports')->insert($baris);
    }

    // ------------------------------------------------------------------
    // H16-r22 — frasa multi-kata cocok melewati baris baru/spasi ganda
    // ------------------------------------------------------------------

    public function test_r22_classifier_frasa_melewati_baris_baru(): void
    {
        // 'jalan rusak' dipilih sengaja: 'jalan' maupun 'rusak'
        // BUKAN kata kunci tunggal — tanpa normalisasi whitespace,
        // frasa ini tidak cocok dan kategorinya jatuh ke 'lainnya'.
        $report = new Report([
            'title' => 'Jalan di depan balai desa',
            'description' => "Jalan\nrusak parah di depan balai desa, warga yang melintas setiap hari terancam jatuh.",
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
        ]);

        $hasil = (new ReportClassifier())->suggest($report);

        $this->assertSame('infrastruktur', $hasil['category_slug']);
        $this->assertStringContainsString('jalan rusak', $hasil['alasan']);
    }

    public function test_r22_urgency_frasa_melewati_spasi_ganda(): void
    {
        // 'tanah bergerak': 'tanah' maupun 'bergerak' BUKAN kata
        // bahaya tunggal — tanpa normalisasi, urgensi jatuh ke
        // 'sedang' (default), bukan 'tinggi'.
        $report = new Report([
            'title' => 'Tanah di belakang rumah',
            'description' => 'Ada tanah  bergerak di belakang rumah warga, retakan makin lebar setiap hujan.',
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
        ]);

        $hasil = (new UrgencyAssessor())->assess($report);

        $this->assertSame('tinggi', $hasil['urgency']);
    }

    // ------------------------------------------------------------------
    // H16-r28 — statistikNyata 'teridentifikasi' tanpa ditolak + demo
    // ------------------------------------------------------------------

    public function test_r28_teridentifikasi_mengecualikan_ditolak_dan_demo(): void
    {
        $this->createReport(['status' => 'baru_masuk']);
        $this->createReport(['status' => 'ditolak']);
        $this->createReport(['status' => 'baru_masuk', 'is_demo' => true]);

        $method = new \ReflectionMethod(HomeController::class, 'statistikNyata');
        $method->setAccessible(true);
        $stats = $method->invoke(new HomeController());

        // Hanya laporan nyata yang masih jadi permasalahan.
        $this->assertSame(1, $stats['teridentifikasi']['nilai']);
    }
}
