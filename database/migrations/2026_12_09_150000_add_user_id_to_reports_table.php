<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hunt 21 M7: ikat laporan ke akun pengirimnya.
     *
     * Sejak ZIP #104 seluruh website wajib masuk berkode email,
     * tetapi laporan tidak menyimpan siapa pengirimnya — Riwayat
     * Saya tetap menuntut kode lacak + WA untuk semua orang dan
     * panel Masuk menjanjikan riwayat akun yang tidak ada.
     * Kolom user_id (nullable) menyimpan akun yang sedang masuk
     * saat laporan dikirim:
     * - laporan lama (era tamu / sebelum migrasi ini) user_id-nya
     *   NULL dan tetap dibuka lewat verifikasi kode lacak + WA;
     * - laporan baru tampil di Riwayat Saya pemilik akun tanpa
     *   kode + WA (bukti kepemilikan = sesi masuk + user_id yang
     *   ditulis server saat kirim, BUKAN nomor WA akun — WA akun
     *   tidak pernah diverifikasi, lihat K-1 di RiwayatController);
     * - akun terhapus -> user_id menjadi NULL (nullOnDelete),
     *   laporan tidak ikut terhapus dan kembali ke jalur kode+WA.
     *
     * user_id SENGAJA tidak masuk $fillable Report — hanya ditulis
     * ReportController::store() lewat assignment langsung dari
     * sesi masuk, tidak pernah dari input form.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
