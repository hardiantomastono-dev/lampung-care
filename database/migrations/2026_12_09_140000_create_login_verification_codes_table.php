<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kode verifikasi MASUK 6 digit (ZIP #104, keputusan user 9 Des
 * 2026 opsi 1): seluruh website wajib masuk/daftar dulu, dan masuk
 * wajib langkah kode yang dikirim ke email sesudah kata sandi benar.
 *
 * Tabel TERPISAH dari email_verification_codes (registrasi) dan
 * password_reset_otps SENGAJA: kode masuk tidak boleh bisa dipakai
 * untuk mengaktifkan akun / reset kata sandi, dan sebaliknya —
 * pemisahan di level tabel membuat pemakaian silang mustahil.
 * Hanya HASH kode yang disimpan; berlaku 10 menit; maks. 5 tebakan
 * salah; sekali pakai; satu kode aktif per email (UNIQUE).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_verification_codes', function (Blueprint $table) {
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
        Schema::dropIfExists('login_verification_codes');
    }
};
