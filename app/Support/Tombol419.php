<?php

namespace App\Support;

/** Peta tombol halaman 419 (sesi/CSRF kedaluwarsa) — SATU sumber di app/
 * supaya view errors/419 tidak memelihara peta sendiri (Hunt 24 C-r05).
 *
 * Kontrak untuk view: tombol() mengembalikan daftar item
 * ['route' => nama route, 'label' => teks, 'class' => class] — persis
 * format $buttons partials/error-page. Handler 419 di bootstrap/app.php
 * meneruskannya sebagai variabel $tombol419 ke view errors.419; view
 * juga boleh memanggil Tombol419::tombol(request()->path()) sendiri
 * (render langsung di tes). Label/route disamakan dengan peta yang
 * dipakai view pekerja UI Hunt 24. */
class Tombol419
{
    /** @return array<int, array{route: string, label: string, class: string}> */
    public static function tombol(string $path): array
    {
        $path = trim($path, '/');

        // Asal admin: form login admin kembali ke Masuk Admin; kiriman
        // admin lain ke Dashboard dengan label jujur — bila sesi admin
        // benar-benar habis, Dashboard mengarahkan ke Masuk Admin dulu.
        if ($path === 'admin' || str_starts_with($path, 'admin/')) {
            if ($path === 'admin/login' || $path === 'admin/logout') {
                return [self::item('admin.login', 'Masuk Admin')];
            }

            return [self::item('admin.dashboard', 'Kembali ke Dashboard (masuk lagi bila sesi habis)')];
        }

        // Form kode masuk (kirim kode / kirim ulang / batal): pending
        // kode bisa sudah tidak ada sesudah kedaluwarsa, jadi arahkan
        // mulai lagi dari Masuk dengan label jujur.
        if (in_array($path, ['masuk/kode', 'masuk/kode/kirim-ulang'], true)) {
            return [self::item('auth.login', 'Kembali ke Masuk (mulai lagi untuk kode baru)')];
        }

        if ($path === 'masuk/kode/batal') {
            return [self::item('auth.login', 'Kembali ke Masuk')];
        }

        // Tombol Dukung: pengguna sudah masuk — kembalikan ke Daftar
        // Permasalahan, bukan ke Masuk.
        if (preg_match('#^permasalahan/[^/]+/dukung$#', $path) === 1) {
            return [self::item('reports.index', 'Kembali ke Daftar Permasalahan')];
        }

        // Keluar yang kedaluwarsa: kembali ke Masuk.
        if ($path === 'keluar') {
            return [self::item('auth.login', 'Kembali ke Masuk')];
        }

        // Form asal warga yang dikenal dikembalikan ke formnya sendiri;
        // sisanya ke Masuk warga.
        $asalWarga = [
            'lapor' => ['reports.create', 'Kembali ke Form Lapor'],
            'lacak' => ['track.index', 'Kembali ke Lacak'],
            'riwayat' => ['riwayat.index', 'Kembali ke Riwayat Saya'],
            'daftar' => ['auth.register', 'Kembali ke Daftar'],
            'lupa-kata-sandi' => ['password.request', 'Kembali ke Lupa Kata Sandi'],
            'lupa-kata-sandi/minta-kode' => ['password.request', 'Kembali ke Lupa Kata Sandi'],
            'email/verifikasi' => ['verification.notice', 'Kembali ke Verifikasi Email'],
            'email/kirim-ulang-verifikasi' => ['verification.notice', 'Kembali ke Verifikasi Email'],
            // Hunt 25 B-r11/C-r06: kirim ulang verifikasi saat sudah masuk.
            'email/verification-notification' => ['verification.notice', 'Kembali ke Verifikasi Email'],
        ][$path] ?? null;

        return [self::item($asalWarga[0] ?? 'auth.login', $asalWarga[1] ?? 'Kembali ke Masuk')];
    }

    /** @return array{route: string, label: string, class: string} */
    private static function item(string $route, string $label): array
    {
        return ['route' => $route, 'label' => $label, 'class' => 'btn btn-secondary'];
    }
}
