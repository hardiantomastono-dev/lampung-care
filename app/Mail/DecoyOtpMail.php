<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Email decoy anti-oracle-timing: dikirim ke alamat pengirim sendiri, tidak pernah
 * ke peminta, supaya respons tidak membocorkan akun ada/tidak. Subjek bertanda
 * [DECOY]. */
class DecoyOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[DECOY] Permintaan kode OTP — Lampung Care',
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'emails.decoy-otp',
            text: 'emails.decoy-otp-text',
        );
    }
}
