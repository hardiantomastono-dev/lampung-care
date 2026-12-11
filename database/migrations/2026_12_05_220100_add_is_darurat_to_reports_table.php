<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flag Laporan Darurat (Tugas 4): sumber kebenaran penanda darurat.
     * Bila true, controller juga menyimpan urgency='tinggi' supaya
     * statistik "mendesak", pin merah, dan urgencyLabel() yang sudah
     * ada langsung bekerja. Index untuk sorting/filter darurat di atas.
     */
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table): void {
            $table->boolean('is_darurat')->default(false)->after('urgency');
            $table->index('is_darurat');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table): void {
            $table->dropIndex(['is_darurat']);
            $table->dropColumn('is_darurat');
        });
    }
};
