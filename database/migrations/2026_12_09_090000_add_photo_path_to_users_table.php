<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto profil admin (ZIP #101, laporan user 9 Des: "ko gada foto
 * admin utamanya"): kolom `photo_path` nullable di users — path
 * relatif file foto profil di disk privat 'foto' folder avatars/
 * (diisi PhotoStorage::storeCleanProfilePhoto sesudah validasi isi
 * + encode ulang GD, sama ketatnya dengan foto laporan). Null =
 * belum ada foto, tampilan memakai placeholder inisial. Kolom ini
 * SENGAJA tidak masuk $fillable User — hanya ditulis assignment
 * langsung dari AdminController::updateProfilePhoto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->after('peran');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};
