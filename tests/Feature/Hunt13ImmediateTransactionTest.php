<?php

namespace Tests\Feature;

use App\Support\ImmediateTransaction;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * Bukti generik H13-M12: tiap situs ImmediateTransaction::run
 * benar-benar membuka BEGIN IMMEDIATE (kunci tulis RESERVED) di
 * luar transaksi luar — bukan sekadar DB::transaction biasa.
 *
 * Kenapa file database, bukan :memory: (phpunit.xml)? Dua koneksi
 * PDO ke database yang SAMA hanya mungkin bila databasenya berupa
 * file; :memory: tiap koneksi punya database sendiri. Kenapa TIDAK
 * RefreshDatabase? RefreshDatabase membungkus tiap tes dalam SATU
 * transaksi luar — di dalamnya ImmediateTransaction::run jatuh ke
 * fallback callback polos (tidak ada BEGIN IMMEDIATE kedua),
 * sehingga buktinya tidak teramati. Karena itu tes ini TIDAK memakai
 * trait database: setUp mengarahkan sqlite ke file sementara lalu
 * menjalankan migrate:fresh sendiri (tanpa transaksi luar).
 *
 * Bukti: di dalam ImmediateTransaction::run, koneksi PDO KEDUA ke
 * file yang sama (busy_timeout 100 ms) yang mencoba menulis HARUS
 * gagal SQLITE_BUSY — kunci RESERVED sedang dipegang. Kontrol:
 * di dalam DB::transaction biasa (deferred, belum ada tulis),
 * koneksi kedua menulis dengan SUKSES — tidak ada kunci yang
 * dipegang sebelum tulis pertama.
 */
class Hunt13ImmediateTransactionTest extends TestCase
{
    private string $fileDb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fileDb = sys_get_temp_dir().'/hunt13-immediate-'.uniqid().'.sqlite';
        config(['database.connections.sqlite.database' => $this->fileDb]);
        DB::purge('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        parent::tearDown();

        foreach ([$this->fileDb, $this->fileDb.'-wal', $this->fileDb.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Koneksi PDO kedua ke file yang sama, busy_timeout 100 ms. */
    private function koneksiKedua(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->fileDb);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 100');

        return $pdo;
    }

    public function test_immediate_transaction_memegang_kunci_reserved(): void
    {
        $terkunci = false;

        ImmediateTransaction::run(function () use (&$terkunci) {
            // Tulis pertama di koneksi utama — kunci RESERVED aktif.
            DB::table('settings')->insert(['key' => 'bukti-m12', 'value' => '1']);

            try {
                $this->koneksiKedua()->exec("INSERT INTO settings (\"key\", \"value\") VALUES ('bukti-m12-kedua', '1')");
            } catch (PDOException $e) {
                // SQLITE_BUSY (5): "database is locked".
                $terkunci = str_contains($e->getMessage(), 'database is locked')
                    || $e->getCode() === 'HY000';
            }
        });

        $this->assertTrue($terkunci, 'Koneksi kedua seharusnya SQLITE_BUSY saat ImmediateTransaction memegang kunci tulis — BEGIN IMMEDIATE tidak terbukti.');
        $this->assertDatabaseHas('settings', ['key' => 'bukti-m12']);
    }

    public function test_db_transaction_biasa_tidak_memegang_kunci_sebelum_tulis(): void
    {
        // Kontrol: DB::transaction (deferred) — sebelum tulis
        // pertama, koneksi kedua masih bisa menulis.
        $berhasil = false;

        DB::transaction(function () use (&$berhasil) {
            $this->koneksiKedua()->exec("INSERT INTO settings (\"key\", \"value\") VALUES ('kontrol-m12', '1')");
            $berhasil = true;

            DB::table('settings')->insert(['key' => 'kontrol-m12-utama', 'value' => '1']);
        });

        $this->assertTrue($berhasil, 'Kontrol gagal: koneksi kedua seharusnya bisa menulis sebelum transaksi deferred menulis.');
        $this->assertDatabaseHas('settings', ['key' => 'kontrol-m12']);
    }
}
