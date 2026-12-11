<?php

namespace App\Console\Commands;

use App\Services\PhotoStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Pindahkan foto laporan + cerita lama dari disk public ke disk privat
 * supaya URL lama /storage/... mati (Hunt 29 A-r01/B-r01). */
class PindahFotoPrivat extends Command
{
    protected $signature = 'foto:pindah-privat';

    protected $description = 'Pindahkan foto laporan + cerita lama dari storage publik ke disk privat (URL /storage lama dicabut).';

    public function handle(PhotoStorage $photoStorage): int
    {
        $hasil = $photoStorage->pindahkanSemuaFotoKePrivat();

        if ($hasil['gagal'] === 0) {
            Storage::disk('foto')->put(
                PhotoStorage::PENANDA_MIGRASI_PRIVAT,
                now()->toIso8601String()
            );
        }

        // Hunt 30 B-S2: berkas tercatat yang hilang di kedua disk
        // dilaporkan terpisah — bukan kegagalan dan tidak menahan
        // penanda (tidak ada URL publik yang perlu dimatikan).
        $hilang = $hasil['hilang'] ?? 0;
        $this->info("Selesai: {$hasil['dipindah']} foto laporan/cerita dipindah ke disk privat, {$hasil['gagal']} gagal, {$hilang} berkas tercatat tidak ditemukan di kedua disk (dilewati, bukan kegagalan).");

        if ($hasil['gagal'] > 0) {
            $this->warn('Ada foto yang gagal dipindah — periksa izin storage dan log peringatan path tak-aman, lalu jalankan lagi perintah ini.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
