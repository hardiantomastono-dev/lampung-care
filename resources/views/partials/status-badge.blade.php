@php
    $badgeClass = match ($status) {
        // 'diperiksa_ai' tampil publik sebagai "Menunggu Verifikasi" — keadaan
        // MENUNGGU, jadi pil EMAS seperti "Baru Masuk" (sesuai referensi).
        // 'diteruskan' tampil sebagai "Diteruskan" (label publik dari
        // Report::publicStatusLabels() — BUKAN "Dalam Proses") dengan
        // pil kuning pucat (badge--proses) — warnanya disamakan dengan
        // pin peta kuning #eab308 (Report::mapMarkerColor 'proses',
        // S-02), bukan biru lagi.
        'menunggu_admin', 'baru_masuk', 'diperiksa_ai' => 'badge badge--menunggu',
        'diteruskan' => 'badge badge--proses',
        'selesai' => 'badge badge--selesai',
        'ditolak' => 'badge badge--ditolak',
        default => 'badge',
    };
@endphp
<span class="{{ $badgeClass }}">{{ $labels[$status] ?? $status }}</span>
