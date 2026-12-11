{{-- Halaman tidak ditemukan (404): ramah + berbahasa Indonesia, bukan
     halaman error mentah Laravel. Dipakai mis. saat kode lacak salah
     format / laporan tidak ada — status 404-nya tetap (jangan diubah:
     test TrackTest menegaskan 404 untuk kode yang tidak ada). --}}
@extends('layouts.app')

@section('title', 'Halaman Tidak Ditemukan — Lampung Care')

@section('content')
    @php($tamu404 = ! auth('web')->check() && ! auth('admin')->check())
    @include('partials.error-page', [
        'heading' => 'Halaman Tidak Ditemukan',
        'message' => 'Maaf, halaman yang Anda cari tidak ada atau sudah dipindahkan. Periksa kembali alamatnya, atau kembali ke beranda.',
        'berandaLabel' => $tamu404 ? 'Kembali ke Beranda (wajib masuk)' : 'Kembali ke Beranda',
        'buttons' => [['route' => 'track.index', 'label' => $tamu404 ? 'Lacak Laporan (wajib masuk)' : 'Lacak Laporan', 'class' => 'btn btn-secondary']],
    ])
@endsection
