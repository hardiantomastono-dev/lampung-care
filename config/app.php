<?php

return [

    // Nama aplikasi, tampil di notifikasi/UI.

    'name' => env('APP_NAME', 'Laravel'),

    // Environment aplikasi (production/local), diatur dari .env.

    'env' => env('APP_ENV', 'production'),

    // Debug: true hanya di lokal; di produksi wajib false biar error tidak membocorkan isi aplikasi.

    'debug' => (bool) env('APP_DEBUG', false),

    // URL aplikasi, dipakai Artisan untuk membuat URL.

    'url' => env('APP_URL', 'http://localhost'),

    // Zona waktu aplikasi.

    'timezone' => 'Asia/Jakarta',

    // Bahasa aplikasi.

    // Sengaja hardcode 'id', jangan baca env — .env pernah berisi 'en' dan fallback jatuh ke Inggris.
    'locale' => 'id',

    'fallback_locale' => 'id',

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    // Kunci enkripsi dari APP_KEY. JANGAN diganti sembarangan: data terenkripsi lama jadi tidak terbaca.

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    // Driver maintenance mode: file/cache/array.

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
