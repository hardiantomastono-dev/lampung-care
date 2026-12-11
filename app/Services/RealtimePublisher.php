<?php

namespace App\Services;

use App\Models\Report;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ZIP #124: penerbit peristiwa real-time ke layanan Node.js
 * (node-realtime/server.js, Server-Sent Events).
 *
 * Laravel tetap backend utama. Kelas ini hanya mengirim "kabar
 * perubahan" (laporan baru / status berubah) ke Node lewat HTTP
 * lokal dengan token rahasia dari env REALTIME_TOKEN, supaya
 * dashboard admin berubah tanpa refresh.
 *
 * Aturan keras:
 * - Token kosong/pendek = fitur MATI total (tidak ada HTTP keluar),
 *   website berjalan persis seperti sebelumnya (polling 30 detik).
 * - Node mati/lambat/error TIDAK BOLEH menggagalkan alur apa pun:
 *   semua kegagalan ditelan (timeout pendek, catch semua).
 * - Payload TANPA data pribadi pelapor: hanya jenis peristiwa,
 *   public_id, judul, status, hitungan antrean, waktu. Nama/WA/
 *   kode lacak/deskripsi/foto tidak pernah dikirim.
 * - Token rahasia tidak pernah dikirim ke browser; browser hanya
 *   menerima tiket singkat bertanda tangan HMAC (5 menit) sesudah
 *   route admin memvalidasi sesi + peran.
 */
class RealtimePublisher
{
    public const JENIS_SAH = ['laporan_baru', 'status_berubah', 'agen_selesai'];

    public function aktif(): bool
    {
        $token = config('services.realtime.token');

        return is_string($token) && strlen($token) >= 16;
    }

    /** Terbitkan peristiwa untuk satu laporan. Selalu aman dipanggil. */
    public function terbitkan(string $jenis, Report $report): bool
    {
        return $this->terbitkanData($jenis, [
            'public_id' => $report->public_id,
            'judul' => $report->title,
            'status' => $report->status,
        ]);
    }

    /** @param array{public_id?: mixed, judul?: mixed, status?: mixed} $data */
    public function terbitkanData(string $jenis, array $data): bool
    {
        if (! $this->aktif() || ! in_array($jenis, self::JENIS_SAH, true)) {
            return false;
        }

        try {
            $antrean = null;
            try {
                $antrean = Report::hitungBadgeAntrean();
            } catch (\Throwable) {
                // Hitungan gagal bukan alasan membatalkan kabar.
            }

            $payload = [
                'jenis' => $jenis,
                'public_id' => is_string($data['public_id'] ?? null) ? Str::limit($data['public_id'], 64, '') : null,
                'judul' => is_string($data['judul'] ?? null) ? Str::limit($data['judul'], 120, '') : null,
                'status' => is_string($data['status'] ?? null) ? Str::limit($data['status'], 32, '') : null,
                'antrean' => $antrean,
                'waktu' => now()->toIso8601String(),
            ];

            $respons = Http::withHeaders([
                'X-Realtime-Token' => config('services.realtime.token'),
            ])
                ->acceptJson()
                ->connectTimeout(0.3)
                ->timeout(0.5)
                ->post(rtrim((string) config('services.realtime.node_url'), '/').'/publish', $payload);

            return $respons->successful();
        } catch (\Throwable) {
            // Node mati = dashboard kembali ke polling. Bukan error
            // untuk warga/admin; cukup catatan tanpa data pribadi.
            Log::warning('Peristiwa real-time tidak terkirim (Node mungkin mati); polling tetap jalan.', [
                'jenis' => $jenis,
            ]);

            return false;
        }
    }

    /**
     * Tiket langganan SSE untuk browser admin: base64url(JSON) + '.'
     * + base64url(HMAC-SHA256). Isinya hanya kemampuan + kedaluwarsa
     * — tanpa identitas/data pribadi. Node memverifikasi tanda
     * tangan dengan token rahasia yang sama.
     */
    public function tiket(): ?string
    {
        if (! $this->aktif()) {
            return null;
        }

        $muatan = self::base64Url(json_encode([
            'kemampuan' => 'laporan.antrean',
            'exp' => now()->addMinutes(5)->timestamp,
        ]));
        $tanda = self::base64Url(hash_hmac('sha256', $muatan, (string) config('services.realtime.token'), true));

        return $muatan.'.'.$tanda;
    }

    /** URL langganan SSE yang dibuka browser (Node langsung). */
    public function urlLangganan(): ?string
    {
        $tiket = $this->tiket();
        if ($tiket === null) {
            return null;
        }

        $dasar = config('services.realtime.public_url') ?: config('services.realtime.node_url');

        return rtrim((string) $dasar, '/').'/events?ticket='.urlencode($tiket);
    }

    /**
     * Origin publik Node untuk CSP connect-src (scheme://host:port
     * saja), atau null bila fitur mati / URL tidak sah. Tanpa ini
     * browser memblokir EventSource lintas-origin.
     */
    public function originPublik(): ?string
    {
        if (! $this->aktif()) {
            return null;
        }

        $dasar = config('services.realtime.public_url') ?: config('services.realtime.node_url');
        $bagian = is_string($dasar) ? parse_url($dasar) : false;

        if (! is_array($bagian)
            || ! in_array($bagian['scheme'] ?? null, ['http', 'https'], true)
            || ! is_string($bagian['host'] ?? null)
            || preg_match('/^[A-Za-z0-9.\-]+$/', $bagian['host']) !== 1) {
            return null;
        }

        return $bagian['scheme'].'://'.$bagian['host']
            .(isset($bagian['port']) ? ':'.$bagian['port'] : '');
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
