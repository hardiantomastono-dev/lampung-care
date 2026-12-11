<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Pengirim OTP default: tulis OTP ke log Laravel (bug A3, 2026-12-06).
 *
 * JUJUR SOAL KANAL: tanpa gateway WA, OTP tidak bisa sampai ke
 * warga lewat WhatsApp — sama seperti email hari ini (mailer 'log'),
 * OTP tercatat di log aplikasi dan operator/admin yang membacanya
 * yang meneruskannya ke warga. Ini SATU-SATUNYA tempat OTP polos
 * boleh masuk log; jangan log OTP di tempat lain.
 */
class LogOtpSender implements OtpSender
{
    public function send(string $whatsapp, string $otp, string $email): void
    {
        // Nomor disamarkan sebagian (5 digit awal + **** + 5 digit
        // akhir, pola waTersamar) — OTP-nya sendiri memang harus
        // terbaca di log, karena log adalah kanal pengirimannya.
        $tersamar = strlen($whatsapp) >= 11
            ? substr($whatsapp, 0, 5).'****'.substr($whatsapp, -5)
            : '****';

        Log::info('OTP RESET KATA SANDI (driver log — tanpa gateway WA, OTP hanya tercatat di sini)', [
            'email' => $email,
            'whatsapp_tersamar' => $tersamar,
            'otp' => $otp,
            'berlaku_menit' => config('otp.expires_minutes', 10),
        ]);
    }
}
