{{-- Sesi kedaluwarsa / token CSRF tidak valid (419): terjadi bila form
     dibiarkan terbuka terlalu lama lalu dikirim. Hunt 23 r05: tombol
     mengikuti asal form — asal admin hanya Masuk Admin, asal warga
     diarahkan kembali ke Masuk warga (bukan Laporkan Masalah /
     Masuk Admin untuk semua orang). Asal dibaca dari path request
     yang kedaluwarsa itu sendiri. --}}
@extends('layouts.app')

@section('title', 'Sesi Kedaluwarsa — Lampung Care')

@section('content')
    @php
        // Hunt 25 B-r11/C-r06: SATU peta di App\Support\Tombol419 —
        // handler meneruskan $tombol419; render langsung memakai
        // peta yang sama, bukan salinan lokal yang bisa selisih.
        $tombol419 = $tombol419 ?? \App\Support\Tombol419::tombol(request()->path());
    @endphp
    @include('partials.error-page', [
        'heading' => 'Sesi Anda Kedaluwarsa',
        'message' => 'Halaman ini sudah terbuka terlalu lama sehingga pengaman formnya kedaluwarsa. Muat ulang halaman asal form Anda, lalu kirim lagi formnya — data yang sudah diisi mungkin perlu diisi ulang.',
        'buttons' => $tombol419,
    ])
@endsection
