<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// B9 (2026-12-06): kode lacak = RAHASIA (hanya pelapor yang tahu).
// Halaman detail publik /permasalahan/{kode} membocorkan kode lacak
// lewat URL — diganti pengenal publik `public_id` (16 karakter acak,
// case-sensitive) yang tidak ada hubungannya dengan kode lacak.
// Kolom ditambah nullable dulu supaya baris lama tidak gagal, lalu
// di-backfill satu per satu (Str::random(16) + cek unik), dan semua
// baris baru diisi otomatis oleh Report::boot() (creating). Kolom
// dibiarkan nullable di skema karena perubahan ke NOT NULL butuh
// doctrine/dbal yang tidak terpasang; nilai NULL tidak pernah terjadi
// untuk baris yang dibuat lewat model (boot menjamin terisi).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('public_id', 16)->unique()->nullable()->after('tracking_code');
        });

        // Backfill semua baris yang sudah ada: satu public_id unik
        // per baris (cek ke tabel supaya tidak bentrok dengan yang
        // sudah dibuat di iterasi sebelumnya).
        $ids = DB::table('reports')->whereNull('public_id')->pluck('id');

        foreach ($ids as $id) {
            do {
                $publicId = Str::random(16);
            } while (DB::table('reports')->where('public_id', $publicId)->exists());

            DB::table('reports')->where('id', $id)->update(['public_id' => $publicId]);
        }
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn('public_id');
        });
    }
};
