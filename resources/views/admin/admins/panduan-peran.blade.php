{{-- Panduan Peran (ZIP #134): halaman khusus penjelasan peran staf.
     Dipindah dari Kelola Admin (11 Des 07:36) supaya daftar peran
     tidak menumpuk panjang di atas tabel — di sana tinggal satu
     baris + tautan ke halaman ini. Teks per peran SINGKAT, padat,
     jelas; isinya sama dengan ringkasan lama di Kelola Admin
     (tidak ada peran yang berubah). --}}
@extends('layouts.admin')

@section('title', 'Panduan Peran — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p><a class="btn btn-secondary js-back" href="{{ route('admin.admins.index') }}">← Kembali ke Kelola Admin</a></p>
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> <a href="{{ route('admin.admins.index') }}">Kelola Admin</a> <span aria-hidden="true">/</span> Panduan Peran</p>
            <h1>Panduan Peran</h1>
            <p>Peran membatasi akses beneran — bukan sekadar label. Tiap peran hanya bisa memakai menu dan tombol yang sesuai perannya.</p>
        </div>

        <section class="section">
            <ul class="lc-peran-ringkas">
                <li><strong>Admin Utama</strong> — akses penuh, satu-satunya yang bisa Kelola Admin.</li>
                <li><strong>Admin</strong> — kelola laporan, cerita, pengumuman, pengaturan, audit, surat pengantar. Tidak bisa Kelola Admin.</li>
                <li><strong>Moderator</strong> — periksa/setujui/tolak/teruskan laporan, ekspor CSV, terbitkan cerita. Tidak bisa hapus permanen, pengaturan, audit, Kelola Admin.</li>
                <li><strong>Petugas Lapangan</strong> — laporan diteruskan/selesai cakupannya, tandai selesai, hubungi pelapor via WhatsApp.</li>
                <li><strong>Pengamat</strong> — hanya melihat, termasuk Riwayat Audit. Tidak mengubah data.</li>
                <li>Semua peran bisa mengubah profilnya sendiri di Pengaturan.</li>
            </ul>
            <p><a class="btn btn-secondary" href="{{ route('admin.admins.index') }}">Kembali ke Kelola Admin</a></p>
        </section>
    </div>
@endsection
