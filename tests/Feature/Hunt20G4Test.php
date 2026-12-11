<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Story;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\AiAgent\CompletenessChecker;
use App\Services\AiAgent\GeminiClient;
use App\Services\AiAgent\RecommendationComposer;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use App\Services\PhotoStorage;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 20 pekerja G4:
 * - r06: URL foto laporan dicabut — file di disk privat 'foto',
 *   hanya route bergerbang status /foto-laporan/{public_id}.
 * - r15: rekomendasi AI disusun ulang dari kategori/urgensi AKHIR
 *   Gemini bila rekomendasi Gemini null.
 * - D1: hash isi menolak analisis basi saat edit/hide bersamaan
 *   (termasuk detik yang sama) tanpa riwayat "Verifikasi awal
 *   gagal" yang menyesatkan.
 */
class Hunt20G4Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        // Disk 'foto' sudah di-fake TestCase (H20-r06).
    }

    private function laporanBerfoto(string $status, array $tambahan = []): Report
    {
        $path = 'reports/foto-'.strtolower(str_replace('_', '-', $status)).'-'.uniqid().'.jpg';
        Storage::disk('foto')->put($path, 'isi-foto-'.$status);

        return $this->createReport(array_merge([
            'status' => $status,
            'photo_path' => $path,
        ], $tambahan));
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.$peran,
            'email' => 'staf-'.$peran.'-g4@lampungcare.local',
            'password' => Hash::make('StafBaru#2026Kuat'),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        return $staf;
    }

    private function loginStaf(string $peran): void
    {
        $staf = $this->buatStaf($peran);
        $this->actingAs($staf, 'admin');
        // admin_login_at + password_hash: gerbang sesi admin +
        // AuthenticateSession (ganti user di tengah tes).
        $this->withSession([
            'admin_login_at' => now()->timestamp,
            'password_hash_admin' => $staf->getAuthPassword(),
        ]);
    }

    // ------------------------------------------------------------------
    // r06 — gerbang publik
    // ------------------------------------------------------------------

    public function test_r06_publik_hanya_diteruskan_dan_selesai(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        foreach ([Report::STATUS_TERUSKAN, Report::STATUS_SELESAI] as $status) {
            $report = $this->laporanBerfoto($status);
            $this->get('/foto-laporan/'.$report->public_id)
                ->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg');
        }

        foreach ([Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN, Report::STATUS_TOLAK] as $status) {
            $report = $this->laporanBerfoto($status);
            $this->get('/foto-laporan/'.$report->public_id)->assertNotFound();
        }
    }

    public function test_r06_selesai_tersembunyi_dari_admin_tetap_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // is_hidden (X) hanya menyembunyikan dari daftar admin;
        // laporan selesai tetap cerita sukses publik (keputusan user).
        $report = $this->laporanBerfoto(Report::STATUS_SELESAI);
        $report->forceFill(['is_hidden' => true])->save();

        $this->get('/foto-laporan/'.$report->public_id)->assertOk();
    }

    public function test_r06_placeholder_dan_public_id_asing_404(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'placeholder.jpg']);
        $this->assertNull($report->fotoUrl());
        $this->get('/foto-laporan/'.$report->public_id)->assertNotFound();
        $this->get('/foto-laporan/AAAAAAAAAAAAAAAA')->assertNotFound();
    }

    public function test_r06_admin_sesuai_peran_dan_cakupan(): void
    {
        $menunggu = $this->laporanBerfoto(Report::STATUS_ADMIN);
        $diteruskan = $this->laporanBerfoto(Report::STATUS_TERUSKAN);

        // Admin + Pengamat (read-only detail) boleh semua status.
        foreach ([User::PERAN_ADMIN, User::PERAN_MODERATOR, User::PERAN_PENGAMAT] as $peran) {
            $this->loginStaf($peran);
            $this->get('/foto-laporan/'.$menunggu->public_id)->assertOk();
        }

        // Petugas Lapangan: hanya diteruskan/selesai (cakupan ZIP #94).
        $this->loginStaf(User::PERAN_PETUGAS);
        $this->get('/foto-laporan/'.$menunggu->public_id)->assertNotFound();
        $this->get('/foto-laporan/'.$diteruskan->public_id)->assertOk();
    }

    public function test_r06_pemilik_terverifikasi_riwayat_boleh_semua_status(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->laporanBerfoto(Report::STATUS_TOLAK);

        $this->withSession([
            'riwayat_verified:'.$ditolak->tracking_code => true,
            'riwayat_verified_at:'.$ditolak->tracking_code => now()->timestamp,
        ])->get('/foto-laporan/'.$ditolak->public_id)->assertOk();

        // Flag kedaluwarsa (> 30 menit) tidak berlaku.
        $this->withSession([
            'riwayat_verified:'.$ditolak->tracking_code => true,
            'riwayat_verified_at:'.$ditolak->tracking_code => now()->timestamp - 1801,
        ])->get('/foto-laporan/'.$ditolak->public_id)->assertNotFound();
    }

    public function test_r06_pemegang_kode_lacak_hanya_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->laporanBerfoto(Report::STATUS_TOLAK);
        $menunggu = $this->laporanBerfoto(Report::STATUS_ADMIN);

        // Alur nyata: buka /lacak/{kode} dulu (memasang flag sesi),
        // lalu foto laporan ditolak tampil seperti sebelumnya.
        $this->get('/lacak/'.$ditolak->tracking_code)->assertOk();
        $this->get('/foto-laporan/'.$ditolak->public_id)->assertOk();

        // Tapi kode lacak TIDAK membuka foto belum-disetujui.
        $this->get('/lacak/'.$menunggu->tracking_code)->assertOk();
        $this->get('/foto-laporan/'.$menunggu->public_id)->assertNotFound();
    }

    // ------------------------------------------------------------------
    // r06 — file lama di disk public: URL lama mati
    // ------------------------------------------------------------------

    public function test_r06_migrasi_otomatis_memindah_foto_lama_dan_url_lama_mati(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->createReport([
            'status' => Report::STATUS_TOLAK,
            'photo_path' => 'reports/lama-ditolak.jpg',
        ]);
        Storage::disk('public')->put('reports/lama-ditolak.jpg', 'isi-lama');
        // File yatim laporan terhapus + foto cerita lama di folder sama.
        Storage::disk('public')->put('reports/yatim-lama.jpg', 'isi-yatim');
        Storage::disk('public')->put('reports/foto-cerita.jpg', 'isi-cerita');
        $cerita = new Story(['title' => 'Cerita lama', 'body' => str_repeat('isi cerita ', 10)]);
        $cerita->photo_path = 'reports/foto-cerita.jpg';
        $cerita->save();

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();

        // Foto laporan + yatim pindah ke privat; public kosong dari keduanya.
        Storage::disk('foto')->assertExists('reports/lama-ditolak.jpg');
        Storage::disk('public')->assertMissing('reports/lama-ditolak.jpg');
        Storage::disk('foto')->assertExists('reports/yatim-lama.jpg');
        Storage::disk('public')->assertMissing('reports/yatim-lama.jpg');
        // Hunt 29 A-r01: foto cerita lama ikut pindah ke privat.
        Storage::disk('foto')->assertExists('reports/foto-cerita.jpg');
        Storage::disk('public')->assertMissing('reports/foto-cerita.jpg');
        // Penanda tertulis.
        Storage::disk('foto')->assertExists(PhotoStorage::PENANDA_MIGRASI_PRIVAT);

        // Publik tetap tidak bisa; pemilik terverifikasi bisa.
        $this->get('/foto-laporan/'.$ditolak->public_id)->assertNotFound();
        $this->withSession([
            'riwayat_verified:'.$ditolak->tracking_code => true,
            'riwayat_verified_at:'.$ditolak->tracking_code => now()->timestamp,
        ])->get('/foto-laporan/'.$ditolak->public_id)->assertOk();
    }

    public function test_r06_route_memindah_file_lama_saat_diakses_pertama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/lama-teruskan.jpg',
        ]);
        Storage::disk('public')->put('reports/lama-teruskan.jpg', 'isi-lama');

        $this->get('/foto-laporan/'.$report->public_id)->assertOk();

        Storage::disk('foto')->assertExists('reports/lama-teruskan.jpg');
        Storage::disk('public')->assertMissing('reports/lama-teruskan.jpg');
    }

    public function test_r06_perintah_artisan_memindah_sesudah_penanda(): void
    {
        // Penanda sudah ada (migrasi otomatis pernah jalan), lalu file
        // lama muncul lagi (mis. pulih dari backup): perintah manual
        // tetap memindahkannya.
        Storage::disk('foto')->put(PhotoStorage::PENANDA_MIGRASI_PRIVAT, 'sudah');
        $this->createReport(['status' => Report::STATUS_TOLAK, 'photo_path' => 'reports/pulih.jpg']);
        Storage::disk('public')->put('reports/pulih.jpg', 'isi-pulih');

        $this->artisan('foto:pindah-privat')->assertExitCode(0);

        Storage::disk('foto')->assertExists('reports/pulih.jpg');
        Storage::disk('public')->assertMissing('reports/pulih.jpg');
    }

    public function test_r06_url_foto_di_detail_dan_peta_memakai_route(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->laporanBerfoto(Report::STATUS_TERUSKAN);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee('/foto-laporan/'.$report->public_id, false)
            ->assertDontSee('storage/reports/', false);

        $markers = $this->getJson('/api/peta/markers')->assertOk()->json();
        $marker = collect($markers['markers'] ?? $markers)->firstWhere('public_id', $report->public_id);
        $this->assertNotNull($marker, 'Marker laporan diteruskan harus ada di peta.');
        $this->assertStringContainsString('/foto-laporan/'.$report->public_id, (string) $marker['foto']);
    }

    // ------------------------------------------------------------------
    // r15 + D1 — Agen AI
    // ------------------------------------------------------------------

    private function layananAi(GeminiClient $gemini): AiAgentService
    {
        return new AiAgentService(
            new ReportClassifier,
            new CompletenessChecker,
            new UrgencyAssessor,
            new RecommendationComposer,
            $gemini,
        );
    }

    private function geminiStub(?array $hasil, ?\Closure $saatRefine = null): GeminiClient
    {
        return new class($hasil, $saatRefine) extends GeminiClient
        {
            public function __construct(private ?array $hasil, private ?\Closure $saatRefine) {}

            public function refine(Report $report, array $hasilAturan): ?array
            {
                if ($this->saatRefine !== null) {
                    ($this->saatRefine)($report);
                }

                return $this->hasil;
            }
        };
    }

    public function test_r15_rekomendasi_disusun_ulang_dari_nilai_akhir_gemini(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $kesehatan = Category::where('slug', 'kesehatan')->firstOrFail();

        $berhasil = $this->layananAi($this->geminiStub([
            'category_slug' => 'kesehatan',
            'urgency' => 'tinggi',
            'recommendation' => null,
        ]))->analyze($report);

        $this->assertTrue($berhasil);
        $segar = $report->fresh();
        $this->assertSame($kesehatan->id, $segar->ai_category_id);
        $this->assertSame('tinggi', $segar->ai_urgency);
        // Teks rekomendasi menyebut nilai AKHIR, bukan aturan lama.
        $this->assertStringContainsString('Kesehatan', (string) $segar->ai_recommendation);
        $this->assertStringContainsString('Tinggi', (string) $segar->ai_recommendation);
        $this->assertStringNotContainsString('Infrastruktur', (string) $segar->ai_recommendation);
    }

    public function test_d1_edit_bersamaan_detik_sama_menolak_analisis_basi_tanpa_riwayat_gagal(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $updatedAtAwal = $report->fresh()->updated_at->toDateTimeString();

        $berhasil = $this->layananAi($this->geminiStub(null, function (Report $r) use ($updatedAtAwal) {
            // Edit admin di jeda Gemini, updated_at SENGAJA detik sama.
            DB::table('reports')->where('id', $r->id)->update([
                'title' => 'Judul hasil edit admin yang berbeda sekali',
                'updated_at' => $updatedAtAwal,
            ]);
        }))->analyze($report);

        $this->assertFalse($berhasil);
        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertNull($segar->ai_analyzed_at);
        $this->assertNull($segar->ai_recommendation);
        $this->assertSame(0, ReportStatusHistory::where('report_id', $report->id)
            ->where('note', 'Verifikasi awal gagal, bisa diulang admin')->count());
    }

    public function test_d1_hide_saat_gemini_berjalan_tanpa_riwayat_gagal_menyesatkan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $updatedAtAwal = $report->fresh()->updated_at->toDateTimeString();

        $berhasil = $this->layananAi($this->geminiStub(null, function (Report $r) use ($updatedAtAwal) {
            DB::table('reports')->where('id', $r->id)->update([
                'is_hidden' => 1,
                'updated_at' => $updatedAtAwal,
            ]);
        }))->analyze($report);

        $this->assertFalse($berhasil);
        $segar = $report->fresh();
        $this->assertTrue((bool) $segar->is_hidden);
        $this->assertNull($segar->ai_analyzed_at);
        $this->assertSame(0, ReportStatusHistory::where('report_id', $report->id)
            ->where('note', 'Verifikasi awal gagal, bisa diulang admin')->count());
    }

    public function test_d1_kegagalan_sungguhan_tetap_menulis_riwayat_gagal(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $geminiMeledak = new class extends GeminiClient
        {
            public function refine(Report $report, array $hasilAturan): ?array
            {
                throw new \RuntimeException('gemini meledak');
            }
        };

        $this->assertFalse($this->layananAi($geminiMeledak)->analyze($report));
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)
            ->where('note', 'Verifikasi awal gagal, bisa diulang admin')->count());
    }
}
