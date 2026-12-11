<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tautan konfirmasi ke alamat email admin BARU. Email admin BARU hanya diterapkan
 * sesudah tautan bertanda tangan di email ini diklik
 * (AdminController::konfirmasiEmailBaru, 60 menit, middleware 'signed'). */
class AdminEmailChangeConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $emailLama,
        public string $emailBaru,
        public string $tautan,
        public int $berlakuMenit,
    ) {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Konfirmasi Email Admin Baru — Lampung Care',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.admin-email-change-confirm',
            text: 'emails.admin-email-change-confirm-text',
            with: [
                'emailLama' => $this->emailLama,
                'emailBaru' => $this->emailBaru,
                'tautan' => $this->tautan,
                'berlakuMenit' => $this->berlakuMenit,
            ],
        );
    }
}
