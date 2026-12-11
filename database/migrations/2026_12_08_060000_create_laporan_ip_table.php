<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batas laporan per IP: hari kalender → JENDELA GESER 24 JAM
 * (keputusan user 8 Des 2026, ZIP #71).
 *
 * Tabel lama `laporan_harian_ip` (H12-M4) hanya menyimpan agregat
 * per (IP, tanggal) — dari agregat itu jendela geser TIDAK BISA
 * dihitung (butuh stempel waktu tiap kiriman). Tabel baru
 * `laporan_ip` mencatat SATU BARIS per kiriman (ip_hash +
 * created_at); batas dihitung sebagai jumlah baris dalam 24 jam
 * terakhir (`created_at >= now()->subDay()`).
 *
 * Efek migrasi (jujur): riwayat kuota per IP MULAI DARI NOL
 * sesudah install — hitungan agregat lama tidak bisa diubah
 * menjadi stempel waktu per kiriman (datanya memang tidak ada),
 * jadi IP yang sudah mengirim 20 laporan hari ini bisa mengirim
 * lagi sampai 20 dalam 24 jam pertama sesudah migrasi. Batas per
 * WA TIDAK terpengaruh: ia menghitung dari `reports.created_at`
 * (sudah berstempel waktu sejak awal), jadi riwayatnya utuh.
 *
 * ip_hash = HMAC-SHA256 IP (kunci APP_KEY), bukan IP mentah — sama
 * seperti tabel lama dan ip_hash dukungan. Baris hanya ditulis DI
 * DALAM ImmediateTransaction simpan laporan; rollback ikut
 * membatalkannya, jadi kiriman gagal tidak menghabiskan kuota.
 * Baris lebih tua dari 24 jam tidak pernah dibaca lagi — dibersihkan
 * harian oleh `audit-log:prune` (lihat PruneAuditLogs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laporan_ip', function (Blueprint $table) {
            $table->id();
            $table->string('ip_hash', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['ip_hash', 'created_at']);
        });

        Schema::dropIfExists('laporan_harian_ip');
    }

    public function down(): void
    {
        Schema::dropIfExists('laporan_ip');

        Schema::create('laporan_harian_ip', function (Blueprint $table) {
            $table->id();
            $table->string('ip_hash', 64);
            $table->date('tanggal');
            $table->unsignedInteger('jumlah')->default(0);
            $table->timestamps();

            $table->unique(['ip_hash', 'tanggal']);
        });
    }
};
