<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Peran admin (ZIP #94, disetujui user 8 Des 18:58 opsi 1 — peran
 * membatasi akses beneran, bukan sekadar label): kolom `peran`
 * membedakan staf dasbor — 'admin' (operasional penuh), 'moderator'
 * (periksa laporan/cerita), 'petugas_lapangan' (tindak lanjut
 * laporan diteruskan), 'pengamat' (read-only). Kolom `role` lama
 * TIDAK diubah: semua staf tetap role='admin' (gerbang EnsureAdmin
 * + Kelola Admin tidak berubah) dan warga tetap role='warga'.
 * Admin Utama tetap ditandai is_super_admin dan selalu akses penuh
 * apa pun nilai perannya (User::boleh()).
 *
 * Nullable tanpa default database: warga tidak punya peran staf
 * (null), dan baris staf lama di-backfill 'admin' di bawah supaya
 * admin yang sudah ada tidak kehilangan akses apa pun sesudah
 * migrasi. Staf baru selalu diisi eksplisit lewat Kelola Admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('peran', 32)->nullable()->after('role');
        });

        // Backfill: admin lama = peran 'admin' (akses operasional
        // penuh seperti sebelum ZIP #94). Warga dibiarkan null.
        DB::table('users')
            ->where('role', 'admin')
            ->update(['peran' => 'admin']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('peran');
        });
    }
};
