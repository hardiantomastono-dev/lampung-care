<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghitung batas laporan harian per IP (H12-M4).
 *
 * Menggantikan penghitung berbasis RateLimiter untuk batas ini.
 * RateLimiter::hit() hanya bisa dipanggil SESUDAH commit (ZIP #66:
 * hit di dalam ImmediateTransaction = 500 "cannot start a
 * transaction within a transaction" bila cache-nya database),
 * sehingga N kiriman bersamaan dari satu IP sama-sama membaca
 * penghitung yang belum mencakup kiriman lain yang masih in-flight
 * dan sama-sama lolos — batas 20/hari/IP bisa terlampaui sampai 9
 * (bukan "1" seperti klaim komentar lama: pelampauan = jumlah
 * kiriman bersamaan − 1, dibatasi throttle route 10/jam menjadi
 * maks. 9).
 *
 * Tabel ini ditulis DI DALAM ImmediateTransaction yang sama dengan
 * simpan laporan (ReportController::simpanLaporanBaru): naikkan
 * counter + baca hitungan dari baris ini, terserialisasi penuh oleh
 * BEGIN IMMEDIATE. Rollback transaksi (mis. batas per WA tercapai)
 * ikut membatalkan kenaikan counter, jadi kiriman gagal TIDAK
 * menghabiskan kuota — sama seperti perilaku S-07 sebelumnya.
 *
 * ip_hash = HMAC-SHA256 IP (kunci APP_KEY), bukan IP mentah — sama
 * seperti ip_hash dukungan. Satu baris per (IP, tanggal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laporan_harian_ip', function (Blueprint $table) {
            $table->id();
            $table->string('ip_hash', 64);
            $table->date('tanggal');
            $table->unsignedInteger('jumlah')->default(0);
            $table->timestamps();

            $table->unique(['ip_hash', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laporan_harian_ip');
    }
};
