<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use App\Models\Report;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 32 wilayah 2 — B32-r01/A-r06 penjaga andaian negasi
 * menelan bahaya nyata sesudah penanda kalau/jika/bila (bergantung
 * koma), B32-r11 sisa beda pemisah kata-utuh GLOB SQLite vs
 * MariaDB di luar radikal Yi (combining marks + Tibet So dsb.). */
class Hunt32W2NegasiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
    }

    // --- B32-r01/A-r06: bahaya nyata sesudah penanda andaian ---

    public function test_bahaya_nyata_sesudah_penanda_andaian_tidak_tertelan(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // Contoh persis B32-r01 (judul netral).
            'Kalau ditanya warga banjir bandang sedang melanda desa kami' => 'tinggi',
            'Jika melihat banjir bandang segera laporkan air masuk rumah' => 'tinggi',
            'Bila perlu ketahui banjir bandang sudah menggenang' => 'tinggi',
            // Kontrol B32-r01 yang sudah benar tetap benar.
            'Seandainya dulu tanggul jebol, sekarang banjir bandang melanda' => 'tinggi',
            'Banjir bandang melanda, kalau hujan lagi warga belum mengungsi' => 'tinggi',
            // Contoh persis A-r06: tanpa koma dan dengan koma sama.
            'Kalau hujan lagi banjir sungguhan menggenang rumah kami warga terjebak di atap minta tolong' => 'tinggi',
            'Kalau hujan lagi, banjir sungguhan menggenang rumah kami warga terjebak di atap minta tolong' => 'tinggi',
            'Jika banjir datang lagi warga tidak bisa mengungsi air sepinggang di rumah kami' => 'tinggi',
            'Jika banjir datang lagi, warga tidak bisa mengungsi air sepinggang di rumah kami' => 'tinggi',
            // Penegasan fakta kini di segmen berawalan andaian:
            // dengan/tanpa koma sama-sama membatalkan negasi sah.
            'Banjir tidak ada. Kalau hujan lagi warga minta tolong sekarang' => 'tinggi',
            'Banjir tidak ada. Kalau hujan lagi, warga minta tolong sekarang' => 'tinggi',
            'Banjir tidak ada. Kalau hujan lagi banjir sungguhan menggenang rumah kami warga terjebak di atap minta tolong' => 'tinggi',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    public function test_andaian_sungguhan_tetap_ternegasi(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // Andaian sungguhan: kata kunci di dalam klausa andaian,
            // dengan/tanpa koma sama-sama bukan kejadian sekarang.
            'Kalau banjir datang, warga harus mengungsi ke balai desa' => 'sedang',
            'Kalau banjir datang warga harus mengungsi ke balai desa' => 'sedang',
            'Kalau banjir melanda desa kami warga mengungsi' => 'sedang',
            'Kalau hujan lagi banjir datang warga mengungsi' => 'sedang',
            'Kalau besok pagi banjir datang warga mengungsi' => 'sedang',
            'Jika banjir sudah surut warga kembali ke rumah' => 'sedang',
            // Kontrafaktual selalu andaian (Hunt 31 B-r01).
            'Seandainya tanggul jebol warga minta tolong' => 'sedang',
            'Banjir tidak ada. Seandainya tanggul jebol warga minta tolong' => 'sedang',
            'Banjir tidak ada. Seandainya warga tidak bisa mengungsi' => 'sedang',
            // Hipotetis lama Hunt 30/31 tetap tidak membatalkan
            // negasi yang sah.
            'Banjir tidak ada. Kalau hujan lagi warga belum mengungsi' => 'sedang',
            'Banjir tidak ada. Kalau hujan lagi warga belum mengungsi dari rumah' => 'sedang',
            'Banjir tidak ada. Kalau hujan lagi rumah kami tenggelam' => 'sedang',
            'Banjir tidak ada lagi' => 'sedang',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    public function test_classifier_kategori_sesudah_penanda_andaian(): void
    {
        $classifier = new ReportClassifier;
        $kasus = [
            // Kata kunci kategori nyata sesudah penanda pembuka
            // klausa lain / berpredikat fakta kini tetap terhitung.
            'Kalau ditanya warga sampah menumpuk di tepi sungai' => 'kebersihan-lingkungan',
            'Bila perlu ketahui jalan rusak parah di depan balai desa' => 'infrastruktur',
            'Kalau ditanya warga banjir bandang sedang melanda desa kami' => 'infrastruktur',
            'Jika melihat banjir bandang segera laporkan air masuk rumah' => 'infrastruktur',
            // Andaian sungguhan tetap ternegasi di classifier juga.
            'Kalau sampah menumpuk di sungai warga akan membersihkannya' => 'lainnya',
            'Kalau jalan rusak warga akan berhati-hati melintas' => 'lainnya',
            'Kalau banjir datang warga akan mengungsi ke balai desa' => 'lainnya',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $classifier->suggest($r)['category_slug'], $deskripsi);
        }
    }

    // --- B32-r11: pemisah kata-utuh SQLite vs MariaDB ---

    public function test_pencarian_kata_utuh_combining_mark_dan_simbol_tibet(): void
    {
        $this->masukSebagaiWarga();
        foreach ([
            // Tanda gabung menempel = kata berbeda, BUKAN kata utuh
            // "banjir" (semantik \p{M} bukan pemisah, kedua jalur).
            "Banjir\u{0301} PenandaAcutWarga berkumpul",       // combining acute Mn
            "Banjir\u{0FC6} PenandaTibetMnWarga berkumpul",    // Tibet Mn
            // Simbol/tanda baca = pemisah, cocok kata utuh "banjir"
            // di kedua jalur (dulu SQLite menelannya sebagai
            // bukan pemisah).
            "Banjir\u{0FBE} PenandaTibetSoWarga berkumpul",    // Tibet So
            "Banjir\u{0FC7} PenandaTibetSo2Warga berkumpul",   // Tibet So
            "Banjir\u{0F85} PenandaTibetPoWarga berkumpul",    // Tibet Po
            "Banjir\u{0375} PenandaYunaniSkWarga berkumpul",   // Yunani Sk
            "Banjir\u{30A0} PenandaKatakanaPdWarga berkumpul", // Katakana Pd
            'Banjir PenandaBiasaWarga berkumpul',
        ] as $judul) {
            $this->createReport([
                'status' => Report::STATUS_TERUSKAN,
                'title' => $judul,
                'description' => 'Warga berkumpul di balai desa yang aman.',
            ]);
        }

        $respons = $this->get('/permasalahan?q=banjir')->assertOk();
        $respons->assertSee('PenandaTibetSoWarga');
        $respons->assertSee('PenandaTibetSo2Warga');
        $respons->assertSee('PenandaTibetPoWarga');
        $respons->assertSee('PenandaYunaniSkWarga');
        $respons->assertSee('PenandaKatakanaPdWarga');
        $respons->assertSee('PenandaBiasaWarga');
        $respons->assertDontSee('PenandaAcutWarga');
        $respons->assertDontSee('PenandaTibetMnWarga');

        // Kata pencarian yang sendiri memuat tanda gabung tetap
        // utuh (tidak dipangkas jadi "banjir") dan hanya cocok
        // judul bertanda gabung yang sama.
        $responsAcut = $this->get('/permasalahan?q='.urlencode("banjir\u{0301}"))->assertOk();
        $responsAcut->assertSee('PenandaAcutWarga');
        $responsAcut->assertDontSee('PenandaBiasaWarga');
    }

    public function test_pola_mariadb_pemisah_lnm_sama_dengan_sqlite(): void
    {
        $metode = new ReflectionMethod(ReportController::class, 'whereKataUtuh');
        $metode->setAccessible(true);
        $controller = app(ReportController::class);

        foreach (['mariadb', 'mysql'] as $driver) {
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
            $this->assertStringContainsString('regexp_like', $tangkap[0], $driver);
            // Definisi pemisah yang sama dengan kelas GLOB SQLite:
            // bukan pemisah = \p{L}\p{N}\p{M} (Hunt 32 B32-r11).
            $this->assertSame(
                '(^|[^\p{L}\p{N}\p{M}])banjir([^\p{L}\p{N}\p{M}]|$)',
                $tangkap[1][0],
                $driver
            );
        }
    }
}
