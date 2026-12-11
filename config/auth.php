<?php

use App\Models\User;

return [

    // Guard bawaan aplikasi.

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
    ],

    // Guard login: 'web' untuk warga, 'admin' untuk dasbor.

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        // Guard admin terpisah biar login dasbor tidak ikut login di situs publik.
        // Tabel/provider sama, kunci sesinya sendiri.
        'admin' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    // Sumber data user (Eloquent, model User).

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    // Broker password Laravel sengaja dihapus — reset kata sandi pakai OTP kustom (password_reset_otps).

    // Batas waktu konfirmasi kata sandi (detik).

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
