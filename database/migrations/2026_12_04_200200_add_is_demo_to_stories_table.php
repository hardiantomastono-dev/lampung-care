<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Flag demo untuk cerita masyarakat (brief fitur Bab 4): cerita demo
// terpisah dari cerita asli dan dihapus `demo:clear` bersama laporan demo.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
