<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kode verifikasi email registrasi 6 digit (ZIP #84, keputusan user
 * 8 Des 2026 — menggantikan tautan verifikasi bertanda-tangan).
 *
 * Tabel TERPISAH dari password_reset_otps SENGAJA: kode verifikasi
 * registrasi TIDAK BOLEH bisa dipakai untuk reset kata sandi, dan
 * sebaliknya — pemisahan di level tabel (bukan kolom tujuan) membuat
 * pemakaian silang mustahil di query mana pun.
 *
 * - code_hash menyimpan HASH bcrypt kode — kode polos TIDAK PERNAH
 *   disimpan di database (atau di log).
 * - expires_at: kode berlaku 10 menit (config/otp.php).
 * - attempts: tiap tebakan salah +1; mencapai 5 → kode hangus.
 * - used_at: kode sekali pakai — langsung ditandai saat dipakai.
 * - Satu kode aktif per email dijamin UNIQUE INDEX pada email;
 *   controller menghapus SEMUA kode lama untuk email itu sebelum
 *   membuat yang baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_verification_codes', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('code_hash');
            $table->dateTime('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_codes');
    }
};
