<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** EnsurePeran: gerbang server-side per kemampuan — dipasang di route admin sebagai
 * 'peran:<kemampuan>' (peta kemampuan → peran ada di User::KEMAMPUAN_PERAN, satu
 * sumber kebenaran yang juga dipakai view untuk menyembunyikan tombol/menu). */
class EnsurePeran
{
    public function handle(Request $request, Closure $next, string $kemampuan): Response
    {
        if (! $request->user('admin')?->boleh($kemampuan)) {
            abort(403, 'Peran Anda tidak memiliki akses ke halaman atau tindakan ini.');
        }

        return $next($request);
    }
}
