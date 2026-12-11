<?php

// OTP reset kata sandi + kode verifikasi email registrasi (satu sumber angka di file ini).
// Kanal bawaan email via Gmail SMTP; wa-gateway hanya opsi, driver 'log' sudah dihapus.
// Jangan hardcode URL/token gateway di kode.

return [
    // email | wa-gateway
    'driver' => env('OTP_DRIVER', 'email'),

    // Panjang kode (digit) — dibaca saat generate dan validasi, ubah di sini saja.
    'length' => 6,

    // Masa berlaku OTP (menit).
    'expires_minutes' => 10,

    // Maks. tebakan OTP salah sebelum OTP hangus.
    'max_attempts' => 5,

    // Lantai waktu respons anti-tebak-email-terdaftar: kedua cabang dipad ke total ini (SMTP Gmail ±1-3 detik).
    // Cabang tidak-cocok mengirim email decoy biar sama-sama satu round-trip SMTP (lihat AuthController).
    // 0 = mati, hanya buat tes lokal — jangan 0 di produksi.
    'timing_delay_ms' => (int) env('OTP_TIMING_DELAY_MS', 2500),

    // Maks. permintaan OTP per email per jam — satu-satunya sumber batas ini, dibaca AuthController.
    'max_requests_per_hour' => 10,

    'wa_gateway' => [
        'url' => env('WA_GATEWAY_URL'),
        'token' => env('WA_GATEWAY_TOKEN'),
        'sender' => env('WA_GATEWAY_SENDER'),
    ],
];
