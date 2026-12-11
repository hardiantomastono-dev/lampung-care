{{-- Halaman ramah untuk laporan DITOLAK yang dibuka lewat tautan
     publik (S-03): tautan bagikan WhatsApp yang sudah tersebar
     tidak boleh berakhir di 404. Halaman ini SENGAJA tidak menerima
     data laporan apa pun — tanpa judul, deskripsi, foto, nama
     pelapor, nomor WA, maupun alasan penolakan — supaya isi laporan
     yang ditolak tidak bocor lewat tautan publik. --}}
@extends('layouts.app')

@section('title', 'Laporan Tidak Dapat Ditampilkan — Lampung Care')

@section('content')
    <div class="v on pg" id="v-detail-ditolak">
        @include('partials.back-button', ['fallback' => route('reports.index'), 'label' => 'Kembali ke Permasalahan'])
        <p class="breadcrumb"><a href="{{ route('reports.index') }}">Permasalahan</a> <span aria-hidden="true">/</span> Detail Laporan</p>
        <h1>Laporan Tidak Dapat Ditampilkan</h1>
        <p class="lead">Laporan ini sudah ditolak setelah diperiksa dan tidak dapat ditampilkan.</p>
        <p>Kemungkinan laporan ini tidak memenuhi ketentuan — misalnya foto tidak jelas atau penjelasan kurang lengkap. Silakan lihat laporan lain yang masih ditampilkan, atau kirim laporan baru dengan foto dan penjelasan yang lebih lengkap bila masalahnya masih terjadi.</p>
        <p>
            <a class="btn y" href="{{ route('reports.index') }}">Lihat Permasalahan Lain</a>
            <a class="btn" href="{{ route('reports.create') }}">Kirim Laporan Baru</a>
        </p>
        <p class="hint">Lampung Care adalah inisiatif siswa, bukan website resmi pemerintah.</p>
    </div>
@endsection
