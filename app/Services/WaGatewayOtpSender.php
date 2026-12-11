<?php

namespace App\Services;

use App\Models\PasswordResetOtp;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Pengirim OTP lewat gateway WhatsApp eksternal. URL wajib https (selain itu gagal
 * tertutup), OTP tidak pernah dicatat di log, OTP yatim dihapus bila kirim gagal. */
class WaGatewayOtpSender implements OtpSender
{
    public function send(string $whatsapp, string $otp, string $email): bool
    {
        $url = (string) config('otp.wa_gateway.url', '');

        if ($url === '') {
            // Gateway belum dikonfigurasi: gagal TERTUTUP, bukan
            // jatuh ke log (dihapus ZIP #34 — OWASP #1).
            Log::warning('OTP RESET KATA SANDI: gateway WA belum dikonfigurasi', [
                'email' => $email,
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }

        // Skema URL diperiksa DI SINI, bukan di konstruktor (konstruktor yang
        // melempar membuat SEMUA route AuthController 500 — controller itu
        // meng-inject OtpSender di konstruktornya).
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            Log::warning('OTP RESET KATA SANDI: gateway WA menolak URL non-https', [
                'email' => $email,
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }

        try {
            // Payload generik; sesuaikan kunci 'target'/'message'
            // dengan format gateway yang dipakai (Fonnte memakai
            // target+message).
            $response = Http::timeout(10)
                ->withToken((string) config('otp.wa_gateway.token', ''))
                ->post($url, [
                    'target' => $whatsapp,
                    'message' => 'Kode OTP reset kata sandi Lampung Care Anda: '.$otp
                        .'. Kode berlaku '.config('otp.expires_minutes', 10)
                        .' menit sejak kode dibuat. Meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah '
                        .config('otp.max_attempts', 5)
                        .' kali salah memasukkan. Jangan berikan kode ini kepada siapa pun.',
                    'sender' => config('otp.wa_gateway.sender'),
                ]);
        } catch (\Throwable $e) {
            // Timeout / DNS gagal / koneksi putus: jangan biarkan jadi 500 — catat
            // TANPA OTP, hapus OTP yatim, kembalikan false supaya controller
            // menampilkan pesan ramah.
            Log::warning('OTP RESET KATA SANDI: gateway WA tidak terjangkau', [
                'email' => $email,
                'jenis' => class_basename($e),
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }

        if (! $response->successful()) {
            // Gateway gagal: catat TANPA OTP, hapus OTP yatim,
            // kembalikan false. TIDAK ada fallback ke log.
            Log::warning('OTP RESET KATA SANDI: gateway WA gagal', [
                'email' => $email,
                'status' => $response->status(),
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }

        return true;
    }

    /** Hapus OTP yang sudah dibuat controller tapi tidak pernah terkirim — supaya
     * tidak jadi OTP yatim yang membakar satu hit rate-limit. */
    private function hapusOtpYatim(string $email): void
    {
        PasswordResetOtp::where('email', $email)
            ->whereNull('used_at')
            ->delete();
    }
}
