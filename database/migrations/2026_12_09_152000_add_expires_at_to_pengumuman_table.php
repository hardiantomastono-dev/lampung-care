<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hunt 21 r10: pengumuman boleh punya tanggal kedaluwarsa.
 * expires_at NULL = tampil terus sampai dimatikan manual
 * (perilaku lama); terisi + lewat = tidak lagi tampil di beranda
 * walau is_active masih true (status admin: Kedaluwarsa).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengumuman', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('pengumuman', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
