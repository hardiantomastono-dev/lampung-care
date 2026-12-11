<?php

namespace App\Http\Middleware;

use App\Services\RealtimePublisher;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** CSP anti-XSS: aset hanya 'self' (font self-hosted), inline wajib nonce per-request
 * ($cspNonce), atribut style statis wajib hash di style-src-attr + 'unsafe-hashes'
 * (Chromium memblokir tanpa itu). frame-ancestors/object-src 'none'. */
class ContentSecurityPolicy
{
    /** Hash SHA-256 tiap nilai atribut style statis di Blade, dihitung dari nilai
     * persisnya. Nilai style diubah di Blade = hash wajib dihitung ulang di sini,
     * kalau tidak gayanya diblokir browser. */
    private const STYLE_HASHES = [
        // Animasi masuk auth (login-register.blade.php): --D:n; --S:m;.
        'sha256-zfRRyxkwVbr3oOd59AKrV7X3Mf94TVOMA+GHYEbPmsk=', // --D:0; --S:17;
        'sha256-1pJH6zlvGpKmZP2I6T6WO5znNqGV/qxmuznq/xv6OlA=', // --D:1; --S:18;
        'sha256-aaRP/K+/d4zys6BSYg3/moimAuSefkByo7bn8S7/FJY=', // --D:2; --S:19;
        'sha256-IpRIR+X8K9XXgnC3uCmjip1XWQCc3piAQJBLxQA9OA4=', // --D:3; --S:20;
        'sha256-aPWk5L9ssvIUXm9afNnIskZKxeYm1pwhX9gFqKc0YJM=', // --D:4; --S:21;
        'sha256-0YAT1xdbJnGMu7Ga0KiZSwCO+Kq+cSaGl4C3ZYMMgL0=', // --D:5; --S:22;
        'sha256-40aZ7oy+hkhqinB04q2ROLBiY6axvDOZwUt2n5UwESQ=', // --D:6; --S:23;
        'sha256-LvMCreEmWBdayLnUEpLgTOF2wKmpDQBbPNhurt8ZcKM=', // --D:17; --S:0;
        'sha256-VpOLEy94Xw70R0nOHUytNSPKf8PE44cKWxp2xH+5mB0=', // --D:18; --S:1;
        'sha256-Mpz02DiEq1XD7rEE8AIaYU+x9wzVFQ/VolwLQuYrj+U=', // --D:19; --S:2;
        'sha256-z3sbaJdlB/GshGN1ltghxqrBqV5viZxBdfAlSytqP/4=', // --D:20; --S:3;
        'sha256-V/mLGiTDZrDsrf8MG9TbgJsbCJB6pEGTyckXWjzfdJM=', // --D:21; --S:4;
        'sha256-468nwtDylgLytkTKP5nR/ZiXOUy8TLZ160MAQYfrFPY=', // --D:22; --S:5;
        'sha256-CFoWLHljD1L02xRnCa7pMNdLTbZGC1MEFvEQBA741M0=', // --D:23; --S:6;
        'sha256-7tMXlWktFD3lfS4AtbB1cvZ5DrlnpkQzoEHy1Q+q+rk=', // --D:24; --S:7;
        'sha256-Y9BwcIdPH7vPr5zp4PUQ5mGi6aEQfz0kczMAFuZZW/I=', // --D:25; --S:8;
        // Delay naik panel admin (--d:nms).
        'sha256-azvXrZ4pM4MX/f1cEKZm7dQ45kIChVLHqyqo7y+IcWA=', // --d:0ms
        'sha256-3LSt4sJYN3Mp0muhNaYKizG4ekssTAk5yWnOENienwg=', // --d:30ms (H10-R01, hunt putaran 10 — settings.blade.php:26)
        'sha256-jX6h8JoWT1Dj5mUqg4La7iW8HhzYYGLjqxeGUdNfOYU=', // --d:60ms
        'sha256-Yh3YaREMoBdHTp9gngh97wq6qqWTVtwmJhAoGSS8XTE=', // --d:80ms
        'sha256-vdOX/YJsDiDlyiE4fuKXw29sKuGmcyhbF9dnJLxIe78=', // --d:120ms
        'sha256-C1s0kN3lflAPSnCGFcXhKb7xbqfl7XP9Mlj7wys5FUI=', // --d:140ms
        'sha256-fDF/kRQUGKcZ2yZ5Su+VuRGgaRJf+He/K4skH8A56a0=', // --d:180ms
        'sha256-RLR2Dj8aQ3pRdsoF7PFgQtdhexXGp/hq/MLnXVK2rnY=', // --d:200ms
        // Margin / perataan / posisi.
        'sha256-q3nqK4VzeI/SowYCYQ/tCfo056B/JMutuSpzbJbHczk=', // margin:0
        'sha256-z7GBO/Jo6A0War4VpvSOdQdqEB9k8lUeS6mFqgyTzpE=', // margin:0 0 18px
        'sha256-rAT9sDfLC6xvvxqHg8Dp+/Hdm58WRS4NcEtLCSLiT98=', // margin:13px 0 0
        'sha256-6yzapV6fkFlL23ys5ScspuIzho9Jfg7H7zRqNl4/f9Y=', // margin-top:4px
        'sha256-Q6l/5JQ8gS4/hmb/iuI7UP6nV9T9k4kqc1rFNxUTXG0=', // margin-top:8px
        'sha256-Zti1kSKsBCDjPMPNndmmQ139hNWU3Xsx+XGt75Xz2ig=', // margin-top:24px (juga track-detail)
        'sha256-bhlYP9PC+nTq4+9IyAbpYYQrytd1cGWZmzUAyQVxM5A=', // margin-top:22px
        'sha256-7uP4UMn0lzlm+J1RYqmY7+9oGVF+O/z16924/Q7zptE=', // margin-top:20px
        'sha256-Duf2atnAuKYQJLP8weHjB4u7h1/rXqGctpxZ7QK2sds=', // margin-top:12px
        'sha256-V0f07imbc3tI9taP7Ad0+s2RrAxvU0inyvGMwix3JSU=', // margin-top:13px
        'sha256-kFAIUwypIt04FgLyVU63Lcmp2AQimPh/TdYjy04Flxs=', // text-align:center
        'sha256-EpjvfDj90ZvUvJt3+8SF++GwuDHL1dm6WC+HphuT1hQ=', // text-transform:uppercase
        'sha256-/3kWSXHts8LrwfemLzY9W0tOv5I4eLIhrf0pT8cU0WI=', // position:absolute
        // Keterangan foto + label dinas di detail laporan admin.
        'sha256-4EXlDnE5UaSZWvAPoJtSQBcO0fVYOLsCT9VecoqZeOE=', // font-size:11px;color:var(--lc-ink-3);margin-top:7px
        'sha256-FbNIcvvATpmciiEkvIfQlSDqHfkU8Kbij4jkrK4ElX0=', // color:#7a5c00
        // Tab Tersembunyi admin (R11-01, hunt putaran 11 — dari #54):
        'sha256-drFGhfNL+KJ9pRMCUKIPEKHQ4F9/U5O8PZWGvnhOAW0=', // margin:14px 0 0 (admin/reports/index.blade.php:30)
        'sha256-a4tj1WXEmGqOxBANAF3uzawGDJwaj6X3GnmrjTUzhuc=', // display:inline (admin/reports/index.blade.php:53)
        'sha256-S1RSUfGFxLKtYuA37vBnMjdYlug+ma2hgNI8TfKlfL8=', // margin-bottom:18px (admin/reports/show.blade.php:19)
        'sha256-vRBxCcS26oznWcMHTbL9oB4i4lTnVj/tQaoMyOjGQDA=', // display:inline;margin-left:8px (admin/reports/show.blade.php:21)
        // Banner "Lainnya menunggu instansi" di dasbor admin (S-08, ZIP #57):
        'sha256-1hHPTy5+b68aqSvNxgVesSkBG5vKswEJKu0FBp4k4a0=', // --d:40ms; border-left:4px solid #b45309; background:#fffbeb; margin-bottom:16px (admin/dashboard.blade.php)
        'sha256-qyl7Ksa8s7hyiBUGN6OPQVhP9PcEoDQWs4PD68iSF+Y=', // margin:0; color:#78350f (admin/dashboard.blade.php)
        'sha256-erkSD5lwCq47Jgql/U+dPSv7wu9F2LE+1KsVUPCp5Bs=', // color:#92400e; font-weight:700 (admin/dashboard.blade.php)
        // Pesan alasan lompat tahap di detail laporan admin (H10-R08, ZIP #57):
        'sha256-uhrz3+3M+Yf9vHxE9JjfRRMX89kJVluVZ4zVCFpJYL8=', // color:#b91c1c; font-weight:700 (admin/reports/show.blade.php)
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Nonce CSP per-request (32 karakter acak): dibagikan ke view sebagai
        // $cspNonce untuk <script>/<style> inline, dan disisipkan ke header CSP.
        $nonce = Str::random(32);
        $request->attributes->set('cspNonce', $nonce);
        view()->share('cspNonce', $nonce);

        $response = $next($request);

        self::pasangHeaderKeamanan($response, $request);

        return $response;
    }

    /** Pasang header keamanan (CSP + X-Content-Type-Options + Referrer-Policy +
     * Permissions-Policy + HSTS) ke satu respons — SATU sumber kebenaran. */
    public static function pasangHeaderKeamanan(Response $response, Request $request): void
    {
        $nonce = $request->attributes->get('cspNonce');

        if (! is_string($nonce) || $nonce === '') {
            $nonce = Str::random(32);
        }

        $styleHashes = implode(' ', self::STYLE_HASHES);

        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            // Style-src: nonce untuk blok <style> + 'unsafe-hashes' + hash.
            "style-src 'self' 'nonce-{$nonce}' 'unsafe-hashes' "
                .$styleHashes,
            // Style-src-attr EKSPLISIT: TANPA direktif ini Chromium mengabaikan
            // hash style-src untuk atribut style="..." dan memblokirnya diam-diam
            // (dot legenda + swatch tampil putih, 2026-12-06).
            "style-src-attr 'unsafe-hashes' ".$styleHashes,
            // Font-src HANYA 'self': font kini self-hosted di public/fonts/, tidak
            // ada lagi fonts.gstatic.com.
            "font-src 'self'",
            "img-src 'self' data: blob:",
            // ZIP #124: browser admin menyambung SSE ke Node real-time
            // (origin berbeda) — origin itu saja yang ditambah, dan
            // hanya bila real-time aktif (token terisi). Mati = persis
            // connect-src 'self' seperti sebelumnya.
            "connect-src 'self'".(($originRealtime = app(RealtimePublisher::class)->originPublik()) !== null ? ' '.$originRealtime : ''),
            "frame-ancestors 'none'",
            "form-action 'self'",
            "base-uri 'self'",
            "object-src 'none'",
        ]);

        $response->headers->set('Content-Security-Policy', $policy);

        // Header keamanan tambahan (satu middleware yang sama dengan CSP):
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // HSTS hanya aktif bila situs diakses lewat HTTPS (browser mengabaikan
        // header ini pada respons HTTP biasa); karena itu header ini hanya dikirim
        // bila request ini sudah HTTPS.
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }
}
