<?php

namespace App\Http\Middleware;

use App\Support\GerbangMasuk;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Seluruh website wajib masuk/daftar dulu; tamu hanya boleh Masuk, Daftar, verifikasi
 * email, lupa kata sandi, login admin, dan Nomor Darurat. Staf wajib-ganti-sandi diarahkan
 * ke Pengaturan, warga belum terverifikasi ke verifikasi email. */
class WajibMasuk
{
    public function handle(Request $request, Closure $next): Response
    {
        $warga = Auth::guard('web')->user();
        $staf = Auth::guard('admin')->user();

        // Sesi guard admin yang perannya sudah bukan admin tidak
        // diakui dan dibersihkan supaya tidak mengganjal.
        if ($staf !== null && ! $staf->isAdmin()) {
            Auth::guard('admin')->logout();
            $staf = null;
        }

        // Keputusan user (M5): must_change diarahkan ke Pengaturan
        // dari mana pun, termasuk situs publik.
        if ($staf !== null && (bool) $staf->must_change_password) {
            return $this->tolakWajibGantiSandi($request);
        }

        if (($warga !== null && $warga->hasVerifiedEmail()) || $staf !== null) {
            return $next($request);
        }

        // Sesi warga belum terverifikasi: belum boleh memakai situs
        // publik, arahkan menyelesaikan verifikasi email.
        if ($warga !== null) {
            return $this->tolakBelumTerverifikasi($request);
        }

        return $this->tolakTamu($request);
    }

    private function tolakWajibGantiSandi(Request $request): Response
    {
        $pesan = 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.';

        // Hunt 23 B-r2(a): tujuan awal tidak hilang bila staf
        // must_change pertama menyentuh halaman publik — intended
        // disimpan dengan daftar-putih yang sama seperti EnsureAdmin
        // (GerbangMasuk::simpanIntended menyaringnya).
        if ($this->mintaJson($request)) {
            // Hunt 24 B-r4: fetch JSON latar tidak menimpa intended
            // segar yang sudah tersimpan dengan Referer-nya.
            GerbangMasuk::simpanIntendedBilaBelumAda($request, $request->headers->get('referer'));

            return response()->json([
                'message' => $pesan,
                'redirect_url' => route('admin.settings'),
            ], 403);
        }

        if ($request->isMethod('GET')) {
            GerbangMasuk::simpanIntended($request, $request->fullUrl());
        } else {
            $pesan = 'Kiriman Anda belum tersimpan. '.$pesan;
            $this->simpanIntendedForm($request);
        }

        return redirect()->route('admin.settings')->with('error', $pesan);
    }

    private function tolakBelumTerverifikasi(Request $request): Response
    {
        if ($this->mintaJson($request)) {
            return response()->json([
                'message' => 'Akun Anda belum aktif — verifikasi alamat email Anda terlebih dahulu.',
                'login_url' => route('verification.notice'),
            ], 401);
        }

        $pesan = 'Akun Anda belum aktif — silakan verifikasi alamat email Anda terlebih dahulu untuk membuka Lampung Care.';
        if ($request->isMethod('GET')) {
            GerbangMasuk::simpanIntended($request, $request->fullUrl());
        } else {
            $pesan = 'Kiriman Anda belum tersimpan. '.$pesan;
            $this->simpanIntendedForm($request);
        }

        return redirect()->route('verification.notice')->with('status', $pesan);
    }

    private function tolakTamu(Request $request): Response
    {
        if ($this->mintaJson($request)) {
            // Intended dari halaman asal (Referer) supaya sesudah
            // masuk kembali pengguna mendarat di halaman itu lagi,
            // bukan di JSON-nya.
            GerbangMasuk::simpanIntended($request, $request->headers->get('referer'));

            return response()->json([
                'message' => 'Sesi Anda sudah berakhir. Silakan masuk kembali.',
                'login_url' => route('auth.login').'?sesi=habis',
            ], 401);
        }

        if ($request->isMethod('GET')) {
            GerbangMasuk::simpanIntended($request, $request->fullUrl());

            return redirect()->route('auth.login')
                ->with('status', 'Silakan masuk atau daftar terlebih dahulu untuk membuka Lampung Care.');
        }

        // POST tertolak gerbang (sesi kedaluwarsa di tengah alur):
        // pesan eksplisit kiriman tidak tersimpan + intended
        // halaman form-nya supaya sesudah masuk bisa kirim ulang.
        $this->simpanIntendedForm($request);

        return redirect()->route('auth.login')
            ->with('status', 'Sesi Anda sudah berakhir, jadi kiriman Anda belum tersimpan. Silakan masuk kembali, lalu kirim ulang.');
    }

    /** Request API/JSON: path api/* atau Accept JSON (fetch JS). */
    private function mintaJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    /** Intended halaman form untuk POST yang tertolak gerbang. */
    private function simpanIntendedForm(Request $request): void
    {
        $path = '/'.ltrim($request->path(), '/');

        $form = match (true) {
            $path === '/lapor' => '/lapor',
            $path === '/riwayat' => '/riwayat',
            $path === '/lacak' => '/lacak',
            preg_match('#^/permasalahan/[A-Za-z0-9]{16}/dukung$#', $path) === 1 => substr($path, 0, -strlen('/dukung')),
            default => null,
        };

        if ($form !== null) {
            GerbangMasuk::simpanIntended($request, $form);
        }
    }
}
