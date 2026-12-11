<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nomor darurat tambahan yang dikelola admin dari dashboard (ZIP #129). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nomor_darurat', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('nomor', 32);
            $table->string('keterangan')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nomor_darurat');
    }
};
