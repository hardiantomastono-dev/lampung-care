<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hunt 21 r12: dukungan diikat ke AKUN, bukan hanya browser.
     *
     * Sebelumnya satu dukungan per laporan per browser (cookie
     * token) + batas IP — akun yang sama di dua browser bisa
     * mendukung dua kali, dan dua akun di browser bersama saling
     * memblokir. Sejak ZIP #104 dukungan selalu dari akun yang
     * masuk, jadi user_id disimpan dan unik per (laporan, akun).
     *
     * Data lama: baris dukungan era cookie user_id-nya NULL.
     * Unique (report_id, user_id) tidak menghalangi banyak baris
     * NULL (SQLite maupun MySQL memperlakukan NULL sebagai
     * berbeda), dan SupportController tetap menghormati cookie
     * lama itu (baris NULL yang cocok dengan cookie = sudah
     * mendukung, tidak dibuatkan duplikat).
     *
     * Akun terhapus -> user_id NULL (nullOnDelete): dukungan
     * tetap terhitung, kembali diperlakukan seperti baris lama.
     */
    public function up(): void
    {
        Schema::table('report_supports', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['report_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('report_supports', function (Blueprint $table) {
            $table->dropUnique(['report_id', 'user_id']);
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
