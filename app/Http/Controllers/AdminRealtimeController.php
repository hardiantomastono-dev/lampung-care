<?php

namespace App\Http\Controllers;

use App\Services\RealtimePublisher;
use Illuminate\Http\JsonResponse;

/**
 * ZIP #124: tiket langganan real-time (SSE Node.js) untuk browser
 * admin. Route-nya terproteksi sesi admin + peran laporan.antrean
 * (sama seperti badge/toast antrean) — publik dan peran tanpa hak
 * antrean tidak pernah menerima tiket, jadi data peristiwa tidak
 * terbuka ke publik. Tiket berumur 5 menit, isinya hanya kemampuan
 * + kedaluwarsa; token rahasia Node tidak pernah ke browser.
 *
 * Kenapa bukan proxy SSE lewat PHP: server PHP bawaan di Windows
 * satu worker — satu koneksi SSE yang ditahan PHP akan memblokir
 * seluruh website. Browser menyambung langsung ke Node dengan
 * tiket ini; Node memverifikasi tanda tangannya.
 *
 * Fitur mati (token kosong) = {aktif: false}, JS tetap polling.
 */
class AdminRealtimeController extends Controller
{
    public function tiket(RealtimePublisher $publisher): JsonResponse
    {
        $staf = auth('admin')->user();
        if ($staf === null || ! $staf->boleh('laporan.antrean')) {
            return response()->json(['aktif' => false], 403);
        }

        $url = $publisher->urlLangganan();
        if ($url === null) {
            return response()->json(['aktif' => false]);
        }

        return response()->json(['aktif' => true, 'url' => $url]);
    }
}
