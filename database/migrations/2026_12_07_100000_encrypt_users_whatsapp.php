<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Enkripsi nomor WA warga (H10-02, 2026-12-07): kolom
     * users.whatsapp selama ini tersimpan POLOS di database — bila
     * file database bocor, semua nomor WA anggota terbuka, padahal
     * WA pelapor sudah dienkripsi (#52). Ancaman yang sama persis.
     *
     * - Kolom whatsapp diubah ke TEXT: hasil enkripsi (ciphertext
     *   + IV + MAC, base64) LEBIH PANJANG dari 20 karakter, jadi
     *   VARCHAR(20) tidak cukup. Di SQLite batas VARCHAR memang
     *   tidak ditegakkan, tapi skema harus jujur (dan aman bila
     *   suatu saat pindah ke MySQL yang memotong kelebihan panjang).
     * - BACKFILL: tiap baris lama dibaca mentah (query builder,
     *   tanpa cast model), nilainya dienkripsi bila masih polos.
     *   Baris yang nilainya SUDAH terenkripsi (migrasi pernah jalan
     *   sebagian) dikenali lewat percobaan dekripsi — tidak
     *   dienkripsi dua kali (ANTI-enkripsi-ganda, pola #52).
     * - TIDAK ADA query SQL atas users.whatsapp di kode (hanya
     *   perbandingan in-memory di AuthController via
     *   Report::normalisasiWa), jadi enkripsi tidak merusak
     *   pencarian apa pun.
     * - Ubah tipe kolom di SQLite: Laravel membangun ulang tabel
     *   (table rebuild, menyalin semua baris) — pola yang sama
     *   seperti migrasi #52 yang sudah terbukti jalan di proyek ini.
     *
     * WAJIB: jalankan `php artisan migrate` sesudah extract ZIP
     * berikutnya — tanpa migrasi ini, cast 'encrypted' di User
     * menulis ciphertext ke kolom VARCHAR(20) (terpotong di MySQL)
     * dan data lama tetap polos.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('whatsapp')->nullable()->change();
        });

        $this->backfill();
    }

    public function down(): void
    {
        // Kembalikan data ke bentuk sebelum migrasi (polos) supaya
        // rollback benar-benar memulihkan keadaan lama — lalu
        // kembalikan tipe kolom. Baris yang gagal didekripsi (mis.
        // kunci berubah) dilewati apa adanya (best-effort, jangan
        // gagalkan rollback).
        DB::table('users')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $nilai = $row->whatsapp;

                if ($nilai === null || $nilai === '') {
                    continue;
                }

                try {
                    DB::table('users')->where('id', $row->id)->update([
                        'whatsapp' => Crypt::decryptString($nilai),
                    ]);
                } catch (\Throwable) {
                    // Bukan ciphertext valid (sudah polos / kunci
                    // berubah) — biarkan apa adanya.
                }
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('whatsapp', 20)->nullable()->change();
        });
    }

    /**
     * Enkripsi nilai polos untuk semua baris yang ada. Dipakai sekali
     * saat migrasi dipasang (user menjalankan `php artisan migrate`
     * sesudah extract ZIP).
     */
    private function backfill(): void
    {
        DB::table('users')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $wa = $row->whatsapp;

                if ($wa === null || $wa === '') {
                    continue;
                }

                // Sudah terenkripsi → jangan enkripsi 2x.
                try {
                    Crypt::decryptString($wa);

                    continue;
                } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                    DB::table('users')->where('id', $row->id)->update([
                        'whatsapp' => Crypt::encryptString($wa),
                    ]);
                }
            }
        });
    }
};
