<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jadikan kolom pelapor nullable (integrasi brief Bab 8): nama dan WA
     * pelapor OPSIONAL — laporan anonim harus bisa tersimpan, bukan 500.
     *
     * Laravel 11+ menangani ->change() di SQLite secara native (tanpa
     * doctrine/dbal, yang memang tidak terpasang di proyek ini). Di
     * MySQL/MariaDB, ->change() butuh doctrine/dbal — bila deploy ke
     * MySQL tanpa dbal, ganti isi up()/down() dengan ALTER TABLE mentah.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('reporter_name')->nullable()->change();
            $table->string('reporter_wa')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('reporter_name')->nullable(false)->change();
            $table->string('reporter_wa')->nullable(false)->change();
        });
    }
};
