{{-- Halaman 403 tiga jenis (H20-M9 + Hunt 21 r17):
     1) Bukan admin (EnsureAdmin / redirectGuestsTo ZIP #104):
        pesan apa adanya + tombol Kembali ke Beranda — warga yang
        membuka Dashboard tidak dibilang membuka tautan kedaluwarsa,
        dan tombolnya tidak memantul ke Dashboard lagi.
     2) Otorisasi peran (EnsurePeran/EnsureSuperAdmin/controller):
        tampilkan pesan middleware apa adanya + tombol Kembali ke
        Dashboard — staf tidak dibilang membuka tautan kedaluwarsa.
     3) Tautan bertanda tangan kedaluwarsa/rusak (middleware
        'signed' — satu-satunya route bertanda tangan adalah
        konfirmasi ganti email admin): arahkan ke Pengaturan
        untuk minta tautan baru (Hunt 23 S4), BUKAN verifikasi
        email warga. Dibedakan dari pesan exception: pesan
        otorisasi aplikasi berbahasa Indonesia yang dikenal di
        bawah; 'Invalid signature.' dan pesan lain = tautan. --}}
@extends('layouts.app')

@section('title', 'Akses Ditolak — Lampung Care')

@section('content')
    @php
        $pesan403 = isset($exception) ? (string) $exception->getMessage() : '';
        $bukanAdmin = str_starts_with($pesan403, 'Anda tidak memiliki akses ke Dashboard Admin');
        $otorisasiPeran = str_starts_with($pesan403, 'Peran Anda')
            || str_starts_with($pesan403, 'Halaman Kelola Admin khusus')
            || str_starts_with($pesan403, 'Petugas Lapangan hanya');
    @endphp
    @if ($bukanAdmin)
        @include('partials.error-page', [
            'heading' => 'Akses Ditolak',
            'message' => $pesan403,
            {{-- Hunt 24 C-r06: tombol primer partial sudah Beranda —
                 jangan tambah tombol Beranda kedua yang sama persis. --}}
            'buttons' => [],
        ])
    @elseif ($otorisasiPeran)
        @include('partials.error-page', [
            'heading' => 'Akses Ditolak',
            'message' => $pesan403,
            'buttons' => [['route' => 'admin.dashboard', 'label' => 'Kembali ke Dashboard', 'class' => 'btn btn-secondary']],
        ])
    @else
        @include('partials.error-page', [
            'heading' => 'Tautan Ini Sudah Tidak Berlaku',
            'message' => 'Maaf, tautan konfirmasi ganti email admin yang Anda buka sudah kedaluwarsa atau rusak. Masuk dulu sebagai admin yang sama di browser ini, lalu buka Pengaturan dan minta tautan konfirmasi baru dari sana.',
            'buttons' => [['route' => 'admin.settings', 'label' => 'Buka Pengaturan Admin (minta tautan baru)', 'class' => 'btn btn-secondary']],
        ])
    @endif
@endsection
