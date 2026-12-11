<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Models\User;
use App\Services\PhotoStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Foto di disk privat, hanya keluar lewat route ini: publik hanya diteruskan/selesai
 * (foto demo berhenti publik sesudah latch demo-keluar menyala — Hunt 23
 * B-S3), admin sesuai peran, pemilik terverifikasi semua status, pemegang
 * kode lacak hanya yang ditolak. Penolakan selalu 404. */
class FotoLaporanController extends Controller
{
    /** Masa berlaku flag sesi pemilik/pemegang kode (detik) — sama dengan Riwayat Saya. */
    private const FLAG_TTL_DETIK = 1800;

    public function __construct(
        private PhotoStorage $photoStorage,
    ) {}

    public function show(Request $request, string $public_id)
    {
        $report = Report::where('public_id', $public_id)->first();

        // Hunt 31 B-r09: satu normalisasi yang sama dengan migrasi +
        // Report::keadaanFoto() — path tercatat tak rapi
        // (' reports//x.jpg ', backslash) yang berkas kanonisnya
        // sudah termigrasi tetap tersaji, bukan 404 gambar rusak.
        // Hunt 32 A-r01: gerbang prefix — hanya reports/ yang
        // boleh tersaji; path anomali warisan (avatars/ staf,
        // stories/, penanda/cap migrasi, varian backslash//-nya)
        // 404, tidak pernah tersaji publik. Placeholder.jpg di
        // subfolder reports/ adalah foto biasa.
        $path = $report === null
            ? ''
            : PhotoStorage::normalisasiPathFoto((string) $report->photo_path);

        if ($report === null
            || ! PhotoStorage::pathFotoAmanUntuk($path, 'reports')) {
            abort(404);
        }

        if (! $this->bolehLihat($request, $report)) {
            abort(404);
        }

        // File lama yang masih di disk public (belum termigrasi otomatis) dipindah ke
        // privat sekarang juga — sesudah ini URL lama /storage/... untuk foto ini mati.
        // Hunt 32 B32-r10 (sejajar cerita): gangguan satu disk tidak
        // boleh mematikan salinan disk lain yang masih terbaca —
        // migrasi sesaat yang melempar dilewati, disk dipilih dari
        // yang terbukti ada.
        try {
            $this->photoStorage->pindahkanKePrivat($path);
        } catch (\Throwable) {
            // Salinan yang masih terbaca tetap disajikan di bawah.
        }

        $disk = $this->diskBerisiFoto($path);

        if ($disk === null) {
            abort(404);
        }

        $pathAbsolut = Storage::disk($disk)->path($path);
        $etag = '"'.sha1($path.'|'.@filemtime($pathAbsolut).'|'.@filesize($pathAbsolut)).'"';

        $headers = [
            'Content-Type' => $this->tipeKonten($path),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            // Must-revalidate: salinan cache wajib dicek ulang ke server, jadi pencabutan
            // (ditolak/dikembalikan) berlaku pada kunjungan berikutnya, bukan menunggu
            // cache basi.
            'Cache-Control' => 'no-store, private',
            'ETag' => $etag,
        ];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response()->file($pathAbsolut, $headers);
    }

    /** Disk pertama yang TERBUKTI berisi berkas; disk yang
     * melempar (gangguan) dilewati, bukan mematikan respons. */
    private function diskBerisiFoto(string $path): ?string
    {
        foreach (['foto', 'public'] as $namaDisk) {
            try {
                if (Storage::disk($namaDisk)->exists($path)) {
                    return $namaDisk;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    private function bolehLihat(Request $request, Report $report): bool
    {
        // Hunt 23 B-S3/A-r01 (bagian foto): sesudah latch demo-keluar
        // menyala, foto laporan demo tidak lagi publik — sama seperti
        // detailnya yang 404. Pemilik akun + admin tetap boleh lewat
        // jalur di bawah. Laporan lama akun demo yang belum bertanda
        // is_demo diperlakukan sama. Cerita demo TIDAK diubah (keputusan
        // user: tetap tampil berlabel).
        $demoSesudahLatch = $report->isDemoEfektif()
            && HomeController::demoSudahKeluar();

        if (! $demoSesudahLatch && $report->fotoBolehDilihatPublik()) {
            return true;
        }

        // Pemilik terverifikasi Riwayat Saya (kode + WA).
        if ($this->flagSesiBerlaku($request, 'riwayat_verified:', 'riwayat_verified_at:', $report->tracking_code)) {
            return true;
        }

        // Hunt 22 r06: pemilik akun laporan ini (user_id cocok dengan akun
        // yang sedang masuk, guard web maupun admin) boleh melihat foto
        // laporannya sendiri di semua status — sama seperti detail Riwayat.
        $akun = $request->user() ?? $request->user('admin');
        if ($akun !== null && $report->user_id !== null && (int) $report->user_id === (int) $akun->id) {
            return true;
        }

        // Pemegang kode lacak: hanya laporan ditolak.
        if ($report->status === Report::STATUS_TOLAK
            && $this->flagSesiBerlaku($request, 'lacak_verified:', 'lacak_verified_at:', $report->tracking_code)) {
            return true;
        }

        $staf = $request->user('admin');

        if ($staf === null || ! $staf->isAdmin()) {
            return false;
        }

        // Wajib ganti kata sandi: gerbang yang sama dengan EnsureAdmin.
        if ((bool) $staf->must_change_password) {
            return false;
        }

        // Petugas Lapangan: cakupan diteruskan/selesai saja — status lain sudah tertolak
        // di gerbang publik di atas.
        if ($staf->peranEfektif() === User::PERAN_PETUGAS) {
            return false;
        }

        return true;
    }

    private function flagSesiBerlaku(Request $request, string $prefixFlag, string $prefixWaktu, ?string $kode): bool
    {
        if (! is_string($kode) || $kode === '' || ! $request->session()->get($prefixFlag.$kode)) {
            return false;
        }

        $sejak = $request->session()->get($prefixWaktu.$kode);

        return is_numeric($sejak) && now()->timestamp - (int) $sejak <= self::FLAG_TTL_DETIK;
    }

    private function tipeKonten(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
