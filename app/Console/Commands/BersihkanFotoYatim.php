<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\PhotoStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Hapus foto yatim di disk privat foto/{reports,stories,avatars} + public/{reports,stories} yang tidak dirujuk
 * photo_path. Aman: --dry-run hanya melaporkan, placeholder.jpg tidak pernah
 * dihapus, file <1 jam dilewati (mungkin belum commit). */
class BersihkanFotoYatim extends Command
{
    protected $signature = 'foto:bersihkan-yatim
        {--dry-run : Hanya laporkan file yatim yang akan dihapus — TANPA menghapus apa pun.}';

    protected $description = 'Hapus file foto yatim di disk privat foto/reports + foto/stories + foto/avatars + storage/app/public/reports + storage/app/public/stories yang tidak dirujuk laporan/cerita/akun mana pun.';

    public function handle(): int
    {
        $kering = (bool) $this->option('dry-run');

        // Kumpulkan semua path yang MASIH dirujuk (null/kosong/
        // sentinel diabaikan — sentinel bukan file per laporan).
        // Hunt 30 B-r07: normalisasi sama seperti pembaca path
        // (trim spasi tepi, backslash, pemisah ganda, awalan '/',
        // segmen './') — dulu hanya ltrim('/') sehingga rujukan
        // ber-spasi awal dianggap yatim dan file yang masih dirujuk
        // terhapus permanen.
        $dirujuk = collect()
            ->merge(Report::query()->pluck('photo_path'))
            ->merge(Story::query()->pluck('photo_path'))
            // Hunt 21 r01: foto profil staf dirujuk users.photo_path.
            ->merge(User::query()->pluck('photo_path'))
            ->filter(fn ($p) => is_string($p))
            ->map(fn ($p) => PhotoStorage::normalisasiPathFoto((string) $p))
            // Hunt 31 A-r01/B-r05: sentinel hanya path kanonis —
            // rujukan ke placeholder.jpg di subfolder adalah file
            // biasa yang masih dirujuk, bukan sentinel bersama.
            ->filter(fn ($p) => $p !== '' && ! PhotoStorage::pathPlaceholderSentinel($p))
            ->unique()
            ->flip()
            ->all();

        $dihapus = 0;
        $dilewati = 0;
        $muda = 0;
        $gagalHapus = 0;
        $metadataGagal = 0;

        // H14-r02: ambang jeda tenggang — file yang terakhir diubah
        // kurang dari 1 jam lalu belum boleh dianggap yatim.
        $ambangMuda = now()->subHour()->timestamp;

        // H20-r06 + Hunt 29 A-r02: foto laporan + cerita kini di disk
        // privat 'foto' — folder reports + stories di KEDUA disk
        // dipindai (privat = rumah baru, public = sisa lama), plus
        // avatars privat.
        foreach ([['foto', 'reports'], ['foto', 'stories'], ['foto', 'avatars'], ['public', 'reports'], ['public', 'stories']] as [$namaDisk, $folder]) {
            $disk = Storage::disk($namaDisk);
            // Hunt 30 A-r06: pindai REKURSIF — yatim di subfolder dulu
            // tidak pernah dibersihkan.
            $semua = $disk->allFiles($folder);

            foreach ($semua as $path) {
                // Sentinel kanonis tidak pernah dihapus — file dipakai
                // bersama semua laporan tanpa foto. Hunt 31
                // A-r01/B-r05: placeholder.jpg di subfolder adalah
                // file biasa dan ikut dibersihkan bila yatim.
                if (PhotoStorage::pathPlaceholderSentinel($path)) {
                    continue;
                }

                if (isset($dirujuk[$path])) {
                    continue;
                }

                // File muda (< 1 jam) dilewati — mungkin foto laporan yang sedang
                // dibuat (file sudah ditulis, transaksi DB belum commit).
                // Hunt 30 B-r07: metadata gagal dibaca (false/exception)
                // = LEWATI + laporkan, jangan menghapus — dulu file muda
                // yang metadatanya gagal ikut terhapus melewati jeda
                // tenggang 1 jam.
                try {
                    $diubah = $disk->lastModified($path);
                } catch (\Throwable $e) {
                    $diubah = false;
                }

                if ($diubah === false) {
                    $metadataGagal++;
                    $this->warn("DILEWATI {$path} — waktu ubah berkas tidak terbaca, tidak dihapus demi keamanan jeda tenggang.");

                    continue;
                }

                if ($diubah > $ambangMuda) {
                    $muda++;

                    continue;
                }

                $dilewati++;

                if ($kering) {
                    $this->line("YATIM (dry-run): {$path}");

                    continue;
                }

                if ($disk->delete($path)) {
                    $dihapus++;
                    $this->line("Dihapus: {$path}");
                } else {
                    $gagalHapus++;
                    $this->warn("GAGAL menghapus {$path} — periksa izin/storage manual.");
                }
            }
        }

        if ($kering) {
            $this->info("Dry-run selesai: {$dilewati} file yatim AKAN dihapus (tidak ada yang dihapus). {$muda} file baru (< 1 jam) dilewati karena jeda tenggang (H14-r02). {$metadataGagal} file dilewati karena waktu ubahnya tidak terbaca. Jalankan tanpa --dry-run untuk menghapus.");

            return self::SUCCESS;
        }

        $this->info("Selesai: {$dihapus} file yatim dihapus dari {$dilewati} yang ditemukan. {$muda} file baru (< 1 jam) dilewati karena jeda tenggang (H14-r02). {$metadataGagal} file dilewati karena waktu ubahnya tidak terbaca.");

        // Hunt 30 B-r07 + Hunt 31 B-r05: exit non-nol bila ada
        // kegagalan hapus ATAU metadata gagal dibaca — cron/
        // monitoring tidak boleh melihat sukses padahal file yang
        // sama dilewati/gagal berulang selamanya. (--dry-run tetap
        // sukses: ia hanya melaporkan, tidak menjanjikan bersih.)
        if ($gagalHapus > 0 || $metadataGagal > 0) {
            if ($gagalHapus > 0) {
                $this->warn("{$gagalHapus} file yatim GAGAL dihapus — periksa izin/storage manual.");
            }
            if ($metadataGagal > 0) {
                $this->warn("{$metadataGagal} file dilewati karena waktu ubahnya tidak terbaca — periksa izin/storage manual.");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
