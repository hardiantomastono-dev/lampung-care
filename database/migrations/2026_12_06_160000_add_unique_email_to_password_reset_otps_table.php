<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ZIP #35 / B1-OTP: satu OTP aktif per email DIJAMIN DATABASE.
 *
 * Transaksi hapus-lalu-buat di AuthController::requestOtp() saja
 * tidak cukup: lockForUpdate() adalah no-op di SQLite, jadi dua
 * permintaan bersamaan bisa sama-sama menghapus (0 baris) lalu
 * sama-sama insert — meninggalkan DUA OTP aktif. Unique index
 * pada email menutup celah itu di level database: insert kedua
 * menabrak constraint dan ditangkap controller dengan anggun
 * (balas sukses seperti biasa, OTP pemenang yang dikirim).
 *
 * Catatan SQLite: grammar Laravel TIDAK mendukung partial index
 * (unique hanya untuk baris used_at NULL), jadi keunikannya per
 * email PENUH — controller WAJIB menghapus SEMUA baris lama untuk
 * email itu (termasuk yang sudah dipakai; OTP terpakai sudah mati
 * dan tidak diperlukan lagi) sebelum membuat yang baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Bersihkan dulu baris ganda per email yang mungkin sudah
        // ada di database lama (OTP terpakai yang tertinggal +
        // OTP aktif) — sisakan baris TERBARU tiap email supaya
        // unique index bisa dibuat tanpa gagal.
        DB::statement('DELETE FROM password_reset_otps WHERE id NOT IN (SELECT MAX(id) FROM password_reset_otps GROUP BY email)');

        Schema::table('password_reset_otps', function (Blueprint $table) {
            // Index biasa dari migrasi pembuat tabel diganti unique.
            $table->dropIndex(['email']);
            $table->unique('email');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_otps', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->index('email');
        });
    }
};
