<?php

namespace App\Services;

/** Kontrak pengiriman OTP reset kata sandi. Pengiriman gagal harus tertutup: OTP
 * tidak bocor ke log/mana pun dan OTP yatim di database dihapus sender. */
interface OtpSender
{
    /** Kirim OTP ke email akun. $otp polos jangan disimpan/dicatat di mana pun
     * selain pengiriman ini. Return false bila gagal (tertutup, OTP yatim sudah
     * dihapus). */
    public function send(string $whatsapp, string $otp, string $email): bool;
}
