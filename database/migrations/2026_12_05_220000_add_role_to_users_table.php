<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Peran pengguna untuk auth publik (Tugas 1): 'warga' default,
     * 'admin' hanya lewat seeder / jalur tepercaya. Kolom ini TIDAK
     * boleh diisi dari input form mana pun (bukan $fillable User).
     * Kolom whatsapp menyimpan nomor WA warga (opsional, dari form
     * daftar) — dipakai untuk notifikasi; tampil publik hanya tersamar.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('warga')->after('password');
            $table->string('whatsapp', 20)->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['role', 'whatsapp']);
        });
    }
};
