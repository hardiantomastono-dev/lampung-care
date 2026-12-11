<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * H19-M3 (ZIP #91): snapshot nama/email admin pelaku di
 * admin_audit_logs + report_status_histories. FK admin_id
 * keduanya nullOnDelete — menghapus akun admin lewat Kelola
 * Admin sebelumnya menganonimkan seluruh jejak audit + riwayat
 * statusnya ("Admin terhapus" tanpa nama). Snapshot diisi saat
 * baris ditulis (AdminAuditLog::catat + event creating
 * ReportStatusHistory), di-backfill di sini untuk baris lama
 * yang adminnya masih ada, dan di-backfill ulang di
 * destroyAdmin sebelum akun dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_audit_logs', function (Blueprint $table) {
            $table->string('admin_name')->nullable()->after('admin_id');
            $table->string('admin_email')->nullable()->after('admin_name');
        });

        Schema::table('report_status_histories', function (Blueprint $table) {
            $table->string('admin_name')->nullable()->after('admin_id');
            $table->string('admin_email')->nullable()->after('admin_name');
        });

        // Backfill baris lama dari akun yang masih ada.
        foreach (['admin_audit_logs', 'report_status_histories'] as $tabel) {
            DB::statement(
                "UPDATE {$tabel} SET ".
                'admin_name = (SELECT name FROM users WHERE users.id = '.$tabel.'.admin_id), '.
                'admin_email = (SELECT email FROM users WHERE users.id = '.$tabel.'.admin_id) '.
                'WHERE admin_id IS NOT NULL'
            );
        }
    }

    public function down(): void
    {
        Schema::table('admin_audit_logs', function (Blueprint $table) {
            $table->dropColumn(['admin_name', 'admin_email']);
        });

        Schema::table('report_status_histories', function (Blueprint $table) {
            $table->dropColumn(['admin_name', 'admin_email']);
        });
    }
};
