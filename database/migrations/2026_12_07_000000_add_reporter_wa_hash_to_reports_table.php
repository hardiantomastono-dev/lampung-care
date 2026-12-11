<?php

use App\Models\Report;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Enkripsi data pelapor (temuan keamanan 2026-12-07): nama dan
     * nomor WA pelapor selama ini tersimpan POLOS di database — bila
     * file database bocor, data pribadi pelapor langsung terbuka.
     *
     * - Kolom reporter_name + reporter_wa diubah ke TEXT: hasil
     *   enkripsi (ciphertext + IV + MAC, base64) LEBIH PANJANG dari
     *   255 karakter untuk nama yang panjang, jadi VARCHAR(255)
     *   tidak cukup. Di SQLite batas VARCHAR memang tidak
     *   ditegakkan, tapi skema harus jujur (dan aman bila suatu
     *   saat pindah ke MySQL yang memotong kelebihan panjang).
     * - Kolom baru reporter_wa_hash (HMAC-SHA256 dari WA
     *   ternormalisasi, kunci APP_KEY): pencarian / batas harian per
     *   WA TIDAK bisa memakai LIKE pada nilai terenkripsi (ciphertext
     *   acak tiap enkripsi), jadi pencariannya memakai kolom hash ini.
     * - BACKFILL: tiap baris lama dibaca mentah (query builder, tanpa
     *   cast model), nilainya dienkripsi bila masih polos, dan hash
     *   WA-nya diisi dari WA ternormalisasi. Baris yang nilainya
     *   SUDAH terenkripsi (migrasi pernah jalan sebagian) dikenali
     *   lewat percobaan dekripsi — tidak dienkripsi dua kali.
     * - APP_KEY pemakai stabil di .env; enkripsi memakai kunci itu.
     * - Ubah tipe kolom di SQLite: Laravel membangun ulang tabel
     *   (table rebuild, menyalin semua baris) — pola yang sama
     *   seperti migrasi 2026_12_04_184000 yang sudah terbukti jalan
     *   di proyek ini.
     */
    public function up(): void
    {
        // 1) Ubah dulu ke TEXT (rebuild tabel SQLite) — sebelum kolom
        //    hash ditambah, supaya rebuild tidak menyentuh kolom baru.
        Schema::table('reports', function (Blueprint $table) {
            $table->text('reporter_name')->nullable()->change();
            $table->text('reporter_wa')->nullable()->change();
        });

        // 2) Kolom hash pencari WA.
        Schema::table('reports', function (Blueprint $table) {
            $table->string('reporter_wa_hash', 64)->nullable()->index()->after('reporter_wa');
        });

        // 3) Enkripsi nilai lama + isi hash.
        $this->backfill();
    }

    public function down(): void
    {
        // Kembalikan data ke bentuk sebelum migrasi (polos) supaya
        // rollback benar-benar memulihkan keadaan lama — lalu kembalikan
        // tipe kolom dan hapus kolom hash. Baris yang gagal didekripsi
        // (mis. kunci berubah) dilewati apa adanya (best-effort,
        // jangan gagalkan rollback).
        DB::table('reports')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $update = [];

                foreach (['reporter_name', 'reporter_wa'] as $kolom) {
                    $nilai = $row->{$kolom};

                    if ($nilai === null || $nilai === '') {
                        continue;
                    }

                    try {
                        $update[$kolom] = Crypt::decryptString($nilai);
                    } catch (\Throwable) {
                        // Bukan ciphertext valid (sudah polos / kunci
                        // berubah) — biarkan apa adanya.
                    }
                }

                if ($update !== []) {
                    DB::table('reports')->where('id', $row->id)->update($update);
                }
            }
        });

        // ZIP #66: drop index dulu, lalu drop kolom, lalu kembalikan
        // tipe — ketiganya dalam Schema::table TERPISAH. Menggabung
        // change() + dropColumn() kolom ber-indeks dalam satu closure
        // membuat rebuild tabel SQLite gagal ("error in index
        // reports_reporter_wa_hash_index after drop column") saat
        // migrate:rollback (tes DatabaseMigrations). up() tidak
        // berubah; down() ini hanya jalan saat rollback.
        Schema::table('reports', function (Blueprint $table) {
            $table->dropIndex('reports_reporter_wa_hash_index');
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('reporter_wa_hash');
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->string('reporter_name')->nullable()->change();
            $table->string('reporter_wa')->nullable()->change();
        });
    }

    /**
     * Enkripsi nilai polos + isi hash WA untuk semua baris yang ada.
     * Dipakai sekali saat migrasi dipasang (user menjalankan
     * `php artisan migrate` sesudah extract ZIP).
     */
    private function backfill(): void
    {
        DB::table('reports')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $update = [];

                // Nama: enkripsi bila masih polos.
                $nama = $row->reporter_name;

                if ($nama !== null && $nama !== '') {
                    $update['reporter_name'] = $this->enkripsiBilaPolos($nama);
                }

                // WA: enkripsi bila masih polos + isi hash dari nilai
                // ASLI (didekripsi dulu bila sudah terenkripsi).
                $wa = $row->reporter_wa;

                if ($wa !== null && $wa !== '') {
                    [$polos, $terenkripsi] = $this->pisahkanWa($wa);
                    $update['reporter_wa'] = $terenkripsi;
                    $update['reporter_wa_hash'] = Report::hashWa($polos);
                }

                if ($update !== []) {
                    DB::table('reports')->where('id', $row->id)->update($update);
                }
            }
        });
    }

    /**
     * Kembalikan ciphertext bila nilai sudah terenkripsi; bila masih
     * polos, enkripsi dulu. Dekripsi yang gagal (DecryptException)
     * berarti nilai masih polos — itulah cara membedakannya.
     */
    private function enkripsiBilaPolos(string $nilai): string
    {
        try {
            Crypt::decryptString($nilai);

            return $nilai;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return Crypt::encryptString($nilai);
        }
    }

    /**
     * @return array{0: string, 1: string} [WA polos, WA terenkripsi]
     */
    private function pisahkanWa(string $wa): array
    {
        try {
            $polos = Crypt::decryptString($wa);

            return [$polos, $wa];
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return [$wa, Crypt::encryptString($wa)];
        }
    }
};
