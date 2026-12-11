<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Support\GerbangMasuk;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class TrackController extends Controller
{
    /** Lockout per kode lacak + IP: 5 kali gagal mengunci 15 menit, lalu backoff progresif
     * sampai maks 4 jam. Kunjungan sukses tidak dihitung; kunci kode+IP agar penyerang
     * tidak mengunci kode korban. */
    private const LACAK_MAX_GAGAL = 5;

    private const LACAK_DASAR_KUNCI_DETIK = 900; // 15 menit

    private const LACAK_MAKS_KUNCI_DETIK = 14400; // 4 jam

    private const LACAK_SIKLUS_TTL_DETIK = 86400; // 24 jam

    public function index(Request $request)
    {
        // Form lacak tanpa JavaScript memakai POST; kode rahasia tidak boleh masuk query
        // string. GET /lacak/{kode} tetap jalan.
        return view('track.index');
    }

    /** Fallback tanpa JavaScript: form lacak POST ke sini (route track.submit). Kode tidak
     * pernah tampil di URL sesudah ini — dialihkan ke /lacak/{kode} (path, by-design
     * seperti nomor resi). */
    public function submit(Request $request)
    {
        $kode = strtoupper(trim((string) $request->input('kode', '')));

        if (! preg_match('/^LC-[A-Z0-9]{8}$/', $kode)) {
            return redirect()->route('track.index')
                ->withInput(['kode' => $kode])
                ->with('error', 'Format kode lacak tidak valid. Kode lacak berbentuk LC- diikuti 8 huruf atau angka, contoh: LC-AB12CD34.');
        }

        return redirect()->route('track.show', ['kode' => $kode]);
    }

    public function show(Request $request, string $kode)
    {
        // Normalisasi ke huruf besar dulu supaya kode yang ditempel huruf kecil
        // ('lc-ab12cd34') tetap menemukan laporan.
        $kode = strtoupper($kode);

        // Format tidak valid bukan tebakan kode sungguhan — tidak menyentuh penghitung
        // lockout. Bukan 404 polos: kembali ke form lacak dengan pesan ramah + kode yang
        // diketik tetap terisi.
        if (! preg_match('/^LC-[A-Z0-9]{8}$/', $kode)) {
            return redirect()->route('track.index')
                ->withInput(['kode' => $kode])
                ->with('error', 'Format kode lacak tidak valid. Kode lacak berbentuk LC- diikuti 8 huruf atau angka, contoh: LC-AB12CD34.');
        }

        [$penghitung, $kunci, $siklus, $kunciReservasi] = $this->kunciLacak($kode, $request);

        // Hunt 23 A-r04/B-r9: slot percobaan DIRESERVASI sebelum
        // evaluasi (pola M1, kunci per kode+IP) — gelombang paralel
        // tidak lagi mengevaluasi tebakan melebihi anggaran 5 gagal
        // sebelum kunci 15 menit tercatat. Kode yang sedang dikunci
        // untuk IP ini: 429 dengan sisa waktu kunci (bukan 404 —
        // penyerang sudah tahu kuncinya aktif dari percobaan
        // sebelumnya; pesan generik, tanpa menyebut apakah kode itu
        // ada).
        $penolakan = $this->reservasiLacak($penghitung, $kunci, $kunciReservasi);

        if ($penolakan !== null) {
            abort(429, $penolakan);
        }

        $report = Report::where('tracking_code', $kode)
            ->with(['category', 'district', 'village', 'user:id,is_demo'])
            ->first();

        if ($report === null) {
            // Hanya kegagalan yang dihitung (slotnya sudah terhitung
            // saat reservasi; di sini kunci dikenakan bila anggaran
            // tercapai). Bukan 404 polos: kembali ke form lacak
            // dengan pesan yang bisa dibaca warga.
            $this->selesaikanGagalLacak($penghitung, $kunci, $siklus, $kunciReservasi);

            return redirect()->route('track.index')
                ->withInput(['kode' => $kode])
                ->with('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
        }

        // Sukses: penghitung gagal + kunci untuk kode+IP ini dihapus — kunjungan sukses
        // tidak ikut mengunci, di bawah kunci reservasi yang sama.
        $this->bersihkanLockoutLacak($penghitung, $kunci, $kunciReservasi);

        // Flag sesi pemegang kode lacak — dipakai route foto bergerbang status hanya
        // untuk laporan ditolak (foto yang halaman ini memang tampilkan ke pemegang
        // kode). Laporan belum disetujui tetap tersembunyi dari jalur ini.
        $request->session()->put('lacak_verified:'.$report->tracking_code, true);
        $request->session()->put('lacak_verified_at:'.$report->tracking_code, now()->timestamp);

        $histories = ReportStatusHistory::where('report_id', $report->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Catatan alasan lompat tahap (ditulis admin di terapkanPerubahanLaporan) hanya
        // untuk admin + Riwayat. Bukan untuk /lacak anonim-berkode: kode lacak mudah
        // diteruskan/dibagikan, dan alasan internal admin bukan konsumsi publik.
        $this->sembunyikanCatatanLompatTahap($histories);

        // Halaman lacak boleh menampilkan kode lacak laporan ini: warga memang memasukkan
        // kode itu sendiri untuk melacak (seperti nomor resi) — bukan kebocoran.
        // Hunt 26 A-r04: hasil lacak sukses = permukaan pribadi (kode
        // lacak penuh + isi laporan) — no-store, private + Pragma
        // no-cache pola Riwayat, bfcache komputer bersama tidak
        // memulihkannya tanpa revalidasi.
        return response()->view('track.show', [
            'report' => $report,
            'histories' => $histories,
            'statusLabels' => Report::publicStatusLabels(),
            // Enam tahap tampilan; pemetaan dari status internal ada di
            // Report::displayStages().
            'stages' => $report->displayStages(),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    /** Urutan tahap alur verifikasi — dipakai mendeteksi lompat tahap di riwayat:
     * baru_masuk → diperiksa_ai → menunggu_admin → diteruskan → selesai. */
    private const TAHAP_ALUR = [
        Report::STATUS_BARU => 0,
        Report::STATUS_AI => 1,
        Report::STATUS_ADMIN => 2,
        Report::STATUS_TERUSKAN => 3,
        Report::STATUS_SELESAI => 4,
    ];

    /** Sembunyikan catatan alasan lompat tahap dari riwayat /lacak (alasan internal admin
     * bukan konsumsi publik).
     *
     * @param  Collection<int, ReportStatusHistory>  $histories */
    private function sembunyikanCatatanLompatTahap($histories): void
    {
        $tahapSebelumnya = null;

        foreach ($histories as $history) {
            $tahap = self::TAHAP_ALUR[$history->status] ?? null;

            if ($tahap !== null && $tahapSebelumnya !== null && $tahap - $tahapSebelumnya > 1) {
                // Lompatan analisis standar: baru_masuk (0) → menunggu_admin (2) dalam
                // satu entri riwayat.
                $lompatAnalisisStandar = $tahapSebelumnya === self::TAHAP_ALUR[Report::STATUS_BARU]
                    && $tahap === self::TAHAP_ALUR[Report::STATUS_ADMIN];

                if ($history->admin_id !== null && ! $lompatAnalisisStandar) {
                    $history->note = null;
                }
            }

            if ($tahap !== null) {
                $tahapSebelumnya = $tahap;
            }
        }
    }

    /** Kunci-kunci untuk satu kode+IP: penghitung gagal, kunci aktif,
     * penghitung siklus kunci (untuk backoff progresif), dan kunci
     * cache reservasi per kode+IP (Hunt 23 A-r04/B-r9).
     *
     * @return array{0: string, 1: string, 2: string, 3: string} */
    private function kunciLacak(string $kode, Request $request): array
    {
        $ipHash = hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));

        return [
            'lacak-kode:'.$kode.'|'.$ipHash,
            'lacak-kunci:'.$kode.'|'.$ipHash,
            'lacak-siklus:'.$kode.'|'.$ipHash,
            'lacak-reservasi-kunci:'.$kode.'|'.$ipHash,
        ];
    }

    /** Reservasi satu slot percobaan lacak SEBELUM evaluasi (Hunt 23
     * A-r04/B-r9, pola M1): cek kunci + anggaran + hit penghitung
     * atomik di bawah kunci cache per kode+IP. Anggaran diperiksa
     * SEBELUM menambah, jadi percobaan yang masih dalam anggaran
     * (termasuk kode benar pada slot terakhir) tetap dievaluasi;
     * sukses membersihkan penghitung, gagal diselesaikan
     * selesaikanGagalLacak(). Anggaran yang sudah penuh oleh
     * reservasi gelombang paralel ditolak TANPA evaluasi dan tanpa
     * mengenakan kunci di sini — kunci dikenakan penyelesaian gagal
     * pertama yang mencapai ambang, supaya kunjungan sah paralel
     * (mis. tautan lacak dibuka bersamaan di jaringan sekolah) yang
     * semuanya sukses tidak ikut terkunci. Mengembalikan pesan
     * penolakan generik, atau null bila slot tereservasi. */
    private function reservasiLacak(string $penghitung, string $kunci, string $kunciReservasi): ?string
    {
        try {
            return GerbangMasuk::denganKunci($kunciReservasi, function () use ($penghitung, $kunci) {
                if (RateLimiter::tooManyAttempts($kunci, 1)) {
                    return $this->pesanLockoutLacak(RateLimiter::availableIn($kunci));
                }

                if (RateLimiter::attempts($penghitung) >= self::LACAK_MAX_GAGAL) {
                    return $this->pesanLockoutLacak(RateLimiter::availableIn($penghitung));
                }

                RateLimiter::hit($penghitung, self::LACAK_DASAR_KUNCI_DETIK);

                return null;
            });
        } catch (LockTimeoutException) {
            // Gagal-tertutup tanpa evaluasi; jujur bukan lockout.
            return 'Sistem sedang sibuk, coba lagi sebentar.';
        }
    }

    /** Selesaikan satu percobaan lacak yang gagal: penghitungnya
     * SUDAH naik saat reservasi, jadi di sini hanya kenakan kunci
     * progresif bila ambang tercapai (di bawah kunci yang sama —
     * hanya penyelesaian pertama yang mengenakan): siklus kunci
     * ke-1 = 15 menit, ke-2 = 30 menit, ke-3 = 60 menit, dan
     * seterusnya sampai maks 4 jam. */
    private function selesaikanGagalLacak(string $penghitung, string $kunci, string $siklus, string $kunciReservasi): void
    {
        try {
            GerbangMasuk::denganKunci($kunciReservasi, function () use ($penghitung, $kunci, $siklus) {
                if (RateLimiter::attempts($penghitung) < self::LACAK_MAX_GAGAL
                    || RateLimiter::tooManyAttempts($kunci, 1)) {
                    return;
                }

                $siklusKe = RateLimiter::attempts($siklus) + 1;
                RateLimiter::hit($siklus, self::LACAK_SIKLUS_TTL_DETIK);

                $durasi = min(
                    self::LACAK_DASAR_KUNCI_DETIK * (2 ** ($siklusKe - 1)),
                    self::LACAK_MAKS_KUNCI_DETIK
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
    private function bersihkanLockoutLacak(string $penghitung, string $kunci, string $kunciReservasi): void
    {
        try {
            GerbangMasuk::denganKunci($kunciReservasi, function () use ($penghitung, $kunci) {
                RateLimiter::clear($penghitung);
                RateLimiter::clear($kunci);
            });
        } catch (LockTimeoutException) {
            RateLimiter::clear($penghitung);
            RateLimiter::clear($kunci);
        }
    }

    /** Pesan lockout generik dengan sisa waktu kunci (menit, dibulatkan ke atas). */
    private function pesanLockoutLacak(int $sisaDetik): string
    {
        $menit = max(1, (int) ceil($sisaDetik / 60));

        return 'Terlalu banyak percobaan lacak untuk kode ini. Coba lagi setelah '.$menit.' menit.';
    }
}
