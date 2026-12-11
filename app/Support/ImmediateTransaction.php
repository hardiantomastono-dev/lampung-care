<?php

namespace App\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/** Transaksi tulis SQLite via BEGIN IMMEDIATE (lockForUpdate no-op di SQLite):
 * hitung + simpan terserialisasi. Callback jangan DB::transaction/RateLimiter tulis
 * di dalam; hanya error terkunci di-retry. */
class ImmediateTransaction
{
    private const PERCOBAAN_MAKSIMAL = 3;

    /** Kedalaman ImmediateTransaction::run() berjalan; >0 berarti sedang di dalam
     * transaksi ini (jangan BEGIN lagi). */
    private static int $kedalaman = 0;

    /** Tumpukan bingkai transaksi mentah SQLite yang sedang terbuka
     * (Hunt 32 B32-r02): tiap bingkai = callback yang didaftarkan
     * lewat daftarkanSetelahTransaksi() untuk dijalankan sesudah
     * COMMIT/ROLLBACK mentah bingkai itu. BEGIN mentah tidak
     * menaikkan transactionLevel() Laravel dan PDO::inTransaction()
     * pun false, jadi tanpa bingkai ini pemanggil (mis. cache
     * tertunda Setting) tidak bisa tahu ia di dalam transaksi.
     * Run() bersarang bergabung ke bingkai terluar (satu BEGIN
     * saja), jadi tumpukan normalnya berisi paling banyak satu
     * bingkai; bentuk tumpukan menjaga pendaftaran tetap menempel
     * ke bingkai yang benar bila kelak ada bingkai baru. */
    private static array $bingkaiMentah = [];

    /** Apakah pemanggil sedang berada di dalam ImmediateTransaction::run()? */
    public static function sedangBerjalan(): bool
    {
        return self::$kedalaman > 0;
    }

    /** Daftarkan callback untuk dijalankan sesudah transaksi mentah
     * SQLite yang sedang terbuka COMMIT / ROLLBACK (Hunt 32
     * B32-r02). Mengembalikan false bila TIDAK sedang di dalam
     * transaksi mentah (di luar run(), di dalam transaksi Laravel
     * biasa, atau driver bukan SQLite) — pemanggil lalu memakai
     * mekanisme transaksi Laravel (afterCommit/afterRollBack).
     * Callback commit hanya jalan sesudah COMMIT benar-benar
     * sukses; callback rollback jalan pada setiap kegagalan
     * (termasuk percobaan yang akan di-retry karena terkunci),
     * supaya keadaan tertunda percobaan gagal tidak bocor ke
     * percobaan berikutnya. */
    public static function daftarkanSetelahTransaksi(Closure $sesudahCommit, Closure $sesudahRollback): bool
    {
        if (self::$bingkaiMentah === []) {
            return false;
        }

        $teratas = array_key_last(self::$bingkaiMentah);
        self::$bingkaiMentah[$teratas]['commit'][] = $sesudahCommit;
        self::$bingkaiMentah[$teratas]['rollback'][] = $sesudahRollback;

        return true;
    }

    public static function run(Closure $callback, int $attempts = self::PERCOBAAN_MAKSIMAL): mixed
    {
        self::$kedalaman++;

        try {
            return self::jalankan($callback, $attempts);
        } finally {
            self::$kedalaman--;
        }
    }

    private static function jalankan(Closure $callback, int $attempts): mixed
    {
        $connection = DB::connection();

        // Driver bukan SQLite: kembalikan ke transaksi Laravel biasa
        // (di MySQL/PostgreSQL pola kunci baris tetap berlaku, dan
        // helper ini memang hanya ditujukan untuk SQLite).
        if ($connection->getDriverName() !== 'sqlite') {
            return DB::transaction($callback, $attempts);
        }

        // Bersarang di dalam transaksi mentah kita sendiri:
        // bergabung ke bingkai terluar — jangan BEGIN/COMMIT lagi
        // (BEGIN kedua melempar, dan ROLLBACK-nya akan membatalkan
        // transaksi luar). Kegagalan di sini merambat ke bingkai
        // luar yang me-rollback semuanya.
        if (self::$bingkaiMentah !== []) {
            return $callback();
        }

        // Sudah di dalam transaksi luar (Laravel/PDO): tidak bisa
        // BEGIN lagi; callback bergabung ke transaksi itu dan
        // afterCommit/afterRollBack Laravel yang berlaku.
        if ($connection->transactionLevel() > 0 || $connection->getPdo()->inTransaction()) {
            return $callback();
        }

        $percobaan = 0;

        while (true) {
            $percobaan++;
            $pdo = $connection->getPdo();
            $dimulai = false;
            self::$bingkaiMentah[] = ['commit' => [], 'rollback' => []];

            try {
                $pdo->exec('BEGIN IMMEDIATE TRANSACTION');
                $dimulai = true;

                $hasil = $callback();

                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                if ($dimulai) {
                    try {
                        $pdo->exec('ROLLBACK');
                    } catch (Throwable) {
                        // Transaksi sudah berakhir / gagal commit —
                        // tidak ada lagi yang bisa di-rollback.
                    }
                }

                // Bingkai dilepas SEBELUM callback rollback jalan
                // supaya callback itu (mis. invalidasi cache)
                // melihat keadaan di luar transaksi. Callback
                // rollback jalan walau ROLLBACK mentah gagal:
                // membuang keadaan tertunda + membaca ulang dari
                // database selalu aman.
                $bingkai = array_pop(self::$bingkaiMentah);
                foreach ($bingkai['rollback'] as $sesudahRollback) {
                    $sesudahRollback();
                }

                if (self::karenaDatabaseTerkunci($e) && $percobaan < $attempts) {
                    usleep(50_000 * $percobaan + random_int(0, 50_000));

                    continue;
                }

                throw $e;
            }

            // COMMIT sukses: callback commit jalan di LUAR try di
            // atas — kegagalannya tidak boleh dibaca sebagai
            // kegagalan transaksi (tidak ada ROLLBACK/retry untuk
            // transaksi yang sudah commit).
            $bingkai = array_pop(self::$bingkaiMentah);
            foreach ($bingkai['commit'] as $sesudahCommit) {
                $sesudahCommit();
            }

            return $hasil;
        }
    }

    /** Apakah exception ini SQLITE_BUSY (5) / SQLITE_LOCKED (6)? */
    private static function karenaDatabaseTerkunci(Throwable $e): bool
    {
        $sebelumnya = $e instanceof QueryException ? $e->getPrevious() : $e;

        if ($sebelumnya instanceof PDOException && isset($sebelumnya->errorInfo[1])) {
            return in_array((int) $sebelumnya->errorInfo[1], [5, 6], true);
        }

        return str_contains($e->getMessage(), 'database is locked')
            || str_contains($e->getMessage(), 'database table is locked');
    }
}
