{{-- Kesalahan server (500): jangan tampilkan detail teknis ke pengguna.
     Minta pengguna mencoba lagi nanti; bila terus terjadi, laporkan ke
     pengelola. --}}
@extends('layouts.app')

@section('title', 'Terjadi Kesalahan — Lampung Care')

@section('content')
    @include('partials.error-page', [
        'heading' => 'Maaf, Terjadi Kesalahan',
        'message' => 'Server kami mengalami gangguan sesaat. Coba muat ulang halaman ini beberapa saat lagi. Bila kesalahan terus terjadi, silakan kembali nanti.',
        'buttons' => [],
    ])
@endsection
