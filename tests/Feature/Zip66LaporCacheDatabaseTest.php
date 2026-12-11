<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Regresi ZIP #66 — POST /lapor 500 "cannot start a transaction
 * within a transaction" di laptop (log 2026-12-07 19:25).
 *
 * Akar penyebab: simpanLaporanBaru() memanggil RateLimiter::hit()
 * DI DALAM callback ImmediateTransaction (BEGIN IMMEDIATE mentah
 * PDO, tidak dicatat Laravel). Dengan cache store database
 * (CACHE_STORE=database di laptop), hit itu memanggil
 * DB::transaction() lewat DatabaseStore::incrementOrDecrement dan
 * SQLite menolak BEGIN kedua.
 *
 * Dua titik buta yang menyembunyikan bug ini dari tes lama:
 *  1. phpunit.xml menyetel CACHE_STORE=array — ArrayStore tidak
 *     memakai transaksi DB, jadi hit di dalam callback tidak pernah
 *     meledak di tes.
 *  2. Tes lama memakai RefreshDatabase — transaksi luarnya aktif,
 *     sehingga ImmediateTransaction melewati BEGIN mentah dan
 *     menjalankan callback langsung (tanpa transaksi PDO aktif).
 *
 * Kelas ini mereproduksi kondisi PRODUKSI: DatabaseMigrations
 * (tanpa transaksi luar) + cache store database. Tes ini HARUS
 * gagal pada kode pra-perbaikan (500) dan lolos sesudahnya.
 * Satu metode tes saja — DatabaseMigrations tidak mengisolasi data
 * antar-tes (tidak ada rollback per tes seperti RefreshDatabase).
 */
class Zip66LaporCacheDatabaseTest extends TestCase
{
    use DatabaseMigrations, MakesReports;

    protected function setUp(): void
    {
        parent::setUp();

        // Kondisi produksi: cache database, bukan array. Disetel
        // sebelum ada pemakaian cache apa pun, dan store 'array'
        // yang mungkin sudah ter-resolve dibuang supaya pemakaian
        // berikutnya benar-benar memakai store database.
        config(['cache.default' => 'database']);
        Cache::purge('array');

        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_post_lapor_berhasil_dengan_cache_database_tanpa_transaksi_luar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->post('/lapor', $this->validPayload());

        $response->assertStatus(302);
        $response->assertRedirectContains('/lapor/berhasil'); // ZIP #95: halaman sukses terpisah

        $report = \App\Models\Report::first();
        $this->assertNotNull($report);
        $response->assertSessionHas('laporan_berhasil', fn ($data) => (array_values($data)[0]['tracking_code'] ?? null) === $report->tracking_code);

        // Analisis AI jalan sesudah commit (Mode Aturan tanpa kunci).
        $this->assertSame('menunggu_admin', $report->status);

        // ZIP #71: hit batas per IP (S-07) kini tercatat sebagai
        // baris kiriman di tabel laporan_ip — BUKAN counter agregat
        // (H12-M4) maupun RateLimiter lagi (hit pasca-commit
        // dihapus). IP klien tes 127.0.0.1.
        $jumlah = DB::table('laporan_ip')
            ->where('ip_hash', hash_hmac('sha256', '127.0.0.1', (string) config('app.key')))
            ->where('created_at', '>=', now()->subDay())
            ->count();
        $this->assertSame(1, (int) $jumlah);
    }
}
