<?php

return [

    // Disk penyimpanan bawaan.

    'default' => env('FILESYSTEM_DISK', 'local'),

    // Definisi disk yang tersedia (local/public/foto/s3).

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Foto laporan di disk privat, tidak ada URL publik /storage/... untuknya.
        // Satu-satunya jalan keluar route bergerbang status /foto-laporan/{public_id} (FotoLaporanController).
        // Foto cerita tetap di disk 'public'.
        'foto' => [
            'driver' => 'local',
            'root' => storage_path('app/private/foto'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    // Symlink storage:link (public/storage -> app/public).

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
