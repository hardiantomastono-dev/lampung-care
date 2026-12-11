<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZIP #106 (keputusan user 9 Des 2026): penanda akun DEMO juri
 * pada users. Akun warga dengan is_demo=true melewati langkah
 * kode verifikasi email saat masuk (AuthController::login) —
 * juri tidak punya akses inbox akun demo. Warga umum tetap
 * wajib kode; admin masuk tanpa kode sama sekali.
 *
 * is_demo SENGAJA tidak ada di $fillable User: hanya
 * DemoUserSeeder (assignment langsung, dijalankan manual) yang
 * boleh menyetelnya — tidak pernah dari form publik.
 * Bawaan false untuk semua akun yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('is_super_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
