<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tes db:checkpoint (H13-r20).
 *
 * SENGAJA tanpa RefreshDatabase: PRAGMA wal_checkpoint(TRUNCATE)
 * tidak bisa jalan di dalam transaksi tulis — RefreshDatabase
 * membungkus tiap tes dalam transaksi luar, sehingga perintah
 * gagal dengan exit 1 di sana (bukan cacat perintah: di produksi
 * tidak ada transaksi luar). Tes ini memakai database :memory:
 * tanpa transaksi luar, seperti pemakaian CLI sungguhan.
 */
class Hunt13DbCheckpointTest extends TestCase
{
    public function test_r20_db_checkpoint_berhasil_di_sqlite(): void
    {
        $this->artisan('db:checkpoint')
            ->expectsOutputToContain('wal_checkpoint selesai')
            ->assertExitCode(0);
    }

    public function test_r20_db_checkpoint_menolak_bukan_sqlite(): void
    {
        config(['database.default' => 'mysql']);

        $this->artisan('db:checkpoint')
            ->expectsOutputToContain('hanya untuk SQLite')
            ->assertExitCode(1);
    }
}
