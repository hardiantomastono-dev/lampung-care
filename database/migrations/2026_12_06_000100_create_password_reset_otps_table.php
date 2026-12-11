<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OTP reset kata sandi (bug A3, 2026-12-06): alur lama satu-form
 * (email + WA saja cukup mengambil alih akun) diganti alur dua
 * langkah dengan kode OTP 6 digit.
 *
 * - otp_hash menyimpan HASH bcrypt OTP — OTP polos TIDAK PERNAH
 *   disimpan di database (atau di log, kecuali lewat LogOtpSender
 *   yang memang ditujukan sebagai kanal pengiriman).
 * - expires_at: OTP berlaku 10 menit (config/otp.php).
 * - attempts: tiap tebakan salah +1; mencapai 5 → OTP hangus.
 * - used_at: OTP sekali pakai — langsung ditandai saat dipakai.
 * - OTP lama yang belum dipakai untuk email yang sama dihapus saat
 *   OTP baru dibuat (hanya satu OTP aktif per email).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_otps', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
            $table->string('otp_hash');
            $table->dateTime('expires_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_otps');
    }
};
