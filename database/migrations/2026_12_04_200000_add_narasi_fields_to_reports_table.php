<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Kolom narasi untuk halaman Detail Permasalahan (brief fitur Bab 2):
// kronologi, dampak terhadap masyarakat, dan aspirasi masyarakat.
// Semuanya nullable — laporan lama / laporan baru dari form publik tetap
// valid tanpa kolom ini; admin yang mengisinya lewat dasbor admin.
// Catatan: kolom `urgency` (urgensi) SUDAH ada sejak migrasi awal
// (2026_12_04_170005, nullable) dan SUDAH dipakai seeder demo, jadi
// tidak dibuat migrasi baru untuk urgensi — hanya dinormalisasi ke
// 'sedang' di kode bila null.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->text('kronologi')->nullable()->after('description');
            $table->text('dampak')->nullable()->after('kronologi');
            $table->text('aspirasi')->nullable()->after('dampak');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['kronologi', 'dampak', 'aspirasi']);
        });
    }
};
