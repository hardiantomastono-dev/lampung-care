{{-- Tentang Lampung Care — teks PERSIS preview (v-tentang):
     3 paragraf + tombol Sampaikan Aspirasi dan Lihat Bantuan.
     Tombol Lihat Bantuan menaut ke halaman Bantuan sendiri
     (/bantuan, Tugas 3) — seksi Bantuan & Tanya Jawab sudah pindah
     ke sana, tidak lagi di halaman ini. --}}
@extends('layouts.app')

@section('title', 'Tentang Lampung Care — Lampung Care')

@section('content')
    <div class="v on pg" id="v-tentang">
        @include('partials.back-button', ['fallback' => route('home'), 'label' => 'Kembali ke Beranda'])
        <h1>Tentang Lampung Care</h1>
        <p class="lead">Lampung Care adalah platform aspirasi warga Lampung untuk melaporkan permasalahan di lingkungan sekitar — jalan rusak, jembatan, drainase, fasilitas pendidikan, dan lainnya — langsung dari HP atau komputer.</p>
        <p class="lead">Setiap laporan yang masuk akan dibaca dan diverifikasi; laporan yang lolos verifikasi disiapkan untuk diteruskan ke instansi terkait, misalnya Dinas PUPR, Dinas Pendidikan, atau PDAM/PLN, sesuai jenis masalahnya. Laporan yang tidak lolos verifikasi dapat ditolak. Pelapor menerima kode lacak untuk memantau status penanganannya lewat menu Lacak dalam 6 tahap: Laporan diterima, Menunggu verifikasi, Menunggu verifikasi admin, Disetujui admin untuk diteruskan, Menunggu diteruskan ke instansi, sampai Selesai.</p>
        <p class="lead">Laporan yang bersifat darurat — misalnya jalan tertutup total, banjir, atau bahaya keselamatan — dapat ditandai sebagai Laporan Darurat agar diprioritaskan. Bila ada laporan contoh yang tampil di halaman utama, laporan itu diberi label DATA DEMO. Angka statistik di Beranda, termasuk &ldquo;Total Laporan&rdquo;, menghitung laporan warga yang tidak ditolak (laporan Ditolak tidak dihitung); laporan yang disembunyikan admin dari daftar admin tetap dihitung, sama seperti kartu dan pinnya yang tetap tampil publik.</p>
        <p style="margin-top:20px"><a class="btn y" href="{{ route('reports.create') }}">Sampaikan Aspirasi</a> <a class="btn" href="{{ route('bantuan.index') }}">Lihat Bantuan</a></p>
    </div>
@endsection
