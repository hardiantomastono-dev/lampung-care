<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Panel Jejak Agen AI (ZIP #121): jejak langkah analisis disimpan
     * saat analisis berjalan supaya admin bisa melihat tool apa saja
     * yang dijalankan (klasifikasi, kelengkapan, urgensi,
     * rekomendasi, perbaikan Gemini bila ada), hasil tiap langkah,
     * dan alasan tiap kesimpulan dalam bahasa manusia.
     *
     * - ai_trace: JSON {versi, mode, langkah: [{tool, judul, hasil,
     *   alasan}]} — hanya ditulis AiAgentService lewat
     *   tulisKolomInternal (tidak masuk $fillable). Isinya TIDAK
     *   memuat kunci Gemini, prompt mentah, atau data pelapor
     *   (nama/WA tidak pernah masuk jejak).
     * - Laporan lama (dianalisis sebelum migrasi ini) ai_trace-nya
     *   null — kotak admin menampilkan jujur "jejak tidak tersedia
     *   untuk analisis lama", tidak mengarang jejak.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->json('ai_trace')->nullable()->after('ai_completeness');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('ai_trace');
        });
    }
};
