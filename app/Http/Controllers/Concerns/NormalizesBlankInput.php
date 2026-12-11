<?php

namespace App\Http\Controllers\Concerns;

/**
 * Normalisasi input teks kosong — dipakai bersama ReportController
 * (form laporan publik) dan AdminController (kelola laporan + cerita)
 * supaya string kosong / hanya spasi selalu disimpan sebagai null
 * (di admin tampil "Anonim", bukan string kosong).
 */
trait NormalizesBlankInput
{
    /** String kosong / hanya spasi menjadi null. */
    private function nullIfBlank(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
