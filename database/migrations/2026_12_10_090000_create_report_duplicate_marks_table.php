<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deteksi laporan ganda (ZIP #122): tanda laporan mirip yang
     * ditemukan agen saat analisis (kecamatan/desa + kategori +
     * kemiripan isi teks), untuk diputuskan admin secara
     * human-in-the-loop.
     *
     * - Satu baris = satu pasangan (report_id = laporan yang
     *   dianalisis, duplicate_report_id = laporan miripnya).
     * - status: 'ditandai' (menunggu keputusan admin),
     *   'diabaikan' (admin memutuskan bukan duplikat — tidak
     *   ditandai ulang pada analisis berikutnya), 'digabungkan'
     *   (admin memutuskan laporan yang sama — tercatat saja,
     *   kedua laporan TIDAK dihapus dan statusnya TIDAK diubah
     *   otomatis).
     * - alasan: bahasa manusia (lokasi/kategori/kata kunci sama),
     *   tanpa data pelapor (nama/WA tidak pernah masuk).
     * - decided_by/decided_at: siapa admin yang memutuskan + kapan
     *   (null selama masih 'ditandai'); FK nullOnDelete supaya
     *   menghapus akun admin tidak menghapus catatan keputusan.
     */
    public function up(): void
    {
        Schema::create('report_duplicate_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained('reports')->cascadeOnDelete();
            $table->foreignId('duplicate_report_id')->constrained('reports')->cascadeOnDelete();
            $table->string('status', 20)->default('ditandai');
            $table->decimal('skor', 5, 4)->nullable();
            $table->text('alasan')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['report_id', 'duplicate_report_id']);
            $table->index(['duplicate_report_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_duplicate_marks');
    }
};
