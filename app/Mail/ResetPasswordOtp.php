<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Email berisi kode OTP reset kata sandi. Warga mengambil sendiri OTP-nya dari
 * Gmail mereka. Email ini HANYA berisi kode OTP + masa berlakunya — tidak ada
 * tautan reset, tidak ada kata sandi, tidak ada data lain. */
class ResetPasswordOtp extends Mailable
{
    use Queueable, SerializesModels;

    /** Batas tebakan salah sebelum kode hangus — dari config/otp.php,
     * sumber yang sama dengan yang ditegakkan server. */
    public int $maxAttempts;

    public function __construct(
        public string $otp,
        public int $expiresMinutes,
        ?int $maxAttempts = null,
    ) {
        $this->maxAttempts = max(1, $maxAttempts ?? (int) config('otp.max_attempts', 5));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode OTP Reset Kata Sandi — Lampung Care',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.reset-password-otp',
            text: 'emails.reset-password-otp-text',
            with: [
                'otp' => $this->otp,
                'expiresMinutes' => $this->expiresMinutes,
                'maxAttempts' => $this->maxAttempts,
            ],
        );
    }
}
