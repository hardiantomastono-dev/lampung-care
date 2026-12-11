<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghitung versi analisis AI (H14-M1, ZIP #70).
 *
 * `ai_version` naik 1 setiap kali AiAgentService::analyze() berhasil
 * menulis hasil analisis. Dipakai sebagai optimistic concurrency
 * yang TAHAN terhadap perubahan dalam detik yang sama — pengganti
 * perbandingan stempel `ai_analyzed_at`/`updated_at` yang buta
 * sedetik (SQLite tanpa mikrodetik: dua stempel 800 ms apart dalam
 * detik yang sama menghasilkan toDateTimeString() yang identik,
 * sehingga dua analyze() bersamaan sama-sama menang — terbukti
 * 10/10 ronde di Hunt 14). Perbandingan stempel dipertahankan
 * sebagai jaring kedua (menangkap edit admin), tapi versi adalah
 * penentu utama untuk balapan antar-analisis.
 *
 * Default 0 = belum pernah dianalisis. Kolom internal (bukan
 * $fillable Report) — hanya lapisan analisis AI yang menulisnya
 * lewat tulisKolomInternal().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->unsignedInteger('ai_version')->default(0)->after('ai_analyzed_at');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('ai_version');
        });
    }
};
