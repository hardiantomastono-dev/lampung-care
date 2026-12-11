<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Checkpoint WAL SQLite (PRAGMA wal_checkpoint(TRUNCATE)) sebelum backup/rotasi
 * APP_KEY, supaya transaksi di -wal tidak hilang. Menolak bila koneksi bukan
 * SQLite. */
class DbCheckpoint extends Command
{
    protected $signature = 'db:checkpoint';

    protected $description = 'Jalankan PRAGMA wal_checkpoint(TRUNCATE) pada database SQLite (kosongkan file -wal ke database utama) — sebelum backup.';

    public function handle(): int
    {
        $driver = (string) config('database.default');

        if ($driver !== 'sqlite') {
            $this->error("db:checkpoint hanya untuk SQLite (koneksi default saat ini: '{$driver}'). Batal — tidak ada yang diubah.");

            return self::FAILURE;
        }

        try {
            $hasil = DB::select('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (\Throwable $e) {
            $this->error('wal_checkpoint gagal: '.class_basename($e).' — '.$e->getMessage());

            return self::FAILURE;
        }

        // PRAGMA mengembalikan satu baris: busy (0 = tidak ada
        // koneksi lain yang menahan), log (halaman di -wal), checkpointed.
        $baris = $hasil[0] ?? null;
        $busy = $baris !== null ? (int) ($baris->busy ?? 0) : 0;
        $log = $baris !== null ? (int) ($baris->log ?? 0) : 0;
        $tercheckpoint = $baris !== null ? (int) ($baris->checkpointed ?? 0) : 0;

        // Checkpoint PARSIAL bukan sukses — bila ada koneksi lain yang menahan
        // (busy=1) atau tidak semua halaman -wal tertulis (checkpointed < log).
        if ($busy === 1 || $tercheckpoint < $log) {
            $this->warn("PERINGATAN db:checkpoint: checkpoint PARSIAL — {$tercheckpoint} dari {$log} halaman -wal tertulis".($busy === 1 ? ' (ada koneksi lain yang menahan, busy=1)' : '').'. Backup yang dibuat sekarang bisa kehilangan transaksi yang masih tertahan di -wal. Tutup koneksi lain ke database lalu jalankan db:checkpoint ulang.');
            $this->info("wal_checkpoint selesai (parsial): {$tercheckpoint} dari {$log} halaman -wal ditulis ke database utama.");

            return self::FAILURE;
        }

        $this->info("wal_checkpoint selesai: {$tercheckpoint} dari {$log} halaman -wal ditulis ke database utama.");

        return self::SUCCESS;
    }
}
