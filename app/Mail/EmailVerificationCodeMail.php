<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Email berisi kode verifikasi email registrasi 6 digit. Email ini HANYA berisi
 * kode + masa berlakunya — tidak ada tautan verifikasi, tidak ada kata sandi, tidak
 * ada data lain. */
class EmailVerificationCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Batas tebakan salah sebelum kode hangus — dari config/otp.php,
     * sumber yang sama dengan yang ditegakkan server. */
    public int $maxAttempts;

    public function __construct(
        public string $kode,
        public int $expiresMinutes,
        ?int $maxAttempts = null,
    ) {
        $this->maxAttempts = max(1, $maxAttempts ?? (int) config('otp.max_attempts', 5));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode Verifikasi Email — Lampung Care',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.email-verification-code',
            text: 'emails.email-verification-code-text',
            with: [
                'kode' => $this->kode,
                'expiresMinutes' => $this->expiresMinutes,
                'maxAttempts' => $this->maxAttempts,
            ],
        );
    }
}
