<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/** GerbangMasuk: aturan bersama gerbang wajib masuk — intended URL yang disaring,
 * pembersihan jejak akun lama saat ganti akun, dan penyamaran email untuk halaman
 * kode. */
class GerbangMasuk
{
    /** Umur maksimum intended URL sejak disimpan (detik). */
    public const INTENDED_UMUR_MAKS_DETIK = 1800;

    /** Saring URL jadi path+query halaman yang sah, atau null — cegah open redirect
     * dan intended ke halaman auth/API/foto. */
    public static function saringPathQuery(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $bagian = parse_url(trim($url));

        if ($bagian === false || ! isset($bagian['path'])) {
            return null;
        }

        $path = '/'.ltrim($bagian['path'], '/');

        // Tolak backslash / karakter kontrol / path relatif protokol.
        if (str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        $path = rtrim($path, '/') ?: '/';

        // Kode lacak rahasia tidak boleh mengendap di intended:
        // /riwayat/LC-XXXXXXXX -> /riwayat, /lacak/LC-XXXXXXXX -> /lacak.
        if (preg_match('#^/(riwayat|lacak)/[Ll][Cc]-[A-Za-z0-9]{8}$#', $path, $m) === 1) {
            $path = '/'.$m[1];
        }

        if (! self::halamanDikenal($path)) {
            return null;
        }

        $query = [];
        if (! empty($bagian['query'])) {
            parse_str($bagian['query'], $query);
            foreach (array_keys($query) as $kunci) {
                if (preg_match('/kode|token|password|sandi|secret/i', (string) $kunci) === 1) {
                    unset($query[$kunci]);
                }
            }
        }

        return $path.($query === [] ? '' : '?'.http_build_query($query));
    }

    /** Path halaman yang boleh jadi intended: DAFTAR PUTIH pola route GET yang
     * dikenal (Hunt 22 r10) — path tak dikenal / POST-only / API / foto / auth /
     * halaman sukses laporan ditolak, supaya sesudah masuk pengguna tidak
     * mendarat di 404/405/403. Pola baru wajib ditambah di sini bila ada route
     * GET halaman baru yang layak jadi tujuan sesudah masuk. */
    private static function halamanDikenal(string $path): bool
    {
        $pola = [
            // Halaman warga (guard web).
            '#^/$#',
            '#^/permasalahan$#',
            '#^/permasalahan/[A-Za-z0-9]{16}$#',
            '#^/cerita$#',
            '#^/cerita/\d+$#',
            '#^/tentang$#',
            '#^/bantuan$#',
            '#^/darurat$#',
            '#^/riwayat$#',
            '#^/lapor$#',
            '#^/lacak$#',
            // Halaman Dashboard (guard admin). Tanpa /admin/login,
            // /admin/notifikasi-baru (JSON), foto profil (gambar), dan
            // konfirmasi email bertanda tangan (butuh signature utuh).
            '#^/admin$#',
            '#^/admin/laporan$#',
            '#^/admin/laporan/hari-ini$#',
            '#^/admin/laporan/\d+$#',
            '#^/admin/laporan/\d+/surat-pengantar$#',
            '#^/admin/laporan/\d+/ubah$#',
            '#^/admin/aspirasi$#',
            '#^/admin/peta$#',
            '#^/admin/pengaturan$#',
            '#^/admin/audit-log$#',
            '#^/admin/cerita$#',
            '#^/admin/cerita/buat$#',
            '#^/admin/cerita/\d+/ubah$#',
            '#^/admin/pengumuman$#',
            '#^/admin/pengumuman/buat$#',
            '#^/admin/pengumuman/\d+/ubah$#',
            '#^/admin/nomor-darurat$#',
            '#^/admin/nomor-darurat/buat$#',
            '#^/admin/nomor-darurat/\d+/ubah$#',
            '#^/admin/kelola-admin$#',
        ];

        foreach ($pola as $satu) {
            if (preg_match($satu, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Jalankan $kerja di bawah kunci cache per-email (Hunt 22 M1): cek +
     * reservasi slot kuota/lockout harus atomik terhadap request bersamaan
     * untuk email yang sama, sebelum kerja lambat (SMTP/Hash::check) dimulai.
     * Kunci hanya mengelilingi bagian cepat itu, tidak pernah kerja lambatnya.
     * Melempar LockTimeoutException bila kunci tidak didapat dalam 5 detik —
     * pemanggil gagal-tertutup. */
    public static function denganKunciEmail(string $ruang, string $email, callable $kerja): mixed
    {
        return self::denganKunci($ruang.':'.$email, $kerja);
    }

    /** Bentuk umum denganKunciEmail (Hunt 23 A-r04/B-r9): kunci cache
     * per-entitas apa pun (mis. kode lacak + hash IP untuk reservasi
     * lockout Riwayat/Lacak), pola yang sama — hanya mengelilingi
     * cek + reservasi cepat, tidak pernah kerja lambatnya. Melempar
     * LockTimeoutException bila kunci tidak didapat dalam 5 detik. */
    public static function denganKunci(string $kunci, callable $kerja): mixed
    {
        return Cache::lock($kunci, 10)->block(5, $kerja);
    }

    /** Segarkan cap umur intended yang masih tersimpan (Hunt 22 r14): staf
     * must_change yang diarahkan ke Pengaturan tidak kehilangan tujuan
     * awalnya hanya karena waktu ganti kata sandi memakan jendela 30 menit
     * intended. Hanya menyegarkan, tidak membuat intended baru. */
    public static function segarkanUmurIntended(Request $request): void
    {
        if (is_string($request->session()->get('url.intended'))
            && $request->session()->get('url.intended') !== '') {
            $request->session()->put('url.intended_pada', now()->timestamp);
        }
    }

    /** Guard pemilik path: halaman Dashboard = admin, selain itu web. */
    public static function guardUntukPath(string $path): string
    {
        $pathSaja = explode('?', $path, 2)[0];

        return ($pathSaja === '/admin' || str_starts_with($pathSaja, '/admin/')) ? 'admin' : 'web';
    }

    /** Apakah proses masuk tertunda (pending kode) sedang berjalan. */
    public static function pendingBerjalan(Request $request): bool
    {
        $pending = $request->session()->get('masuk_pending');

        return is_array($pending) && $pending !== [];
    }

    /** Simpan intended (path+query tersaring + guard + cap waktu). Tidak menimpa
     * intended selama pending berjalan (klik logo saat menunggu kode tidak mengubah
     * halaman pendaratan). */
    public static function simpanIntended(Request $request, ?string $url): bool
    {
        if (self::pendingBerjalan($request)) {
            return false;
        }

        $pathQuery = self::saringPathQuery($url);

        if ($pathQuery === null) {
            return false;
        }

        $request->session()->put('url.intended', $pathQuery);
        $request->session()->put('url.intended_guard', self::guardUntukPath($pathQuery));
        $request->session()->put('url.intended_pada', now()->timestamp);

        return true;
    }

    /** Siapkan intended yang sudah ada untuk guard yang sedang masuk (dipanggil
     * sesudah kata sandi benar, sebelum langkah kode): intended halaman guard lain
     * / tidak dikenal dibuang. */
    public static function siapkanIntendedUntukGuard(Request $request, string $guard): void
    {
        $mentah = $request->session()->get('url.intended');

        if (! is_string($mentah) || $mentah === '') {
            return;
        }

        $pathQuery = self::saringPathQuery($mentah);

        if ($pathQuery === null || self::guardUntukPath($pathQuery) !== $guard) {
            self::lupakanIntended($request);

            return;
        }

        $request->session()->put('url.intended', $pathQuery);
        $request->session()->put('url.intended_guard', $guard);

        if (! is_numeric($request->session()->get('url.intended_pada'))) {
            $request->session()->put('url.intended_pada', now()->timestamp);
        }
    }

    /** Ambil intended untuk guard ini (sekali pakai), atau $default bila tidak
     * ada/tidak cocok guard. */
    public static function ambilIntended(Request $request, string $guard, string $default): string
    {
        $mentah = $request->session()->get('url.intended');
        $pada = $request->session()->get('url.intended_pada');
        self::lupakanIntended($request);

        if (! is_string($mentah) || ! is_numeric($pada)) {
            return $default;
        }

        if (now()->timestamp - (int) $pada > self::INTENDED_UMUR_MAKS_DETIK) {
            return $default;
        }

        $pathQuery = self::saringPathQuery($mentah);

        if ($pathQuery === null || self::guardUntukPath($pathQuery) !== $guard) {
            return $default;
        }

        return $pathQuery;
    }

    /** Simpan intended HANYA bila belum ada intended yang masih segar
     * (Hunt 24 B-r4): request JSON/fetch latar (mis. polling peta dari
     * beranda) tidak boleh menimpa tujuan awal yang sudah tersimpan
     * dengan Referer-nya. Intended basi/tidak sah boleh ditimpa. */
    public static function simpanIntendedBilaBelumAda(Request $request, ?string $url): bool
    {
        $mentah = $request->session()->get('url.intended');
        $pada = $request->session()->get('url.intended_pada');

        if (is_string($mentah) && $mentah !== '' && is_numeric($pada)
            && now()->timestamp - (int) $pada <= self::INTENDED_UMUR_MAKS_DETIK
            && self::saringPathQuery($mentah) !== null) {
            return false;
        }

        return self::simpanIntended($request, $url);
    }

    /** Intended halaman form untuk kiriman non-GET admin yang tertolak
     * must_change (Hunt 24 B-r4, pola simpanIntendedForm di WajibMasuk):
     * sesudah kata sandi diganti staf kembali ke halaman asal form-nya
     * (mis. detail laporan yang mau di-approve), bukan kehilangan
     * konteks. Path tak dikenal tidak menyimpan apa pun. */
    public static function simpanIntendedFormAdmin(Request $request): bool
    {
        $path = '/'.ltrim($request->path(), '/');

        $form = match (true) {
            // Aksi atas satu laporan -> detail laporan itu.
            preg_match('#^/admin/laporan/(\d+)/(setujui|selesai|tolak|kembalikan|sembunyikan|tampilkan|analisis-ulang|foto)$#', $path, $m) === 1
                => '/admin/laporan/'.$m[1],
            preg_match('#^/admin/laporan/(\d+)/surat-pengantar/cetak$#', $path, $m) === 1
                => '/admin/laporan/'.$m[1].'/surat-pengantar',
            // Ubah laporan (PUT) -> form ubahnya; hapus -> daftar.
            preg_match('#^/admin/laporan/(\d+)$#', $path, $m) === 1
                => $request->isMethod('DELETE') ? '/admin/laporan' : '/admin/laporan/'.$m[1].'/ubah',
            $path === '/admin/laporan/ekspor' => '/admin/laporan',
            $path === '/admin/cerita' => '/admin/cerita/buat',
            preg_match('#^/admin/cerita/(\d+)$#', $path, $m) === 1
                => $request->isMethod('DELETE') ? '/admin/cerita' : '/admin/cerita/'.$m[1].'/ubah',
            preg_match('#^/admin/cerita/\d+/(terbit|tarik)$#', $path) === 1 => '/admin/cerita',
            $path === '/admin/pengumuman' => '/admin/pengumuman/buat',
            preg_match('#^/admin/pengumuman/(\d+)$#', $path, $m) === 1
                => $request->isMethod('DELETE') ? '/admin/pengumuman' : '/admin/pengumuman/'.$m[1].'/ubah',
            preg_match('#^/admin/pengumuman/\d+/(aktifkan|nonaktifkan)$#', $path) === 1 => '/admin/pengumuman',
            $path === '/admin/nomor-darurat' => '/admin/nomor-darurat/buat',
            preg_match('#^/admin/nomor-darurat/(\d+)$#', $path, $m) === 1
                => $request->isMethod('DELETE') ? '/admin/nomor-darurat' : '/admin/nomor-darurat/'.$m[1].'/ubah',
            $path === '/admin/kelola-admin'
                || preg_match('#^/admin/kelola-admin/\d+(/peran|/email)?$#', $path) === 1
                => '/admin/kelola-admin',
            str_starts_with($path, '/admin/pengaturan/') => '/admin/pengaturan',
            default => null,
        };

        return $form !== null && self::simpanIntended($request, $form);
    }

    public static function lupakanIntended(Request $request): void
    {
        $request->session()->forget(['url.intended', 'url.intended_guard', 'url.intended_pada']);
    }

    /** Bersihkan jejak akun sebelumnya dari sesi: flag verifikasi Riwayat/Lacak,
     * antrean halaman sukses laporan (kode lacak rahasia), token form laporan, dan
     * prefill email verifikasi. */
    public static function bersihkanJejakAkunLama(Request $request, bool $termasukIntended = false): void
    {
        foreach (array_keys($request->session()->all()) as $kunci) {
            $kunci = (string) $kunci;
            if (str_starts_with($kunci, 'riwayat_verified')
                || str_starts_with($kunci, 'lacak_verified')) {
                $request->session()->forget($kunci);
            }
        }

        $request->session()->forget([
            'laporan_berhasil',
            'laporan_token_baru',
            'laporan_token_terkirim',
            'email_verifikasi_prefill',
        ]);

        if ($termasukIntended) {
            self::lupakanIntended($request);
        }
    }

    /** Staf yang masih wajib mengganti kata sandi awal: diarahkan ke Pengaturan dari
     * mana pun sampai kata sandi diganti. */
    public static function adminWajibGantiSandi(): bool
    {
        $admin = Auth::guard('admin')->user();

        return $admin !== null && $admin->isAdmin() && (bool) $admin->must_change_password;
    }

    /** Samarkan email untuk halaman kode: w***@contoh.id (r05). */
    public static function samarkanEmail(?string $email): string
    {
        $email = trim((string) $email);
        $pos = strrpos($email, '@');

        if ($pos === false || $pos === 0) {
            return 'email Anda';
        }

        return mb_substr($email, 0, 1).'***'.substr($email, $pos);
    }
}
