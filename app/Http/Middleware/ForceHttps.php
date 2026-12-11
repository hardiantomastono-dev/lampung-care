<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Paksa HTTPS di produksi (301, path + query dipertahankan) supaya HSTS benar-benar
 * sampai ke pengunjung. Di balik proxy, IP proxy wajib masuk trusted proxies, kalau
 * tidak redirect berputar tanpa henti. */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && ! $request->isSecure()) {
            $httpsUrl = preg_replace('#^http://#i', 'https://', $request->fullUrl());

            return redirect()->away($httpsUrl, 301);
        }

        return $next($request);
    }
}
