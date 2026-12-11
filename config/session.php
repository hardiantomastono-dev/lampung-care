<?php

use Illuminate\Support\Str;

return [

    // Driver sesi bawaan (database).

    'driver' => env('SESSION_DRIVER', 'database'),

    // Umur sesi idle sebelum kedaluwarsa (menit).

    'lifetime' => (int) env('SESSION_LIFETIME', 120),

    // Sesi berakhir saat browser ditutup — sengaja hardcode true biar tidak bisa dimatikan diam-diam lewat .env.
    // Berlaku semua guard (satu cookie sesi bersama); tidak ada remember-me yang terganggu.
    // Batas idle 'lifetime' tetap berlaku selama browser terbuka.

    'expire_on_close' => true,

    // Data sesi dienkripsi sebelum disimpan.

    'encrypt' => env('SESSION_ENCRYPT', true),

    // Lokasi file sesi (driver file).

    'files' => storage_path('framework/sessions'),

    // Koneksi database/redis untuk sesi.

    'connection' => env('SESSION_CONNECTION'),

    // Tabel sesi (driver database).

    'table' => env('SESSION_TABLE', 'sessions'),

    // Cache store untuk sesi (driver memcached/redis/dynamodb).

    'store' => env('SESSION_STORE'),

    // Session blocking: POST paralel satu sesi diserialkan biar captcha tidak bisa dipakai dua kali; yang menunggu kelamaan kena 429.
    // 'block' cuma saklar (0 = mati darurat); durasi diatur block_lock_seconds + block_wait_seconds.
    // Wajib uji dua tab manual sebelum deploy.

    'block' => (int) env('SESSION_BLOCK', 10),

    'block_lock_seconds' => (int) env('SESSION_BLOCK_LOCK_SECONDS', 30),

    'block_wait_seconds' => (int) env('SESSION_BLOCK_WAIT_SECONDS', 15),

    // Peluang sweeping sesi kedaluwarsa (2 dari 100 request).

    'lottery' => [2, 100],

    // Nama cookie sesi.

    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),

    // Path cookie sesi.

    'path' => env('SESSION_PATH', '/'),

    // Domain cookie sesi.

    'domain' => env('SESSION_DOMAIN'),

    // Cookie Secure mengikuti APP_URL (https = Secure). Di balik proxy HTTPS set SESSION_SECURE_COOKIE=true eksplisit.
    // JANGAN aktifkan di lokal http — cookie Secure tidak dikirim lewat HTTP, login rusak.

    'secure' => env('SESSION_SECURE_COOKIE', str_starts_with((string) env('APP_URL', ''), 'https://')),

    // Cookie tidak bisa diakses JavaScript. Jangan dimatikan.

    'http_only' => env('SESSION_HTTP_ONLY', true),

    // Atribut Same-Site cookie sesi.

    'same_site' => env('SESSION_SAME_SITE', 'lax'),

    // Cookie partitioned (butuh secure + same_site none).

    'partitioned' => env('SESSION_PARTITIONED_COOKIE', false),

    // Serialisasi sesi JSON — jangan 'php' (rawan gadget chain kalau APP_KEY bocor).

    'serialization' => 'json',

];
