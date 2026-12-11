<?php

namespace App\Services;

use App\Models\Report;
use App\Models\ReportSupport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/** Dukungan aspirasi terikat akun (unik per laporan+akun); cookie token hanya
 * menghormati dukungan lama era tamu. Token + IP hanya disimpan sebagai HMAC-SHA256
 * berkunci APP_KEY, tidak pernah mentah. */
class SupportService
{
    public const COOKIE_NAME = 'lc_support';

    /** Batas dukungan GLOBAL per IP per hari: satu IP (hash) boleh mendukung
     * MAKSIMAL 20 laporan berbeda dalam JENDELA GESER 24 JAM. Berlaku untuk
     * jalur tanpa akun; dukungan terikat akun dihitung per akun (Hunt 22
     * M10 — jaringan bersama tidak menghabiskan jatah akun lain). */
    public const DUKUNGAN_HARIAN_PER_IP = 20;

    /** Batas dukungan per akun per jendela geser 24 jam (M10). */
    public const DUKUNGAN_HARIAN_PER_AKUN = 20;

    /** Token acak baru untuk browser yang belum punya. */
    public function newToken(): string
    {
        return Str::random(64);
    }

    /** Ambil token dari cookie request; null bila tidak ada / format salah. */
    public function tokenFromRequest(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE_NAME);

        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{64}$/', $token)) {
            return null;
        }

        return $token;
    }

    /** Hash yang disimpan di kolom token_hash — HMAC-SHA256 dengan APP_KEY sebagai
     * kunci, sama seperti hashIp(). SHA-256 polos sebelumnya bisa dihitung ulang
     * siapa pun dari token curian; HMAC butuh APP_KEY. */
    public function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }

    /** Hash IP untuk kolom ip_hash (HMAC dengan APP_KEY, bukan IP mentah). */
    public function hashIp(Request $request): string
    {
        return hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
    }

    /** Apakah akun ini sudah mendukung laporan tersebut? Bila ada akun
     * masuk, HANYA baris milik akun itu yang menahan (Hunt 23 B-r3):
     * baris era tamu (user_id null) dengan token cookie browser bersama
     * tidak lagi mengunci akun lain yang masuk sesudahnya. Cookie era
     * tamu hanya dihormati pada jalur tanpa akun. */
    public function alreadySupported(Report $report, Request $request, ?int $userId = null): bool
    {
        if ($userId !== null) {
            return $report->supports()->where('user_id', $userId)->exists();
        }

        $token = $this->tokenFromRequest($request);

        if ($token === null) {
            return false;
        }

        return $report->supports()
            ->whereNull('user_id')
            ->where('token_hash', $this->hashToken($token))
            ->exists();
    }

    /** Apakah batas dukungan GLOBAL (semua laporan) sudah tercapai?
     * Dihitung dalam JENDELA GESER 24 JAM, BUKAN hari kalender. Bila ada
     * akun masuk, yang dihitung dukungan AKUN itu (M10); tanpa akun, yang
     * dihitung dukungan dari IP (hash) ini. */
    public function melewatiBatasGlobalHarian(string $ipHash, ?int $userId = null): bool
    {
        if ($userId !== null) {
            return ReportSupport::where('user_id', $userId)
                ->where('created_at', '>=', now()->subDay())
                ->count() >= self::DUKUNGAN_HARIAN_PER_AKUN;
        }

        return ReportSupport::where('ip_hash', $ipHash)
            ->where('created_at', '>=', now()->subDay())
            ->count() >= self::DUKUNGAN_HARIAN_PER_IP;
    }

    /** Cookie token dukungan: HttpOnly, SameSite=Lax, 1 tahun. Isinya token acak;
     * database hanya menyimpan HMAC-nya. */
    public function supportCookie(string $token): \Symfony\Component\HttpFoundation\Cookie
    {
        // Argumen Cookie::make: (nama, nilai, menit, path, domain,
        // secure, httpOnly, raw, sameSite).
        return Cookie::make(
            self::COOKIE_NAME,
            $token,
            60 * 24 * 365, // menit: 1 tahun
            null, null, (bool) config('session.secure'), true, false, 'lax'
        );
    }
}
