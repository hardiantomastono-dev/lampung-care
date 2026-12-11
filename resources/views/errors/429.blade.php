{{-- Terlalu banyak percobaan (429): throttle anti-abuse (lapor, lacak,
     login, dukung) dan lockout per kode (lacak/Riwayat, ZIP #34).
     Bila penguncian membawa pesan sendiri (mis. sisa waktu kunci),
     tampilkan pesan itu; bila tidak, pakai pesan umum di bawah.
     Waktu tunggu (hunt putaran 8 #18): JANGAN hardcode "satu menit"
     — throttle Lapor/Dukung 10/60 menit, sementara throttle lain
     1 menit. Bila exception membawa header Retry-After (dari
     middleware throttle), tampilkan durasi itu (detik/menit/jam);
     bila tidak ada, pakai pesan netral tanpa angka supaya tidak
     berbohong ke arah mana pun. --}}
@extends('layouts.app')

@section('title', 'Terlalu Banyak Percobaan — Lampung Care')

@section('content')
    @php
        $retryAfter = null;
        if (isset($exception) && method_exists($exception, 'getHeaders')) {
            $headers = $exception->getHeaders();
            if (isset($headers['Retry-After']) && is_numeric($headers['Retry-After'])) {
                $retryAfter = (int) $headers['Retry-After'];
            }
        }
        if ($retryAfter !== null && $retryAfter > 0) {
            if ($retryAfter >= 3600) {
                $jam = (int) ceil($retryAfter / 3600);
                $tunggu = $jam <= 1 ? 'sekitar satu jam' : 'sekitar ' . $jam . ' jam';
            } elseif ($retryAfter >= 60) {
                $menit = (int) ceil($retryAfter / 60);
                $tunggu = 'sekitar ' . $menit . ' menit';
            } else {
                $tunggu = 'sekitar ' . $retryAfter . ' detik';
            }
            $pesanUmum = 'Anda mengirim terlalu banyak permintaan dalam waktu singkat, jadi akses dibatasi sebentar untuk mencegah penyalahgunaan. Tunggu ' . $tunggu . ', lalu coba lagi.';
        } else {
            $pesanUmum = 'Anda mengirim terlalu banyak permintaan dalam waktu singkat, jadi akses dibatasi sebentar untuk mencegah penyalahgunaan. Tunggu hingga batas waktu berakhir, lalu coba lagi.';
        }
        $pesan = $pesanUmum;
        if (isset($exception)) {
            $pesanPengecualian = trim((string) $exception->getMessage());
            if ($pesanPengecualian !== '' && $pesanPengecualian !== 'Too Many Attempts.' && $pesanPengecualian !== 'Too Many Requests.') {
                $pesan = $pesanPengecualian;
            }
        }
    @endphp
    @include('partials.error-page', [
        'heading' => 'Terlalu Banyak Percobaan',
        'message' => $pesan,
        'buttons' => [],
    ])
@endsection
