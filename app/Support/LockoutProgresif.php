<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/** Lockout progresif per (email, IP), satu sumber kebenaran untuk login warga +
 * admin: 15 gagal/1 jam = kunci 15/30/60 menit, eskalasi berlaku 24 jam. */
class LockoutProgresif
{
    /** Maks. percobaan gagal sebelum lockout dikenakan. */
    public const MAKS_PERCOBAAN = 15;

    /** Maks. percobaan gagal GLOBAL per email (lintas IP) sebelum lockout. Lapis
     * TAMBAHAN di atas kunci per-(email, IP) di atas: penyerang dengan rotasi IP
     * mendapat 15 tebakan/jam/IP. */
    public const MAKS_PERCOBAAN_GLOBAL = 30;

    /** Jendela hitung percobaan gagal (detik): 1 jam. */
    public const JENDELA_DETIK = 3600;

    /** Durasi lockout progresif (detik): penguncian ke-1/2/3+ = 15/30/60 menit. */
    public const DURASI_DETIK = [900, 1800, 3600];

    /** Penghitung eskalasi lockout berlaku 24 jam. */
    public const MASA_HITUNG_DETIK = 86400;

    /** Kenakan lockout progresif pada satu kunci percobaan: durasi naik 15 -> 30 ->
     * 60 menit tiap penguncian ulang dalam 24 jam, lalu penghitung percobaan
     * dibersihkan supaya jendela hitung mulai dari nol lagi. */
    public static function kenakan(string $kunciTerkunci, string $kunciHitung, string $kunciPercobaan): void
    {
        $berapaKali = RateLimiter::attempts($kunciHitung) + 1;
        RateLimiter::hit($kunciHitung, self::MASA_HITUNG_DETIK);
        RateLimiter::hit($kunciTerkunci, self::durasi($berapaKali));
        RateLimiter::clear($kunciPercobaan);
    }

    /** Durasi lockout untuk penguncian ke-$berapaKali (1-based). */
    public static function durasi(int $berapaKali): int
    {
        return self::DURASI_DETIK[min($berapaKali - 1, count(self::DURASI_DETIK) - 1)];
    }
}
