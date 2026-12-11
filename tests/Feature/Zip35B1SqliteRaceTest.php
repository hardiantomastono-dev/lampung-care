<?php

namespace Tests\Feature;

use App\Models\ReportSupport;
use App\Services\SupportService;
use App\Support\ImmediateTransaction;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #35 B1 — race condition SQLite pada batas harian laporan
 * (5/hari/WA) dan batas dukungan (1/hari/laporan/IP + 20/hari/IP).
 *
 * lockForUpdate() adalah no-op di SQLite, jadi kedua jalur kini
 * diserialisasi dengan BEGIN IMMEDIATE (App\Support\
 * ImmediateTransaction). Test sekuensial di bawah memastikan
 * batasnya tetap ditegakkan; dua test paralel di akhir menjalankan
 * DUA PROSES PHP terpisah (tests/Support/concurrent_worker.php)
 * yang menghantam endpoint yang sama pada satu file database —
 * karena RefreshDatabase membungkus test ini dalam transaksi,
 * konkurensi sungguhan hanya bisa terjadi antar-proses.
 *
 * CATATAN: test paralel butuh PHP CLI (PHP_BINARY) + proc_open.
 * Bila tidak tersedia, keduanya di-skip — JANGAN dianggap lolos.
 */
class Zip35B1SqliteRaceTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    // ------------------------------------------------------------------
    // Konfigurasi SQLite
    // ------------------------------------------------------------------

    public function test_konfigurasi_sqlite_b1(): void
    {
        $sqlite = config('database.connections.sqlite');

        $this->assertSame(5000, $sqlite['busy_timeout']);
        $this->assertSame('WAL', $sqlite['journal_mode']);
        $this->assertSame('IMMEDIATE', $sqlite['transaction_mode']);
    }

    // ------------------------------------------------------------------
    // Batas harian laporan per WA (sekuensial)
    // ------------------------------------------------------------------

    public function test_batas_harian_wa_lima_laporan_ditegakkan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 0; $i < 5; $i++) {
            $this->createReport(['title' => "Laporan WA hari ini ke-{$i}"]);
        }

        $this->post('/lapor', $this->validPayload())
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        $this->assertDatabaseCount('reports', 5);
    }

    public function test_batas_harian_wa_format_62_dihitung_sama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 5 laporan tersimpan dengan format 62... — kiriman ke-6
        // dengan format 08... untuk nomor yang sama tetap ditolak:
        // normalisasi WA harus berlaku di pemeriksaan batas.
        for ($i = 0; $i < 5; $i++) {
            $this->createReport([
                'title' => "Laporan WA 62 hari ini ke-{$i}",
                'reporter_wa' => '6281234567890',
            ]);
        }

        $this->post('/lapor', $this->validPayload(['reporter_wa' => '081234567890']))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        $this->assertDatabaseCount('reports', 5);
    }

    // ------------------------------------------------------------------
    // Batas dukungan (sekuensial)
    // ------------------------------------------------------------------

    public function test_dukung_batas_per_laporan_ditegakkan(): void
    {
        // Hunt 22 M10: yang mengikat unik per akun, bukan per IP.
        $warga = $this->masukSebagaiWarga();
        $report = $this->createReport(['status' => 'diteruskan']);

        $dukungan = ReportSupport::create([
            'report_id' => $report->id,
            'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
            'ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key')),
        ]);
        $dukungan->forceFill(['user_id' => $warga->id])->save();

        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');

        $this->assertSame(1, ReportSupport::count());
    }

    public function test_dukung_batas_global_ditegakkan(): void
    {
        $warga = $this->masukSebagaiWarga(); // Hunt 22 M10: per akun
        $reports = [];
        for ($i = 0; $i < 21; $i++) {
            // R11-17: dukungan diblokir sampai laporan disetujui.
            $reports[] = $this->createReport(['title' => "Laporan dukung global B1 {$i}", 'status' => 'diteruskan']);
        }

        $this->isiDukunganHariIni(20, $reports, $warga->id);

        $this->post('/permasalahan/'.$reports[20]->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Batas dukungan akun Anda sudah tercapai (maksimal '.SupportService::DUKUNGAN_HARIAN_PER_AKUN.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.');

        $this->assertSame(20, ReportSupport::count());
    }

    /** Isi dukungan hari ini milik akun yang masuk (Hunt 22 M10). */
    private function isiDukunganHariIni(int $jumlah, array $reports, ?int $userId = null): void
    {
        $ipHash = hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));

        for ($i = 0; $i < $jumlah; $i++) {
            $dukungan = ReportSupport::create([
                'report_id' => $reports[$i]->id,
                'token_hash' => hash_hmac('sha256', str_repeat((string) ($i % 10), 64), (string) config('app.key')),
                'ip_hash' => $ipHash,
            ]);
            if ($userId !== null) {
                $dukungan->forceFill(['user_id' => $userId])->save();
            }
        }
    }

    // ------------------------------------------------------------------
    // Helper ImmediateTransaction di dalam transaksi test
    // ------------------------------------------------------------------

    public function test_immediate_transaction_berjalan_di_dalam_transaksi_test(): void
    {
        // RefreshDatabase membungkus test dalam transaksi — helper
        // harus fallback menjalankan callback langsung (tanpa BEGIN
        // baru) dan tetap mengembalikan nilainya.
        $report = $this->createReport();

        $hasil = ImmediateTransaction::run(fn () => ReportSupport::create([
            'report_id' => $report->id,
            'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
            'ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key')),
        ]));

        $this->assertNotNull($hasil->id);
        $this->assertSame(1, ReportSupport::count());
    }

    // ------------------------------------------------------------------
    // Uji konkurensi antar-proses (butuh PHP CLI + proc_open)
    // ------------------------------------------------------------------

    public function test_dukung_paralel_dua_proses_hanya_satu_berhasil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('dukung');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-support']);
            $publicId = $setup['PUBLIC_ID'];
            $reportId = (int) $setup['REPORT_ID'];

            // Hunt 22 M10: akun berbeda di IP sama kini sama-sama boleh;
            // yang berlomba adalah akun yang SAMA dari dua proses.
            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-support', '--public-id='.$publicId, '--email=warga-bersama@contoh.id', '--token='.Str::random(64)],
                ['--mode=run-support', '--public-id='.$publicId, '--email=warga-bersama@contoh.id', '--token='.Str::random(64)],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ok', 'per_laporan'], $hasil,
                'Dua dukungan paralel harus menghasilkan tepat satu ok + satu per_laporan, dapat: '.json_encode($hasil));

            $hitung = $this->jalankanWorker($db, ['--mode=count-support', '--report-id='.$reportId]);
            $this->assertSame('1', $hitung['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    public function test_lapor_paralel_dua_proses_hanya_satu_berhasil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('lapor');

        try {
            // Setup: 4 laporan hari ini untuk satu WA (batas 5).
            $setup = $this->jalankanWorker($db, ['--mode=setup-report']);

            $args = [
                '--mode=run-report',
                '--category-id='.$setup['CATEGORY_ID'],
                '--district-id='.$setup['DISTRICT_ID'],
                '--village-id='.$setup['VILLAGE_ID'],
                '--wa='.$setup['WA'],
            ];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db, $args, $args);

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['limit', 'ok'], $hasil,
                'Dua laporan paralel di batas harus menghasilkan tepat satu ok + satu limit, dapat: '.json_encode($hasil));

            $hitung = $this->jalankanWorker($db, ['--mode=count-report', '--wa='.$setup['WA']]);
            $this->assertSame('5', $hitung['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    // ------------------------------------------------------------------
    // Pembantu proses worker
    // ------------------------------------------------------------------

    private function butuhProsesParalel(): void
    {
        if ($this->phpBiner() === '' || ! function_exists('proc_open')) {
            $this->markTestSkipped('Uji konkurensi butuh PHP CLI + proc_open.');
        }
    }

    /**
     * Binary PHP untuk worker subprocess.
     *
     * Bawaan: PHP_BINARY (binary yang menjalankan phpunit ini). Bila
     * PHP di mesin ini berupa WRAPPER script yang memuat ekstensi
     * lewat -d (mis. runtime di VM ini: ~/workspace/.php-runtime/php),
     * PHP_BINARY menunjuk binary mentah di dalamnya TANPA ekstensi
     * (tanpa mbstring/pdo_sqlite) sehingga worker gagal bootstrap
     * (polyfill mbstring butuh iconv yang juga tidak ada). Dalam
     * kasus itu, set env LC_TEST_PHP ke path wrapper/script php-nya,
     * mis. LC_TEST_PHP=/home/hatch/workspace/.php-runtime/php.
     * Di mesin php normal (mis. laptop user, D:\PHP\php.exe) tidak
     * perlu env ini — PHP_BINARY sudah cukup.
     */
    private function phpBiner(): string
    {
        $dariEnv = getenv('LC_TEST_PHP');

        if (is_string($dariEnv) && $dariEnv !== '') {
            return $dariEnv;
        }

        return PHP_BINARY ?: 'php';
    }

    private function jalurWorker(): string
    {
        return dirname(__DIR__).'/Support/concurrent_worker.php';
    }

    /** File sqlite sementara (harus SUDAH ADA sebelum konektor membukanya). */
    private function dbSementara(string $nama): string
    {
        $db = sys_get_temp_dir().'/lc-b1-'.$nama.'-'.uniqid().'.sqlite';
        touch($db);

        return $db;
    }

    private function bersihkanDb(string $db): void
    {
        foreach ([$db, $db.'-wal', $db.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Env subprocess: sama seperti phpunit.xml, tapi DB menunjuk file test. */
    private function envWorker(string $db): array
    {
        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'BCRYPT_ROUNDS' => '4',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $db,
            'DB_URL' => '',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];
    }

    private function prosesWorker(string $db, array $args, int $timeout = 120): Process
    {
        return new Process(
            array_merge([$this->phpBiner(), $this->jalurWorker()], $args),
            null,
            $this->envWorker($db),
            null,
            $timeout,
        );
    }

    /** Jalankan satu worker sampai selesai; kembalikan baris KEY=VALUE. */
    private function jalankanWorker(string $db, array $args, int $timeout = 120): array
    {
        $proses = $this->prosesWorker($db, $args, $timeout);
        $proses->run();

        $this->assertTrue($proses->isSuccessful(),
            'Worker gagal ('.implode(' ', $args).'): '.$proses->getOutput().$proses->getErrorOutput());

        return $this->parseOutput($proses->getOutput());
    }

    /** Jalankan dua worker PARALEL; kembalikan hasil masing-masing. */
    private function duaWorkerParalel(string $db, array $args1, array $args2): array
    {
        $proses1 = $this->prosesWorker($db, $args1, 60);
        $proses2 = $this->prosesWorker($db, $args2, 60);
        $proses1->start();
        $proses2->start();
        $proses1->wait();
        $proses2->wait();

        foreach ([$proses1, $proses2] as $i => $proses) {
            $this->assertTrue($proses->isSuccessful(),
                'Worker paralel '.($i + 1).' gagal: '.$proses->getOutput().$proses->getErrorOutput());
        }

        return [$this->parseOutput($proses1->getOutput()), $this->parseOutput($proses2->getOutput())];
    }

    /** "KUNCI=nilai" per baris -> array asosiatif. */
    private function parseOutput(string $output): array
    {
        $hasil = [];

        foreach (explode("\n", trim($output)) as $baris) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', $baris, $m)) {
                $hasil[$m[1]] = $m[2];
            }
        }

        return $hasil;
    }
}
