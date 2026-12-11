<?php

namespace App\Services;

use App\Mail\ResetPasswordOtp;
use App\Models\PasswordResetOtp;
use App\Support\MailerAman;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Pengirim OTP reset lewat email. Gagal tertutup: mailer log di produksi ditolak
 * (OTP polos tidak boleh masuk laravel.log), OTP yatim dihapus, OTP tidak pernah
 * dicatat di log. */
class EmailOtpSender implements OtpSender
{
    public function send(string $whatsapp, string $otp, string $email): bool
    {
        if ($this->mailerLogDiProduction()) {
            // JANGAN kirim lewat mailer log di production: isi email (termasuk OTP
            // polos) akan tertulis ke laravel.log.
            Log::warning('OTP RESET KATA SANDI: ditolak — mailer efektif mengandung transport log/array di production', [
                'email' => $email,
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }

        try {
            Mail::to($email)->send(new ResetPasswordOtp(
                $otp,
                (int) config('otp.expires_minutes', 10),
            ));

            return true;
        } catch (\Throwable $e) {
            // Email gagal terkirim: gagal TERTUTUP — catat kegagalannya TANPA OTP,
            // hapus OTP yatim, kembalikan false.
            Log::warning('OTP RESET KATA SANDI: pengiriman email gagal', [
                'email' => $email,
                'jenis' => class_basename($e),
            ]);

            $this->hapusOtpYatim($email);

            return false;
        }
    }

    /** Mailer log aktif di production? Mailer 'log' menulis seluruh isi email ke
     * laravel.log — OTP polos ikut tertulis di sana. */
    private function mailerLogDiProduction(): bool
    {
        return MailerAman::ditolakDiProduction();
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
