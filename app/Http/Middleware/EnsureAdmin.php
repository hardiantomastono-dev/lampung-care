<?php

namespace App\Http\Middleware;

use App\Support\GerbangMasuk;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** EnsureAdmin: gerbang grup admin/*. Hanya user dengan role='admin' yang boleh
 * lewat: user login lain (warga yang sudah masuk berkode) ditolak 403 tegas — login
 * berkode tidak memberi hak dashboard. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user('admin')?->isAdmin()) {
            // ZIP #104: 403 tegas — warga yang sudah masuk berkode
            // tetap tidak punya hak dashboard.
            abort(403, 'Anda tidak memiliki akses ke Dashboard Admin.');
        }

        // Wajib-ganti kata sandi PER-USER. Hanya akun yang flag per-user-nya
        // menyala yang dibatasi ke Pengaturan.
        if ((bool) $request->user('admin')->must_change_password
            && ! $request->routeIs('admin.settings', 'admin.settings.password')) {
            // Hunt 22 r14: tujuan awal tidak hilang — halaman GET yang
            // dituju disimpan sebagai intended (tersaring daftar putih)
            // untuk sesudah kata sandi diganti.
            if ($request->isMethod('GET')) {
                GerbangMasuk::simpanIntended($request, $request->fullUrl());
            } else {
                // Hunt 24 B-r4: kiriman POST/PUT/DELETE admin yang
                // tertolak must_change menyimpan intended halaman
                // form-nya (pola simpanIntendedForm di WajibMasuk).
                GerbangMasuk::simpanIntendedFormAdmin($request);
            }

            return redirect()
                ->route('admin.settings')
                ->with('error', 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');
        }

        // Hunt 23 B-r2(b): selama staf must_change aktif di
        // Pengaturan/ganti kata sandi, umur intended disegarkan —
        // duduk >30 menit di Pengaturan sebelum mengganti kata
        // sandi tidak membuat tujuan awalnya basi.
        if ((bool) $request->user('admin')->must_change_password
            && $request->routeIs('admin.settings', 'admin.settings.password')) {
            GerbangMasuk::segarkanUmurIntended($request);
        }

        // Tolak sesi admin yang dibuat sebelum kata sandi terakhir diganti
        // (password_changed_at) — sesi curian lama mati sesudah ganti kata sandi.
        // Sesi tanpa penanda login nyata tidak ditolak di sini.
        $admin = $request->user('admin');

        if ($admin->password_changed_at !== null && $request->hasSession()) {
            $loginPada = $request->session()->get('admin_login_at');
            $loginPada = is_numeric($loginPada) ? (int) $loginPada : null;
            $diubahPada = $admin->password_changed_at instanceof \DateTimeInterface
                ? $admin->password_changed_at->getTimestamp()
                : null;

            // Sesi login NYATA selalu membawa kunci login_admin_* (ditulis
            // SessionGuard saat login — sinyal yang sama dipakai
            // AuthController::idAdminDariPayload).
            $sesiLoginNyata = false;
            foreach (array_keys($request->session()->all()) as $kunci) {
                if (str_starts_with((string) $kunci, 'login_admin_')) {
                    $sesiLoginNyata = true;
                    break;
                }
            }

            if ($sesiLoginNyata && ($loginPada === null || ($diubahPada !== null && $loginPada < $diubahPada))) {
                Auth::guard('admin')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()
                    ->route('admin.login')
                    ->with('error', 'Kata sandi admin telah diganti. Silakan masuk kembali.');
            }
        }

        $respons = $next($request);

        // Hunt 25 A-r06: halaman admin berdata pelapor tidak boleh
        // dipulihkan dari cache/bfcache komputer bersama sesudah keluar.
        $respons->headers->set('Cache-Control', 'no-store, private');
        $respons->headers->set('Pragma', 'no-cache');

        return $respons;
    }
}
