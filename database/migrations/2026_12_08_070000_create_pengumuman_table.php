<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengumuman di beranda (ZIP #76, pilihan user batch-3 no 2).
 *
 * Admin memasang pengumuman dari /admin/pengumuman; yang aktif
 * (is_active = true) tampil di beranda, maks. 5 terbaru.
 * is_active default true supaya pengumuman baru langsung tampil
 * bila admin mencentang "Aktif" (centang default di form).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengumuman', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengumuman');
    }
};
