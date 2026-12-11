<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Pemberitahuan ke alamat email admin LAMA bahwa ada permintaan ganti email. Email
 * ini HANYA pemberitahuan: tidak ada tautan, tidak ada aksi — email lama tetap
 * aktif sampai tautan konfirmasi di email baru diklik. */
class AdminEmailChangeRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $emailLama,
        public string $emailBaru,
    ) {
        //
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Permintaan Ganti Email Admin — Lampung Care',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.admin-email-change-requested',
            text: 'emails.admin-email-change-requested-text',
            with: [
                'emailLama' => $this->emailLama,
                'emailBaru' => $this->emailBaru,
            ],
        );
    }
}
