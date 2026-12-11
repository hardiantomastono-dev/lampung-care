<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** EnsureSuperAdmin: gerbang halaman Kelola Admin — HANYA Admin Utama
 * (is_super_admin) yang boleh membuat/menghapus akun admin lain dan mengubah peran. */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user('admin')?->isSuperAdmin()) {
            abort(403, 'Halaman Kelola Admin khusus Admin Utama.');
        }

        return $next($request);
    }
}
