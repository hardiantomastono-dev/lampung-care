<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tabel cerita masyarakat (brief fitur Bab 4): daftar cerita nyata dari
// warga — perjuangan melewati jembatan, kondisi jalan, keterbatasan
// fasilitas pendidikan, dan dampak infrastruktur terhadap kehidupan.
// `published_at` NULL = draf, belum tampil di halaman publik; admin CRUD
// cerita dikerjakan di tahap fitur berikutnya, bukan di migrasi ini.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stories', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('author_name')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stories');
    }
};
