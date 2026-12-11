{{-- Lacak Status Laporan — disamakan dengan preview (v-lacak):
     judul "Lacak Laporan", label "Kode laporan", tombol
     "Lacak Laporan". Form POST (H12-r18): kode lacak TIDAK boleh
     masuk query string ?kode=...; JS (app.js) mengarahkan ke
     /lacak/{kode}, tanpa JS form POST ke track.submit lalu server
     mengalihkan ke /lacak/{kode}. --}}
@extends('layouts.app')

@section('title', 'Lacak Laporan — Lampung Care')

@section('content')
    <div class="v on pg" id="v-lacak">
        <h2>Lacak Laporan</h2>
        <p class="lead">Masukkan kode laporan yang Anda terima setelah mengirim laporan (contoh: LC-AB12CD34) untuk melihat status penanganannya.</p>

        {{-- Pesan sesudah kode lacak tidak ditemukan (TrackController):
             pola yang sama dengan riwayat/index — .flash/.flash-rejected. --}}
        @if (session('error'))
            <p class="flash flash-rejected" role="alert">{{ session('error') }}</p>
        @endif

        <form class="fm" method="POST" action="{{ route('track.submit') }}" id="track-form" novalidate>
            @csrf
            <label>
                Kode laporan
                <input type="text" id="kode" name="kode" value="{{ old('kode') }}" required minlength="11" maxlength="11" pattern="[Ll][Cc]-[A-Za-z0-9]{8}" placeholder="LC-XXXXXXXX" autocomplete="off">
                <span class="hint">Kode lacak Anda terima setelah mengirim laporan — contoh: LC-AB12CD34.</span>
            </label>
            <div class="form-actions">
                <button class="btn y" type="submit">Lacak Laporan</button>
            </div>
        </form>

        <p class="hint form-followup">Punya nomor WhatsApp yang dipakai saat melapor? Lihat laporan Anda di <a href="{{ route('riwayat.index') }}"><b>Riwayat Saya</b></a>.</p>
    </div>
@endsection
