<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * H19-M2 (keputusan user 8 Des 18:03, ZIP #92): flag wajib-ganti
 * kata sandi PER USER. Admin baru yang dibuat Admin Utama lewat
 * Kelola Admin diberi must_change_password=true (kata sandi awalnya
 * diketahui pembuatnya) dan EnsureAdmin membatasinya ke halaman
 * Pengaturan sampai kata sandi diganti sendiri. Default false —
 * admin lama yang sudah ada TIDAK kena. Flag global lama
 * (Setting::adminMustChangePassword, kata sandi awal seeder) tetap
 * berlaku terpisah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('is_super_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
