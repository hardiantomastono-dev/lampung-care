<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak audit aksi admin sensitif (A39): ganti kata sandi admin, ubah
 * pengaturan aksen/glass, dan aksi cerita (buat/ubah/hapus/terbit/tarik).
 * Hanya created_at — jejak audit tidak boleh diubah sesudah ditulis,
 * jadi tidak ada updated_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            // Admin pelaku; bila akun admin dihapus, jejak tetap ada
            // dengan admin_id null (nullOnDelete).
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('aksi');
            $table->text('detail')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
    }
};
