<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sembunyikan laporan SELESAI dari daftar admin (tombol X,
     * permintaan user 2026-12-06, "biar clean look"): laporan tetap
     * tersimpan di database dan tetap bisa dibuka lewat detail/URL,
     * hanya tidak tampil di daftar dasbor, /admin/laporan, dan
     * Laporan Hari Ini.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->boolean('is_hidden')->default(false)->after('is_demo');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('is_hidden');
        });
    }
};
