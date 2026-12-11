<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Http\Controllers\ReportController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 28 — klaster backend (ZIP #116). */
class Hunt28BackendTest extends TestCase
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
            'email' => 'admin28-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    public function test_negasi_konteks_bentuk_baru_dua_arah(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            'Banjir besar tidak ada lagi korban jiwa di desa kami' => 'tinggi',
            'Kebakaran besar tidak ada lagi korban, api membesar' => 'tinggi',
            'Banjir, ini hanya simulasi di desa sebelah, desa kami terendam sungguhan' => 'tinggi',
            'Banjir, tidak ada di desa sebelah. Desa kami terendam dan warga terjebak' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, di desa kami air naik dan warga mengungsi' => 'tinggi',
            'Banjir, simulasi saja tidak cukup, warga terjebak butuh perahu' => 'tinggi',
            'Banjir, ini simulasi evakuasi yang gagal total warga terjebak di rumah' => 'tinggi',
            'Banjir tidak ada untuk korban jiwa' => 'tinggi',
            'Banjir desa, tidak ada' => 'sedang',
            'Banjir kemarin, tidak ada lagi' => 'sedang',
            'Banjir bandang besar sekali tidak ada lagi' => 'sedang',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    public function test_pencarian_kata_utuh_unicode_dan_punctuasi_tepi(): void
    {
        $this->masukSebagaiWarga();
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Évakuasi warga café Banjir melanda',
            'description' => 'Warga dievakuasi ke balai desa yang aman.',
        ]);

        $this->get('/permasalahan?q='.urlencode('évakuasi'))->assertOk()->assertSee('Évakuasi warga');
        $this->get('/permasalahan?q='.urlencode('café'))->assertOk()->assertSee('Évakuasi warga');
        $this->get('/permasalahan?q=caf')->assertOk()->assertDontSee('Évakuasi warga');
        $this->get('/permasalahan?q='.urlencode('banjir,'))->assertOk()->assertSee('Évakuasi warga');
        $this->get('/permasalahan?q='.urlencode('"banjir"'))->assertOk()->assertSee('Évakuasi warga');
    }

    public function test_where_kata_utuh_mariadb_regexp_dan_driver_asing_like(): void
    {
        $metode = new ReflectionMethod(ReportController::class, 'whereKataUtuh');
        $metode->setAccessible(true);
        $controller = app(ReportController::class);

        foreach (['mariadb' => 'regexp_like', 'mysql' => 'regexp_like', 'pgsql' => 'like'] as $driver => $harap) {
            $tangkap = null;
            $query = new class($driver, $tangkap)
            {
                public function __construct(private string $driver, public &$tangkap) {}

                public function getConnection()
                {
                    $driver = $this->driver;

                    return new class($driver)
                    {
                        public function __construct(private string $driver) {}

                        public function getDriverName(): string
                        {
                            return $this->driver;
                        }
                    };
                }

                public function whereRaw($sql, $bindings = [])
                {
                    $this->tangkap = [$sql, $bindings];

                    return $this;
                }
            };
            $metode->invoke($controller, $query, 'title', 'banjir');
            $this->assertStringContainsString($harap, $tangkap[0], $driver);
            if ($harap === 'regexp_like') {
                $this->assertStringContainsString('\\p{L}', $tangkap[1][0], $driver);
            } else {
                $this->assertStringNotContainsString('glob', $tangkap[0], $driver);
            }
        }
    }

    public function test_filter_kategori_kecamatan_digit_utuh(): void
    {
        $this->assertNull(Report::filterId('1.9', \App\Models\Category::class));
        $this->assertNull(Report::filterId('1e1', \App\Models\Category::class));
        $this->assertSame($this->category->id, Report::filterId((string) $this->category->id, \App\Models\Category::class));

        $metode = new ReflectionMethod(AdminController::class, 'filterIdAdmin');
        $metode->setAccessible(true);
        $controller = app(AdminController::class);
        $this->assertNull($metode->invoke($controller, '1.9', \App\Models\District::class));
        $this->assertNull($metode->invoke($controller, '1e1', \App\Models\District::class));
    }

    public function test_kuota_kirim_ganti_email_per_akun(): void
    {
        Mail::fake();
        $this->loginAdmin();

        for ($i = 1; $i <= 3; $i++) {
            $this->post('/admin/pengaturan/email', [
                'current_password' => self::SANDI,
                'email' => "baru{$i}@contoh.id",
            ])->assertSessionHas('success');
        }
        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'baru4@contoh.id',
        ])->assertSessionHas('error');
        $this->assertStringContainsString('maksimal 3 permintaan per 10 menit', (string) session('error'));
    }

    public function test_foto_cerita_draf_bergerbang_terbit_dan_admin(): void
    {
        Storage::disk('public')->put('stories/draf-rahasia.jpg', 'isi-foto');
        $draf = Story::create([
            'title' => 'Cerita Draf', 'body' => 'Isi draf.', 'author_name' => 'Warga',
            'photo_path' => 'stories/draf-rahasia.jpg', 'published_at' => null,
        ]);

        $this->masukSebagaiWarga();
        $this->get('/foto-cerita/'.$draf->id)->assertNotFound();

        $this->flushSession();
        $this->loginAdmin();
        $this->get('/foto-cerita/'.$draf->id)->assertOk();
        // File lama pindah ke privat: URL storage lama mati.
        $this->assertFalse(Storage::disk('public')->exists('stories/draf-rahasia.jpg'));
        $this->assertTrue(Storage::disk('foto')->exists('stories/draf-rahasia.jpg'));

        $draf->update(['published_at' => now()->subHour()]);
        $this->flushSession();
        $this->masukSebagaiWarga();
        $this->get('/foto-cerita/'.$draf->id)->assertOk();

        $draf->update(['published_at' => null]);
        $this->get('/foto-cerita/'.$draf->id)->assertNotFound();
    }

    public function test_rekomendasi_historis_dan_instansi_efektif_tampil(): void
    {
        $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $instansiManual = \App\Models\Institution::first();
        $report->tulisKolomInternal([
            'ai_analyzed_at' => now(),
            'ai_mode' => 'aturan',
            'ai_recommendation' => 'Teruskan ke dinas terkait. Rekomendasi ini masih menunggu peninjauan admin; laporan belum diteruskan dan belum ditangani.',
            'institution_id' => $instansiManual->id,
        ]);

        $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->assertSee('Rekomendasi historis')
            ->assertSee('Instansi tujuan (efektif)')
            ->assertSee('Instansi dari kategori saran')
            ->assertSee($instansiManual->name);
    }

    public function test_audit_penolakan_kuota_reanalyze_terdedup(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$report->id, 600);
        }

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')->assertSessionHas('error');
        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')->assertSessionHas('error');

        $this->assertSame(1, AdminAuditLog::where('aksi', 'analisis_ulang_laporan')
            ->where('detail', 'like', '%tombol analisis ulang tidak dijalankan%')->count());
    }

    public function test_kegagalan_basi_sesudah_bersih_tidak_mengunci(): void
    {
        $admin = $this->loginAdmin();
        Cache::put('konfirmasi-sandi:'.$admin->id, [
            'gagal' => 0,
            'pending' => [],
            'jendela_selesai' => null,
            'generasi' => 2,
            'bersih_pada' => now()->timestamp,
        ], 1200);

        $metode = new ReflectionMethod(AdminController::class, 'catatGagalKonfirmasi');
        $metode->setAccessible(true);
        $tokenBasi = 'tokenlama.'.(now()->timestamp - 300).'.1';
        $metode->invoke(app(AdminController::class), 'ganti_email', $tokenBasi);

        $state = Cache::get('konfirmasi-sandi:'.$admin->id);
        $this->assertSame(0, $state['gagal'] ?? 0);
    }

    public function test_ekspor_chunk_dan_catatan_dua_belas_kolom(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        // Hunt 29: snapshot id dulu, bukan chunk offset.
        $this->assertStringContainsString("pluck('reports.id')", $sumber);
        $this->assertStringNotContainsString('$query->chunk(100', $sumber);
        $this->assertStringNotContainsString('$query->cursor()', $sumber);
        $this->assertStringContainsString('array_fill(0, 11', $sumber);
        $this->assertStringContainsString('kembalikanSlotRateLimiter($kunciKuotaEkspor', $sumber);

        $this->loginAdmin();
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Laporan ekspor uji']);
        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $this->assertStringContainsString('ID Publik', $respons->streamedContent() ?? '');
    }
}
