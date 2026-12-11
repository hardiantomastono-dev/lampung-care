<?php

// Angka demo tampilan — satu-satunya tempatnya di file ini, ubah di sini saja lalu muat ulang.
// Laporan/cerita demo ada di DemoReportSeeder & DemoStorySeeder (dijalankan manual).
// Data asli tetap di database; dashboard admin memakai data asli.

return [

    // Statistik beranda versi demo — sudah tidak dipakai (beranda pakai hitungan asli),
    // disimpan buat jalur revert. Jangan hapus.
    'home_stats' => [
        'total' => ['nilai' => '248+'],
    ],

    // Angka hero dashboard versi demo — sudah tidak dipakai (hero pakai hitungan asli), disimpan buat jalur revert.
    // total_titik = jumlah laporan DemoReportSeeder.
    'admin_stats' => [
        'baru_hari_ini' => 2,
        'mendesak' => 3,
        'menunggu' => 0,
        'diteruskan' => 2,
        'selesai' => 2,
        'total_titik' => 8,
    ],

];
