<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * H15-M3 — OTP sekali-pakai di AuthController harus terserialisasi
 * (ImmediateTransaction::run, BEGIN IMMEDIATE).
 *
 * Dua proses PHP terpisah memakai OTP yang SAMA secara bersamaan
 * lewat POST /lupa-kata-sandi: hanya SATU yang boleh berhasil
 * reset; yang kalah harus ditolak rapi (OTP sudah terpakai), bukan
 * ikut mengganti kata sandi. Pola worker sama seperti
 * Zip35B1SqliteRaceTest (tests/Support/concurrent_worker.php,
 * mode setup-otp / run-reset / count-reset).
 *
 * CATATAN: test paralel butuh PHP CLI (PHP_BINARY) + proc_open.
 * Bila tidak tersedia, test di-skip — JANGAN dianggap lolos.
 */
class Hunt15OtpRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_otp_paralel_dua_proses_hanya_satu_berhasil(): void
    {
        $this->butuhProsesParalel();

        $db = $this->dbSementara('otp');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-otp']);

            $args = [
                '--mode=run-reset',
                '--email='.$setup['EMAIL'],
                '--otp='.$setup['OTP'],
                '--password=BaruKuat123!x',
            ];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db, $args, $args);

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ok', 'terpakai'], $hasil,
                'Dua reset OTP paralel harus menghasilkan tepat satu ok + satu terpakai, dapat: '.json_encode($hasil));

            $hitung = $this->jalankanWorker($db, ['--mode=count-reset', '--email='.$setup['EMAIL']]);
            $this->assertSame('1', $hitung['COUNT'], 'OTP harus tepat sekali terpakai.');
        } finally {
            $this->bersihkanDb($db);
        }
    }

    // ------------------------------------------------------------------
    // Pembantu proses worker (disalin dari Zip35B1SqliteRaceTest)
    // ------------------------------------------------------------------

    private function butuhProsesParalel(): void
    {
        if ($this->phpBiner() === '' || ! function_exists('proc_open')) {
            $this->markTestSkipped('Uji konkurensi butuh PHP CLI + proc_open.');
        }
    }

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
        $db = sys_get_temp_dir().'/lc-h15-'.$nama.'-'.uniqid().'.sqlite';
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
            // BCRYPT_ROUNDS=12 (seperti produksi): Hash::check OTP di
            // resetPassword memakan ~250 ms, jadi kedua worker
            // menyelesaikan pemeriksaan hash hampir bersamaan lalu
            // masuk transaksi dalam jendela yang sama — tanpa itu
            // (4 ronde) jendela race terlalu sempit dan cacat
            // DEFERRED tidak pernah terpicu di mesin ini.
            'BCRYPT_ROUNDS' => '12',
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
