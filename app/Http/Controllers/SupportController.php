<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\SupportService;
use App\Support\ImmediateTransaction;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Dukung aspirasi: satu dukungan per laporan per akun, maks 20 dukungan
 * per akun/24 jam (per IP hanya jalur tanpa akun, Hunt 22 M10), plus throttle route. Token cookie dukungan lama hanya disimpan
 * hash-nya. */
class SupportController extends Controller
{
    // Service disuntikkan lewat constructor (dependency injection), bukan dipanggil
    // statis — mudah diganti / di-mock.
    public function __construct(
        private SupportService $supportService,
    ) {}

    public function store(Request $request, string $publicId)
    {
        // Dukungan memakai public_id (pengenal publik, case-sensitive apa adanya — tanpa
        // normalisasi strtoupper). Kode lacak tidak pernah muncul di endpoint publik ini
        // supaya tidak bocor lewat action form di halaman detail.
        if (! preg_match('/^[A-Za-z0-9]{16}$/', $publicId)) {
            abort(404);
        }

        $report = Report::where('public_id', $publicId)->firstOrFail();

        // Laporan yang ditolak tidak bisa didukung — tidak ada aspirasi yang bisa
        // diteruskan dari laporan yang sudah ditolak.
        if ($report->status === Report::STATUS_TOLAK) {
            return back()->with('support_error', 'Laporan ini sudah ditolak setelah diperiksa, sehingga tidak dapat didukung lagi.');
        }

        // Laporan yang sudah selesai tidak bisa didukung lagi — dukungan ditutup sesudah
        // laporan ditandai selesai oleh admin (bukan klaim "sudah ditangani" — penandaan
        // selesai hanyalah klik admin, tanpa bukti perbaikan).
        if ($report->status === Report::STATUS_SELESAI) {
            return back()->with('support_error', 'Laporan ini sudah ditandai selesai, sehingga dukungan sudah ditutup.');
        }

        // Laporan demo tidak bisa didukung — dukungan demo menggelembungkan angka publik
        // (supports_count tampil di kartu) selama preview; demo dihapus demo:clear
        // beserta dukungannya, tapi angkanya sempat tampil.
        if ($report->isDemoEfektif()) {
            return back()->with('support_error', 'Laporan contoh tidak dapat didukung.');
        }

        // Laporan yang kontennya masih disembunyikan (baru_masuk / diperiksa_ai
        // /menunggu_admin — opsi 1) belum bisa didukung — warga tidak bisa melihat isi
        // yang didukungnya (voting buta).
        if ($report->kontenPublikDisembunyikan()) {
            return back()->with('support_error', 'Laporan ini masih menunggu verifikasi, sehingga belum dapat didukung.');
        }

        $token = $this->supportService->tokenFromRequest($request) ?? $this->supportService->newToken();
        $tokenHash = $this->supportService->hashToken($token);

        // Akun yang sedang masuk (guard warga maupun staf) — dukungan baru diikat ke akun
        // ini. Gerbang wajib-masuk memastikan selalu ada akun; null hanya bila jalur ini
        // suatu saat dibuka lagi untuk tamu.
        $userId = ($request->user() ?? auth('admin')->user())?->id;

        // Hunt 22 r08: mendukung laporan sendiri dilarang, pesan jujur.
        if ($userId !== null && $report->user_id !== null && (int) $report->user_id === $userId) {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Anda tidak dapat mendukung laporan Anda sendiri.');
        }

        // Akun ini sudah mendukung: pesan lama dipertahankan — dicek dulu
        // supaya dukungan kedua tetap mendapat pesan "sebelumnya", bukan
        // pesan batas harian di bawah. Hunt 23 B-r3: baris era tamu
        // (user_id null) tidak lagi menahan akun yang masuk.
        if ($this->supportService->alreadySupported($report, $request, $userId)) {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        }

        // Browser bersama: cookie token ini sudah dipakai baris dukungan
        // lain untuk laporan yang sama — milik akun lain ATAU baris era
        // tamu (B-r3) — unique (report_id, token_hash) akan menabrak
        // insert akun ini, jadi token dirotasi.
        if ($userId !== null && ReportSupport::where('report_id', $report->id)
            ->where('token_hash', $tokenHash)
            ->where(function ($q) use ($userId) {
                $q->whereNull('user_id')->orWhere('user_id', '!=', $userId);
            })
            ->exists()) {
            $token = $this->supportService->newToken();
            $tokenHash = $this->supportService->hashToken($token);
        }

        // Batas per laporan per IP (jendela geser 24 jam) kini hanya jalur
        // tanpa akun — lihat M10 di dalam transaksi di bawah.
        $ipHash = $this->supportService->hashIp($request);

        // Hunt 23 B-r3 + A-S2: percobaan maks. 2x — bila token cookie
        // ternyata bentrok baris lain yang muncul di celah race
        // ('token_bentrok'), token dirotasi dan dicoba sekali lagi.
        // Jalur tanpa akun diserialisasi kunci cache per-IP (batas
        // per-IP tidak punya baris jangkar); jalur akun memakai kunci
        // baris user di dalam transaksi.
        $hasil = null;
        for ($percobaan = 0; $percobaan < 2; $percobaan++) {
            try {
                $kerja = function () use ($report, $tokenHash, $ipHash, $userId) {
                    // Status: 'ok' (tercatat), 'per_laporan' (batas 1x/24 jam/laporan/IP), atau
                    // 'global' (batas 20 dukungan/24 jam/IP di semua laporan). Kedua batas dicek
                    // di dalam transaksi immediate yang sama.
                    return ImmediateTransaction::run(function () use ($report, $tokenHash, $ipHash, $userId) {
                        // Status dibaca ulang di dalam transaksi — laporan yang
                        // di-return/ditolak/diselesaikan tepat di celah sesudah cek di atas tidak
                        // lagi menerima satu dukungan yang seharusnya tertutup.
                        // Hunt 23 A-S2: lockForUpdate baris laporan (no-op
                        // di SQLite, kunci baris sungguhan di MySQL)
                        // menyerialisasi dukungan vs transisi status admin.
                        $segar = Report::whereKey($report->id)->lockForUpdate()->first();

                        if ($segar === null
                            || $segar->status === Report::STATUS_TOLAK
                            || $segar->status === Report::STATUS_SELESAI
                            || $segar->isDemoEfektif()
                            || $segar->kontenPublikDisembunyikan()) {
                            return 'tertutup';
                        }

                        // Cek ulang ikatan akun di dalam transaksi (dua kiriman bersamaan dari
                        // akun sama di browser berbeda tidak lolos berdua; unique (report_id,
                        // user_id) jadi pengaman terakhir).
                        if ($userId !== null && ReportSupport::where('report_id', $report->id)
                            ->where('user_id', $userId)
                            ->exists()) {
                            return 'sudah_akun';
                        }

                        // Hunt 23 B-r3: baris era tamu (user_id NULL)
                        // dengan token browser ini hanya menahan jalur
                        // TANPA akun. Bila ada akun masuk, baris itu bukan
                        // dukungan akun ini — token bentrok unique-nya,
                        // jadi minta rotasi token + coba lagi di luar.
                        if ($userId === null) {
                            if (ReportSupport::where('report_id', $report->id)
                                ->whereNull('user_id')
                                ->where('token_hash', $tokenHash)
                                ->exists()) {
                                return 'sudah_akun';
                            }
                        } elseif (ReportSupport::where('report_id', $report->id)
                            ->where('token_hash', $tokenHash)
                            ->where(function ($q) use ($userId) {
                                $q->whereNull('user_id')->orWhere('user_id', '!=', $userId);
                            })
                            ->exists()) {
                            return 'token_bentrok';
                        }

                        // Hunt 22 r08 (cek ulang atas baris segar): laporan sendiri
                        // tidak dapat didukung.
                        if ($userId !== null && $segar->user_id !== null && (int) $segar->user_id === $userId) {
                            return 'sendiri';
                        }

                        // Hunt 22 M10: batas sekali per laporan per IP hanya untuk
                        // jalur tanpa akun. Akun berbeda yang belum mendukung di
                        // jaringan bersama (sekolah/NAT) tidak lagi ditolak gara-gara
                        // dukungan orang lain di IP yang sama — unik per akun di
                        // atas yang menahan dukungan ganda.
                        if ($userId === null) {
                            $sudahMendukungHariIni = ReportSupport::where('report_id', $report->id)
                                ->where('ip_hash', $ipHash)
                                ->where('created_at', '>=', now()->subDay())
                                ->exists();

                            if ($sudahMendukungHariIni) {
                                return 'per_laporan';
                            }
                        }

                        // Hunt 23 A-S2: kunci baris user sebagai jangkar
                        // batas per akun sebelum menghitung (no-op SQLite,
                        // serialisasi hitung-lalu-simpan di MySQL). Urutan
                        // kunci selalu report → user.
                        if ($userId !== null) {
                            User::whereKey($userId)->lockForUpdate()->first();
                        }

                        // Batas global: per akun bila masuk, per IP bila tanpa akun
                        // (M10) — tanpa ini satu akun/IP boleh mendukung semua
                        // laporan di hari yang sama.
                        if ($this->supportService->melewatiBatasGlobalHarian($ipHash, $userId)) {
                            return 'global';
                        }

                        $dukungan = new ReportSupport([
                            'report_id' => $report->id,
                            'token_hash' => $tokenHash,
                            'ip_hash' => $ipHash,
                        ]);
                        // user_id di luar $fillable — assignment langsung dari sesi masuk.
                        $dukungan->user_id = $userId;
                        $dukungan->save();

                        return 'ok';
                    });
                };

                $hasil = $userId === null
                    ? Cache::lock('kuota-dukungan-ip:'.$ipHash, 30)->block(5, $kerja)
                    : $kerja();
            } catch (UniqueConstraintViolationException $e) {
                // Unique (report_id, token_hash) atau (report_id, user_id): akun/browser ini
                // sudah mendukung.
                return back()
                    ->withCookie($this->supportService->supportCookie($token))
                    ->with('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
            } catch (LockTimeoutException) {
                return back()
                    ->withCookie($this->supportService->supportCookie($token))
                    ->with('support_error', 'Sistem sedang sibuk memproses dukungan lain — coba lagi sebentar.');
            }

            if ($hasil !== 'token_bentrok') {
                break;
            }

            $token = $this->supportService->newToken();
            $tokenHash = $this->supportService->hashToken($token);
        }

        if ($hasil === 'sudah_akun') {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        }

        if ($hasil === 'tertutup') {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Laporan ini sudah tidak dapat didukung lagi.');
        }

        if ($hasil === 'sendiri') {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Anda tidak dapat mendukung laporan Anda sendiri.');
        }

        if ($hasil === 'per_laporan') {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                // Bahasa jendela geser 24 jam (bukan hari kalender) — batasnya dihitung
                // where('created_at', '>=', now()->subDay()).
                ->with('support_error', 'Anda sudah mendukung laporan ini dalam 24 jam terakhir.');
        }

        if ($hasil === 'global') {
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', $userId !== null
                    ? 'Batas dukungan akun Anda sudah tercapai (maksimal '.SupportService::DUKUNGAN_HARIAN_PER_AKUN.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.'
                    : 'Batas dukungan dari perangkat/jaringan ini sudah tercapai (maksimal '.SupportService::DUKUNGAN_HARIAN_PER_IP.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.');
        }

        if ($hasil !== 'ok') {
            // token_bentrok sesudah rotasi sekali tetap bentrok (race
            // beruntun) — jangan klaim sukses palsu.
            return back()
                ->withCookie($this->supportService->supportCookie($token))
                ->with('support_error', 'Sistem sedang sibuk memproses dukungan lain — coba lagi sebentar.');
        }

        return back()
            ->withCookie($this->supportService->supportCookie($token))
            ->with('support_success', 'Terima kasih — dukungan Anda sudah tercatat.');
    }
}
