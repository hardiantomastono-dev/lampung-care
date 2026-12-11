<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda tahan-rotasi pencabutan sesi admin (H12-M6 pilihan C
 * bagian (b), keputusan user 7 Des 2026).
 *
 * `password_changed_at` mencatat kapan terakhir kata sandi user
 * diganti — diisi otomatis oleh hook `saving` di App\Models\User
 * setiap kali kolom `password` berubah, jadi mencakup SEMUA jalur
 * (ganti kata sandi admin, reset OTP warga, daftar, seeder) tanpa
 * mengubah controller mana pun. EnsureAdmin menolak sesi admin yang
 * login sebelum waktu ini — bekerja di driver sesi apa pun, bukan
 * hanya 'database'.
 *
 * Nullable = kompatibel mundur: baris lama (null) berarti "belum
 * ada penanda" dan tetap diizinkan (EnsureAdmin hanya menolak bila
 * terisi DAN stempel login sesi lebih tua / tidak ada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_changed_at')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_changed_at');
        });
    }
};
