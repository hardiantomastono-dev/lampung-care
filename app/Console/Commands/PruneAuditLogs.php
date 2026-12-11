<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Retensi jejak audit: hapus entri admin_audit_logs yang lebih tua dari --days hari
 * (bawaan 90 hari). */
class PruneAuditLogs extends Command
{
    protected $signature = 'audit-log:prune {--days=90 : Hapus entri audit yang lebih tua dari jumlah hari ini}';

    protected $description = 'Hapus entri jejak audit admin yang lebih tua dari 90 hari (bawaan).';

    public function handle(): int
    {
        $days = (int) $this->option('days');

        if ($days < 1) {
            $this->error('Opsi --days harus minimal 1.');

            return self::FAILURE;
        }

        // Hunt 25 B-r9: aksi surat dikecualikan dari prune — penanda
        // cetak ulang/pernah dibuka dihitung dari baris audit ini dan
        // tidak boleh kedaluwarsa diam-diam sesudah 90 hari.
        // Hunt 26 A-r03/B-r8: pengecualian itu tidak boleh membuat
        // baris surat tumbuh tanpa batas (audit buka ditulis tiap
        // GET) — duplikat surat dideduplikasi, penanda
        // pertama/terakhir tetap awet.
        // Hunt 27 A-S1/B-r7: deduplikasi HANYA untuk baris surat yang
        // lebih tua dari jendela retensi (--days). Di dalam jendela
        // semua baris buka/cetak dipertahankan seperti audit lain —
        // siapa membuka/mencetak surat minggu ini tidak boleh hilang
        // dari jejak audit oleh prune harian.
        $deletedSuratDuplikat = $this->deduplikasiAuditSurat($days);

        $deleted = AdminAuditLog::where('created_at', '<', now()->subDays($days))
            ->whereNotIn('aksi', ['buka_surat_pengantar', 'cetak_surat_pengantar'])
            ->delete();

        // Baris kiriman per IP (laporan_ip) hanya dipakai untuk jendela 24 jam
        // terakhir — baris lebih tua dari 24 jam tidak pernah dibaca lagi (query
        // selalu created_at >= now()->subDay()).
        $prunedIp = 0;

        try {
            if (Schema::hasTable('laporan_ip')) {
                $prunedIp = DB::table('laporan_ip')
                    ->where('created_at', '<', now()->subDay())
                    ->delete();
            }
        } catch (\Throwable) {
            // Tabel belum ada / DB belum siap — prune audit tetap jalan.
        }

        // Baris kode 6 digit yang sudah kedaluwarsa atau hangus (used_at
        // terisi) tidak pernah dibaca lagi — tanpa prune, hash bcrypt kode
        // yang sudah mati menetap selamanya. Hunt 22 r05: bukan hanya kode
        // masuk, kode verifikasi email + OTP reset kata sandi juga.
        $prunedKode = [];

        foreach (['login_verification_codes', 'email_verification_codes', 'password_reset_otps'] as $tabelKode) {
            $prunedKode[$tabelKode] = 0;

            try {
                if (Schema::hasTable($tabelKode)) {
                    $prunedKode[$tabelKode] = DB::table($tabelKode)
                        ->where(function ($query) {
                            $query->where('expires_at', '<', now())
                                ->orWhereNotNull('used_at');
                        })
                        ->delete();
                }
            } catch (\Throwable) {
                // Tabel belum ada / DB belum siap — prune audit tetap jalan.
            }
        }

        $this->info("Berhasil menghapus {$deleted} entri audit yang lebih tua dari {$days} hari, {$deletedSuratDuplikat} baris audit surat duplikat yang lebih tua dari {$days} hari (di dalam jendela retensi semua baris surat dipertahankan; sesudahnya buka pertama + cetak pertama/terakhir per laporan dipertahankan sebagai penanda), {$prunedIp} baris kiriman IP yang sudah lewat 24 jam, {$prunedKode['login_verification_codes']} kode masuk, {$prunedKode['email_verification_codes']} kode verifikasi email, dan {$prunedKode['password_reset_otps']} OTP reset kata sandi yang sudah kedaluwarsa/hangus.");

        return self::SUCCESS;
    }

    /** Hunt 26 A-r03/B-r8 + Hunt 27 A-S1/A-r04/B-r7: deduplikasi
     * baris audit surat yang LEBIH TUA dari jendela retensi
     * (--days hari). Baris surat di dalam jendela tidak disentuh
     * sama sekali. Per (aksi, kode lacak dari detail) di antara
     * baris tua: buka_surat_pengantar simpan baris pertama saja,
     * cetak_surat_pengantar simpan cetak pertama + cetak terakhir
     * — penanda pernah dibuka/dicetak (exists atas detail berisi
     * kode) tetap bekerja sesudah jendela, pertumbuhan tabel
     * terikat maks. 3 baris tua per laporan + baris muda yang akan
     * ikut terdedup saat menua. Baris surat yang detailnya tidak
     * memuat kode lacak TIDAK dihapus (fail-safe).
     *
     * Dua lintasan lazyById: lintasan pertama hanya menyimpan
     * id pertama/terakhir per grup (bukan semua id — A-r04),
     * lintasan kedua menghapus per potongan 500 baris tua yang
     * bukan pertama/terakhir grupnya. Mengembalikan jumlah baris
     * duplikat tua yang terhapus. */
    private function deduplikasiAuditSurat(int $days): int
    {
        $batas = now()->subDays($days);
        $querySuratTua = fn () => AdminAuditLog::whereIn('aksi', ['buka_surat_pengantar', 'cetak_surat_pengantar'])
            ->where('created_at', '<', $batas)
            ->select(['id', 'aksi', 'detail']);

        // Lintasan 1: pertama/terakhir per grup saja.
        $pertamaTerakhir = [];

        foreach ($querySuratTua()->lazyById(500, 'id') as $baris) {
            if (! preg_match('/\bLC-[A-Z0-9]{8}\b/i', (string) $baris->detail, $cocok)) {
                continue;
            }

            $kunci = $baris->aksi.'|'.strtoupper($cocok[0]);
            // lazyById urut id naik: kemunculan pertama grup = baris
            // pertama, tiap kemunculan berikutnya memperbarui terakhir.
            $pertamaTerakhir[$kunci] ??= ['pertama' => $baris->id, 'terakhir' => $baris->id];
            $pertamaTerakhir[$kunci]['terakhir'] = $baris->id;
        }

        if ($pertamaTerakhir === []) {
            return 0;
        }

        // Lintasan 2: hapus per potongan; id yang dihapus selalu
        // sudah dilewati kursor lazyById (id naik), jadi penghapusan
        // di tengah lintasan tidak menggeser baris berikutnya.
        $terhapus = 0;
        $potonganHapus = [];

        foreach ($querySuratTua()->lazyById(500, 'id') as $baris) {
            if (! preg_match('/\bLC-[A-Z0-9]{8}\b/i', (string) $baris->detail, $cocok)) {
                continue;
            }

            $kunci = $baris->aksi.'|'.strtoupper($cocok[0]);
            $isi = $pertamaTerakhir[$kunci] ?? null;

            if ($isi === null) {
                continue;
            }

            $pertahankan = str_starts_with($kunci, 'cetak_surat_pengantar|')
                ? [$isi['pertama'], $isi['terakhir']]
                : [$isi['pertama']];

            if (in_array($baris->id, $pertahankan, true)) {
                continue;
            }

            $potonganHapus[] = $baris->id;

            if (count($potonganHapus) >= 500) {
                $terhapus += AdminAuditLog::whereIn('id', $potonganHapus)->delete();
                $potonganHapus = [];
            }
        }

        if ($potonganHapus !== []) {
            $terhapus += AdminAuditLog::whereIn('id', $potonganHapus)->delete();
        }

        return $terhapus;
    }
}
