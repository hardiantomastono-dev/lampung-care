<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hunt 24 A-S1/B-S1: backfill sekali jalan — laporan lama milik akun demo
 * juri yang belum bertanda is_demo (sebelum Hunt 22 M9) ditandai
 * is_demo=true, supaya flag laporan, label DATA DEMO di view, dan semua
 * cek lama langsung konsisten dengan definisi demo efektif
 * (Report::isDemoEfektif()/scopeDemoEfektif()).
 *
 * Idempoten: hanya menyentuh baris is_demo=false milik user is_demo=true;
 * menjalankannya lagi tidak mengubah apa pun. Aman SQLite + MySQL: satu
 * UPDATE ber-subquery IN (tanpa sintaks khas satu driver). Tabel/kolom
 * yang belum ada (instalasi sangat lama) dilewati diam-diam.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reports') || ! Schema::hasTable('users')
            || ! Schema::hasColumn('reports', 'is_demo')
            || ! Schema::hasColumn('reports', 'user_id')
            || ! Schema::hasColumn('users', 'is_demo')) {
            return;
        }

        DB::table('reports')
            ->where('is_demo', false)
            ->whereIn('user_id', function ($query) {
                $query->select('id')->from('users')->where('is_demo', true);
            })
            ->update(['is_demo' => true]);
    }

    public function down(): void
    {
        // Sengaja no-op: baris hasil backfill tidak bisa dibedakan dari
        // laporan demo yang memang bertanda sejak dibuat, jadi rollback
        // tidak boleh mengosongkan is_demo siapa pun. Definisi demo
        // efektif di kode tetap memperlakukan laporan akun demo sebagai
        // demo walau flag-nya kosong.
    }
};
