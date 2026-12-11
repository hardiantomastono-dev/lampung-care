<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWASP #14 (ZIP #34, Kelompok D): riwayat status laporan kini mencatat
 * SIAPA yang mengubahnya (admin_id) dan dari IP mana (ip_address).
 * Keduanya nullable: entri lama (sebelum migrasi ini) dan entri yang
 * dibuat sistem — mis. "Laporan diterima" saat warga mengirim laporan —
 * tidak punya admin pelaku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_status_histories', function (Blueprint $table) {
            // Admin pelaku; bila akun admin dihapus, jejak tetap ada
            // dengan admin_id null (nullOnDelete) — sama seperti
            // admin_audit_logs.
            $table->foreignId('admin_id')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable()->after('admin_id');
        });
    }

    public function down(): void
    {
        Schema::table('report_status_histories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_id');
            $table->dropColumn('ip_address');
        });
    }
};
