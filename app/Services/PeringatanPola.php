<?php

namespace App\Services;

use App\Models\Category;
use App\Models\District;
use App\Models\Report;
use App\Models\Setting;
use App\Models\Village;
use Carbon\Carbon;

/**
 * ZIP #123: peringatan pola di dashboard admin.
 *
 * Bila kategori + wilayah (kecamatan, dan desa bila laporan
 * menyebut desa) yang sama muncul berulang dalam rentang waktu
 * pendek, dashboard menampilkan peringatan bahasa manusia +
 * tautan daftar laporan terkait. Dihitung langsung dari data
 * laporan yang ada — tanpa tabel/kolom baru (tanpa migrasi).
 *
 * Batasan yang disengaja:
 * - Hanya dihitung untuk peran kelola laporan (penegakan di
 *   AdminController::dashboard); publik tidak pernah melihatnya.
 * - Laporan contoh (DATA DEMO), laporan ditolak, dan laporan
 *   tersembunyi TIDAK dihitung, supaya demo tidak tercampur
 *   dengan laporan asli dan peringatan tidak menyesatkan.
 * - Murni peringatan: tidak mengubah status laporan apa pun,
 *   tidak menolak/meneruskan otomatis — keputusan tetap admin.
 * - Tanpa data pribadi pelapor: yang keluar hanya kategori,
 *   wilayah, jumlah, dan tanggal laporan terakhir.
 *
 * Ambang konservatif bawaan: minimal 3 laporan dalam 7 hari.
 * Bisa diatur Admin lewat Pengaturan (tabel settings yang sudah
 * ada); nilai tersimpan yang tidak sah jatuh ke bawaan.
 */
class PeringatanPola
{
    public const AMBANG_KEY = 'peringatan_pola_ambang';

    public const HARI_KEY = 'peringatan_pola_hari';

    public const AMBANG_BAWAAN = 3;

    public const HARI_BAWAAN = 7;

    public const AMBANG_MIN = 2;

    public const AMBANG_MAKS = 20;

    public const HARI_MIN = 1;

    public const HARI_MAKS = 90;

    /** Paling banyak pola yang ditampilkan di dashboard. */
    public const MAKS_TAMPIL = 5;

    /** Ambang jumlah laporan aktif (tersimpan, atau bawaan). */
    public static function ambang(): int
    {
        return self::bacaAngka(self::AMBANG_KEY, self::AMBANG_BAWAAN, self::AMBANG_MIN, self::AMBANG_MAKS);
    }

    /** Rentang hari aktif (tersimpan, atau bawaan). */
    public static function hari(): int
    {
        return self::bacaAngka(self::HARI_KEY, self::HARI_BAWAAN, self::HARI_MIN, self::HARI_MAKS);
    }

    private static function bacaAngka(string $kunci, int $bawaan, int $min, int $maks): int
    {
        $nilai = Setting::get($kunci);

        if (! is_string($nilai) || ! preg_match('/^\d+$/', trim($nilai))) {
            return $bawaan;
        }

        return max($min, min($maks, (int) trim($nilai)));
    }

    /**
     * Pola yang melewati ambang saat ini, terbanyak dulu.
     *
     * @return array{ambang: int, hari: int, pola: array<int, array{
     *     category_id: int, district_id: int, village_id: ?int,
     *     kategori: string, kecamatan: string, desa: ?string,
     *     jumlah: int, terakhir: Carbon}>, ada_lainnya: bool}
     */
    public static function deteksi(?Carbon $sekarang = null): array
    {
        $ambang = self::ambang();
        $hari = self::hari();
        $sejak = ($sekarang ?? now())->copy()->subDays($hari);

        // Satu query agregat: kelompok kategori+kecamatan+desa
        // dalam rentang, demo/ditolak/tersembunyi dikecualikan.
        // Ambil MAKS_TAMPIL+1 untuk tahu jujur bila ada pola lain
        // yang tidak ditampilkan.
        $kelompok = Report::query()
            ->bukanDemoEfektif()
            ->where('is_hidden', false)
            ->where('status', '!=', Report::STATUS_TOLAK)
            ->whereNotNull('category_id')
            ->whereNotNull('district_id')
            ->where('created_at', '>=', $sejak)
            ->selectRaw('category_id, district_id, village_id, COUNT(*) as jumlah, MAX(created_at) as terakhir')
            ->groupBy('category_id', 'district_id', 'village_id')
            ->havingRaw('COUNT(*) >= ?', [$ambang])
            ->orderByDesc('jumlah')
            ->orderByDesc('terakhir')
            ->limit(self::MAKS_TAMPIL + 1)
            ->get();

        $adaLainnya = $kelompok->count() > self::MAKS_TAMPIL;
        $kelompok = $kelompok->take(self::MAKS_TAMPIL);

        $kategori = Category::whereIn('id', $kelompok->pluck('category_id'))->pluck('name', 'id');
        $kecamatan = District::whereIn('id', $kelompok->pluck('district_id'))->pluck('name', 'id');
        $desa = Village::whereIn('id', $kelompok->pluck('village_id')->filter())->pluck('name', 'id');

        $pola = $kelompok->map(fn ($baris) => [
            'category_id' => (int) $baris->category_id,
            'district_id' => (int) $baris->district_id,
            'village_id' => $baris->village_id !== null ? (int) $baris->village_id : null,
            'kategori' => $kategori[$baris->category_id] ?? '—',
            'kecamatan' => $kecamatan[$baris->district_id] ?? '—',
            'desa' => $baris->village_id !== null ? ($desa[$baris->village_id] ?? null) : null,
            'jumlah' => (int) $baris->jumlah,
            'terakhir' => Carbon::parse($baris->terakhir),
        ])->all();

        return [
            'ambang' => $ambang,
            'hari' => $hari,
            'pola' => $pola,
            'ada_lainnya' => $adaLainnya,
        ];
    }
}
