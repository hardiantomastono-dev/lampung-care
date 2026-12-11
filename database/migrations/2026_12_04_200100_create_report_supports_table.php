<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tabel dukungan aspirasi (brief fitur Bab 3) — anti-abuse tanpa login:
// - token_hash: SHA-256 dari token acak yang disimpan di cookie browser
//   (token MENTAH tidak pernah disimpan di database).
// - ip_hash: HMAC-SHA256 dari alamat IP (bukan IP mentah).
// - unique(report_id, token_hash): satu dukungan per laporan per browser.
// Hapus laporan -> dukungannya ikut terhapus (cascade), sehingga
// `demo:clear` otomatis menghapus dukungan pada laporan demo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_supports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64);
            $table->string('ip_hash', 64);
            $table->timestamps();

            $table->unique(['report_id', 'token_hash']);
            $table->index('ip_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_supports');
    }
};
