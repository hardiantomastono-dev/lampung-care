<?php

// Ambang laporan 'menumpuk': masih menunggu dan umurnya mencapai ambang ini (inklusif).
// Satu-satunya sumber ambang — jangan tulis angka 7/3 di tempat lain; ubah di sini/env saja.
// Laporan diteruskan/selesai/ditolak tidak pernah menumpuk.
return [
    // Ambang laporan biasa (hari), env SLA_HARI_NORMAL.
    'hari_normal' => (int) env('SLA_HARI_NORMAL', 7),

    // Ambang laporan darurat/urgensi tinggi (hari), env SLA_HARI_DARURAT.
    'hari_darurat' => (int) env('SLA_HARI_DARURAT', 3),
];
