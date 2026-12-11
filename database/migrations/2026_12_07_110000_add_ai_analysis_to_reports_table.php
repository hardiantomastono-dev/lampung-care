<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fondasi data Agen AI Tahap 2 (Langkah 1, 2026-12-07):
     * kolom hasil analisis di tabel reports. Kolom-kolom ini HANYA
     * ditulis oleh lapisan analisis AI lewat jalur tepercaya
     * (Report::tulisKolomInternal / assignment langsung) — TIDAK
     * masuk $fillable Report (lihat app/Models/Report.php).
     *
     * - ai_category_id: saran kategori dari ReportClassifier
     *   (TIDAK PERNAH menimpa category_id pilihan warga).
     * - ai_urgency: saran urgensi dari UrgencyAssessor
     *   ('rendah' | 'sedang' | 'tinggi'); admin yang memutuskan
     *   urgensi final.
     * - ai_completeness: hasil CompletenessChecker sebagai JSON
     *   (checklist + daftar yang kurang).
     * - ai_mode: 'aturan' (tools deterministik) atau 'gemini'
     *   (bila kunci terpasang dan Gemini dipakai).
     * - ai_analyzed_at: kapan analisis terakhir dijalankan.
     *
     * ai_recommendation dan institution_id TIDAK ditambah di sini —
     * keduanya SUDAH ada di tabel reports sejak awal.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->foreignId('ai_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('ai_urgency')->nullable();
            $table->json('ai_completeness')->nullable();
            $table->string('ai_mode')->nullable();
            $table->timestamp('ai_analyzed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropForeign(['ai_category_id']);
            $table->dropColumn(['ai_category_id', 'ai_urgency', 'ai_completeness', 'ai_mode', 'ai_analyzed_at']);
        });
    }
};
