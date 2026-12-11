<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ZIP #89 (permintaan user 8 Des 16:40): penanda Admin Utama
 * (super admin) — hanya Admin Utama yang boleh membuka halaman
 * Kelola Admin (membuat/menghapus akun admin lain).
 *
 * Backfill: admin yang sudah ada paling awal (id terkecil,
 * role='admin') menjadi Admin Utama — pada instalasi yang sudah
 * berjalan itu akun pemilik (Ihsan Sanjaya). Admin yang dibuat
 * lewat Kelola Admin selalu is_super_admin=false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_super_admin')->default(false)->after('role');
        });

        $utamaId = DB::table('users')
            ->where('role', 'admin')
            ->orderBy('id')
            ->value('id');

        if ($utamaId !== null) {
            DB::table('users')
                ->where('id', $utamaId)
                ->update(['is_super_admin' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_super_admin');
        });
    }
};
