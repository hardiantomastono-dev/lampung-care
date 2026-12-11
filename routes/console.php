<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retensi jejak audit: hapus entri admin_audit_logs yang lebih tua dari 90 hari, sekali
// sehari.
Schedule::command('audit-log:prune')->daily();

// Jadwal harian: bersihkan foto yatim + checkpoint WAL SQLite. Analisis AI yang tertunda
// cukup mingguan (menghemat kuota Gemini; laporan baru sudah dianalisis langsung).
Schedule::command('foto:bersihkan-yatim')->daily();
Schedule::command('db:checkpoint')->daily();
Schedule::command('ai:analisis-tertunda')->weekly();
