<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Services\QrCode\QrCodeGenerator;
use App\Services\SimpleCaptcha;
use App\Support\GerbangMasuk;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/** Riwayat Saya: laporan dari akun yang sedang masuk tampil langsung; laporan lama tetap
 * minta kode lacak + WA. WA tidak pernah di URL (POST saja), kode/WA salah dibalas pesan
 * generik yang sama, perbandingan WA pakai hash_equals(). */
class RiwayatController extends Controller
{
    public const PESAN_TIDAK_COCOK = 'Kode lacak atau nomor WhatsApp tidak cocok.';

    /** Lockout verifikasi per kode lacak + IP: 5 kali gagal untuk satu kode dari satu IP
     * mengunci kode itu 15 menit, lalu backoff progresif (30 mnt, 60 mnt, 120 mnt, maks 4
     * jam) bila dikunci berulang. */
    private const VERIFY_MAX_ATTEMPTS = 5;

    private const VERIFY_DECAY_SECONDS = 900; // 15 menit (kunci pertama)

    private const VERIFY_MAKS_KUNCI_DETIK = 14400; // 4 jam

    private const VERIFY_SIKLUS_TTL_DETIK = 86400; // 24 jam

    /** Masa berlaku flag verifikasi riwayat di sesi (detik). */
    private const VERIFIED_TTL_SECONDS = 1800; // 30 menit

    /** K-1 (Opsi 1): daftar laporan tidak pernah dimuat dari WA akun login. Laporan lama
     * (user_id NULL, era tamu) tetap dibuka lewat verifikasi kode lacak + WA di form
     * bawah daftar. */
    public function index(Request $request)
    {
        $akun = $request->user() ?? auth('admin')->user();

        // Hunt 22 r04: halaman pribadi akun — no-store, private (bfcache
        // komputer bersama tidak memulihkannya sesudah keluar).
        return response()->view('riwayat.index', [
            // Soal captcha form verifikasi.
            'captchaQuestion' => SimpleCaptcha::pastikan(request(), 'riwayat'),
            // Hunt 22 r02: daftar laporan akun dipaginasi (sebelumnya semua
            // baris dimuat sekaligus).
            'laporanAkun' => $akun === null
                ? collect()
                : Report::where('user_id', $akun->id)
                    ->with(['district', 'village', 'user:id,is_demo'])
                    ->latest()
                    ->orderByDesc('id')
                    ->paginate(10)
                    ->withQueryString(),
            'statusLabels' => Report::publicStatusLabels(),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function verify(Request $request)
    {
        // Uppercase-kan kode dulu supaya 'lc-ab12cd34' tetap lolos validasi format (sama
        // seperti TrackController@show yang menerima huruf besar saja).
        $request->merge([
            'kode' => strtoupper(trim((string) $request->input('kode', ''))),
        ]);

        $validated = $request->validate([
            'kode' => ['required', 'string', 'regex:/^LC-[A-Z0-9]{8}$/'],
            // Terima 08... / 62... / +62... — '+' dibuang normalisasi.
            'wa' => ['required', 'string', 'regex:/^\+?(08\d{8,13}|62\d{8,13})$/'],
            'captcha' => ['required', 'string'],
        ], [
            'kode.required' => self::PESAN_TIDAK_COCOK,
            'kode.regex' => self::PESAN_TIDAK_COCOK,
            'wa.required' => self::PESAN_TIDAK_COCOK,
            'wa.regex' => self::PESAN_TIDAK_COCOK,
            'captcha.required' => SimpleCaptcha::PESAN_WAJIB,
        ]);

        // Diperiksa sebelum lockout dihitung: hanya percobaan yang lolos captcha yang
        // mengisi penghitung lockout, supaya orang jahat tidak bisa mengunci kode lacak
        // orang lain dengan 5 percobaan gagal.
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'riwayat')) !== null) {
            return back()
                ->withErrors(['captcha' => $pesanCaptcha])
                ->onlyInput('kode', 'wa');
        }

        // Lockout per kode+IP: kunci memakai kode (huruf besar, seperti validasi di atas)
        // + hash IP. Pesan lockout generik — tidak membocorkan apakah kode itu ada.
        $ipHash = hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
        $kodeNormal = strtoupper($validated['kode']);
        $penghitung = 'riwayat-kode:'.$kodeNormal.'|'.$ipHash;
        $kunci = 'riwayat-kunci:'.$kodeNormal.'|'.$ipHash;
        $siklus = 'riwayat-siklus:'.$kodeNormal.'|'.$ipHash;

        // Hunt 23 A-r04/B-r9: slot percobaan DIRESERVASI sebelum
        // evaluasi (pola M1, kunci per kode+IP) — gelombang paralel
        // tidak lagi mengevaluasi tebakan melebihi anggaran 5 gagal
        // sebelum kunci 15 menit tercatat.
        $penolakan = $this->reservasiVerifikasi($penghitung, $kunci, $kodeNormal, $ipHash);

        if ($penolakan !== null) {
            return back()
                ->withErrors(['kode' => $penolakan])
                ->onlyInput('kode', 'wa');
        }

        $report = Report::where('tracking_code', $validated['kode'])->first();

        // Satu pesan generik untuk kedua kasus (kode tidak ada atau WA tidak cocok) —
        // tanpa membedakan, supaya tidak membocorkan apakah kode itu ada. Bandingkan
        // dengan hash_equals().
        $waTersimpan = $report !== null ? $report->reporter_wa : null;
        $waTersimpanNormal = $waTersimpan !== null ? Report::normalisasiWa($waTersimpan) : '';
        $waInputNormal = Report::normalisasiWa($validated['wa']);

        if ($report === null
            || $waTersimpan === null || $waTersimpan === ''
            || $waTersimpanNormal === '' || $waInputNormal === ''
            || ! hash_equals($waTersimpanNormal, $waInputNormal)
        ) {
            // Kegagalan ke-5 tetap membalas pesan generik seperti biasa (kunci baru aktif
            // untuk percobaan berikutnya). Slotnya sudah terhitung
            // saat reservasi; di sini hanya kunci dikenakan bila
            // anggaran tercapai.
            $this->selesaikanGagalVerifikasi($penghitung, $kunci, $siklus, $kodeNormal, $ipHash);

            return back()
                ->withErrors(['kode' => self::PESAN_TIDAK_COCOK])
                ->onlyInput('kode', 'wa');
        }

        // Sukses: penghitung gagal + kunci untuk kode+IP ini dihapus (siklus backoff
        // dipertahankan — pelaku berulang tetap mendapat kunci lebih lama bila mengunci
        // lagi), di bawah kunci yang sama dengan reservasi.
        $this->bersihkanLockoutVerifikasi($penghitung, $kunci, $kodeNormal, $ipHash);

        // Flag verifikasi + stempel waktunya (masa berlaku singkat, diperiksa di show()):
        // flag tanpa stempel dianggap kedaluwarsa.
        $request->session()->put('riwayat_verified:'.$report->tracking_code, true);
        $request->session()->put('riwayat_verified_at:'.$report->tracking_code, now()->timestamp);

        return redirect()->route('riwayat.show', ['kode' => $report->tracking_code]);
    }

    public function show(Request $request, string $kode)
    {
        // Normalisasi ke huruf besar dulu supaya kode huruf kecil ('/riwayat/lc-…') tetap
        // menemukan laporan — sama seperti verify() yang sudah menormalisasi; kunci
        // session verifikasi memang memakai kode huruf besar.
        $kode = strtoupper($kode);

        if (! preg_match('/^LC-[A-Z0-9]{8}$/', $kode)) {
            abort(404);
        }

        // Pemilik akun laporan ini (user_id cocok dengan akun yang sedang masuk) boleh
        // membuka riwayatnya tanpa kode + WA. Yang membuktikan hanya ikatan user_id yang
        // ditulis server saat laporan dikirim.
        $akun = $request->user() ?? auth('admin')->user();
        $milikAkun = $akun !== null && Report::where('tracking_code', $kode)
            ->where('user_id', $akun->id)
            ->exists();

        // Tanpa flag verifikasi di session dan bukan milik akun → kembali ke form.
        if (! $milikAkun && ! $this->riwayatTerverifikasi($request, $kode)) {
            return redirect()
                ->route('riwayat.index')
                ->with('error', 'Masukkan kode lacak dan nomor WhatsApp laporan Anda terlebih dahulu.');
        }

        $report = Report::where('tracking_code', $kode)
            ->with(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'])
            ->firstOrFail();

        // Gerbang email untuk laporan ditolak dihapus.

        // Hunt 22 r04: detail pribadi (kode lacak + WA tersamar) — no-store.
        return response()->view('riwayat.show', [
            'report' => $report,
            'histories' => ReportStatusHistory::where('report_id', $report->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(),
            'statusLabels' => Report::publicStatusLabels(),
            'stages' => $report->displayStages(),
            // WA hanya tersamar (5+****+5) — nomor lengkap tidak tampil.
            'waTersamar' => $report->waTersamar(),
            // Kode QR kode lacak: hanya untuk pemilik terverifikasi — halaman ini memang
            // hanya bisa dibuka sesudah verifikasi kode+WA. Bila QR gagal dibuat, halaman
            // tetap jalan tanpa QR.
            'qrDataUri' => $this->qrLacak($report->tracking_code),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    /** Data uri png kode QR ke /lacak/{kode}, atau null bila gagal dibuat (halaman tetap
     * jalan tanpa QR — QR hanya bonus). */
    private function qrLacak(string $kode): ?string
    {
        try {
            return app(QrCodeGenerator::class)->dataUri(route('track.show', ['kode' => $kode]));
        } catch (\Throwable $e) {
            Log::warning('Kode QR lacak gagal dibuat.', ['jenis' => class_basename($e)]);

            return null;
        }
    }

    /** Apakah flag verifikasi kode+WA di sesi masih berlaku (maks 30 menit sejak verify();
     * flag kedaluwarsa/tanpa stempel dihapus)? Jalur pemilik akun dicek terpisah di
     * show(). */
    private function riwayatTerverifikasi(Request $request, string $kode): bool
    {
        if ($request->session()->get('riwayat_verified:'.$kode)) {
            $verifiedAt = $request->session()->get('riwayat_verified_at:'.$kode);

            // Flag tanpa stempel waktu (sesi lama, sebelum aturan ini) atau sudah lewat
            // 30 menit → kedaluwarsa: hapus flag dan minta verifikasi ulang.
            if (is_numeric($verifiedAt)
                && now()->timestamp - (int) $verifiedAt <= self::VERIFIED_TTL_SECONDS
            ) {
                return true;
            }

            $request->session()->forget([
                'riwayat_verified:'.$kode,
                'riwayat_verified_at:'.$kode,
            ]);
        }

        return false;
    }

    /** Reservasi satu slot percobaan verifikasi SEBELUM evaluasi
     * (Hunt 23 A-r04/B-r9, pola M1): cek kunci + anggaran + hit
     * penghitung atomik di bawah kunci cache per kode+IP. Anggaran
     * diperiksa SEBELUM menambah, jadi percobaan yang masih dalam
     * anggaran (termasuk yang benar pada slot terakhir) tetap
     * dievaluasi; sukses membersihkan penghitung, gagal diselesaikan
     * selesaikanGagalVerifikasi(). Anggaran yang sudah penuh oleh
     * reservasi gelombang paralel ditolak TANPA evaluasi dan tanpa
     * mengenakan kunci di sini — kunci dikenakan penyelesaian gagal
     * pertama yang mencapai ambang, supaya kunjungan sah paralel
     * yang semuanya sukses tidak ikut terkunci. Mengembalikan pesan
     * penolakan generik, atau null bila slot tereservasi. */
    private function reservasiVerifikasi(string $penghitung, string $kunci, string $kodeNormal, string $ipHash): ?string
    {
        try {
            return GerbangMasuk::denganKunci('riwayat-verifikasi-kunci:'.$kodeNormal.'|'.$ipHash, function () use ($penghitung, $kunci) {
                if (RateLimiter::tooManyAttempts($kunci, 1)) {
                    return $this->pesanLockoutVerifikasi(RateLimiter::availableIn($kunci));
                }

                if (RateLimiter::attempts($penghitung) >= self::VERIFY_MAX_ATTEMPTS) {
                    return $this->pesanLockoutVerifikasi(RateLimiter::availableIn($penghitung));
                }

                RateLimiter::hit($penghitung, self::VERIFY_DECAY_SECONDS);

                return null;
            });
        } catch (LockTimeoutException) {
            // Gagal-tertutup tanpa evaluasi; jujur bukan lockout.
            return 'Sistem sedang sibuk, coba lagi sebentar.';
        }
    }

    /** Selesaikan satu percobaan verifikasi yang gagal: penghitungnya
     * SUDAH naik saat reservasi, jadi di sini hanya kenakan kunci
     * progresif bila ambang tercapai (di bawah kunci yang sama —
     * hanya penyelesaian pertama yang mengenakan, gelombang paralel
     * tidak menggelembungkan siklus). Penghitung dibersihkan saat
     * kunci dipasang (siklus berikutnya mulai dari nol lagi). */
    private function selesaikanGagalVerifikasi(string $penghitung, string $kunci, string $siklus, string $kodeNormal, string $ipHash): void
    {
        try {
            GerbangMasuk::denganKunci('riwayat-verifikasi-kunci:'.$kodeNormal.'|'.$ipHash, function () use ($penghitung, $kunci, $siklus) {
                if (RateLimiter::attempts($penghitung) < self::VERIFY_MAX_ATTEMPTS
                    || RateLimiter::tooManyAttempts($kunci, 1)) {
                    return;
                }

                $siklusKe = RateLimiter::attempts($siklus) + 1;
                RateLimiter::hit($siklus, self::VERIFY_SIKLUS_TTL_DETIK);

                $durasi = min(
                    self::VERIFY_DECAY_SECONDS * (2 ** ($siklusKe - 1)),
                    self::VERIFY_MAKS_KUNCI_DETIK
                );

                RateLimiter::hit($kunci, $durasi);
                RateLimiter::clear($penghitung);
            });
        } catch (LockTimeoutException) {
            // Penghitung reservasi tetap tercatat; kunci akan
            // dikenakan penyelesaian/reservasi berikutnya atau
            // anggaran kedaluwarsa — gagal-tertutup.
        }
    }

    /** Sukses membersihkan penghitung + kunci di bawah kunci
     * reservasi yang sama (siklus backoff dipertahankan). */
    private function bersihkanLockoutVerifikasi(string $penghitung, string $kunci, string $kodeNormal, string $ipHash): void
    {
        try {
            GerbangMasuk::denganKunci('riwayat-verifikasi-kunci:'.$kodeNormal.'|'.$ipHash, function () use ($penghitung, $kunci) {
                RateLimiter::clear($penghitung);
                RateLimiter::clear($kunci);
            });
        } catch (LockTimeoutException) {
            RateLimiter::clear($penghitung);
            RateLimiter::clear($kunci);
        }
    }

    /** Pesan lockout generik dengan sisa waktu kunci (menit, dibulatkan ke atas). Kunci
     * pertama = 15 menit, sama dengan pesan lama — hanya durasinya kini mengikuti
     * backoff. */
    private function pesanLockoutVerifikasi(int $sisaDetik): string
    {
        $menit = max(1, (int) ceil($sisaDetik / 60));

        return 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah '.$menit.' menit.';
    }
}
