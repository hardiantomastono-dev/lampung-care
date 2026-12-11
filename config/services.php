<?php

return [

    // Kredensial layanan pihak ketiga, semuanya dibaca dari env.

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Real-time Node.js (ZIP #124): token rahasia bersama Laravel <-> Node,
    // HANYA dari env REALTIME_TOKEN. Kosong = fitur mati, polling tetap jalan.
    // node_url = alamat Node dari sisi Laravel; public_url = alamat Node dari
    // sisi browser (kosong = sama dengan node_url, cukup untuk laptop).
    'realtime' => [
        'token' => env('REALTIME_TOKEN'),
        'node_url' => env('REALTIME_NODE_URL', 'http://127.0.0.1:3001'),
        'public_url' => env('REALTIME_PUBLIC_URL'),
    ],

    // Gemini Agen AI: kunci HANYA dari env GEMINI_API_KEY, bukan tabel settings.
    // Tanpa kunci agen tetap jalan Mode Aturan.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.0-flash'),
    ],

];
