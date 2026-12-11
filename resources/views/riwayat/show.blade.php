{{-- Riwayat Saya — hasil (Tugas 2): satu laporan milik pelapor yang
     sudah terverifikasi (kode + WA). Isi detailnya sama dengan halaman
     lacak (partials/track-detail); bedanya, nomor WhatsApp tampil
     TERSAMAR (5+****+5). Nama pelapor dan alamat detail TETAP tidak
     tampil — sama seperti halaman lacak. --}}
@extends('layouts.app')

@section('title', 'Riwayat Laporan ' . $report->tracking_code . ' — Lampung Care')

@section('content')
    <div class="v on pg" id="v-riwayat-hasil">
        @include('partials.back-button', ['fallback' => route('riwayat.index'), 'label' => 'Kembali ke Riwayat Saya'])
        <h2>Riwayat Saya</h2>
        <p class="lead">Kode lacak: <span class="track-code">{{ $report->tracking_code }}</span></p>

        @include('partials.track-qr', ['qrDataUri' => $qrDataUri ?? null, 'code' => $report->tracking_code])

        @if ($report->isDemoEfektif())
            <p class="flash flash-demo">Ini laporan contoh (DATA DEMO) — bukan laporan asli.</p>
        @endif

        @if ($report->status === \App\Models\Report::STATUS_TOLAK)
            <p class="flash flash-rejected">Laporan ini ditolak setelah diperiksa. Silakan kirim laporan baru dengan foto dan penjelasan yang lebih lengkap bila masalahnya masih terjadi.</p>
        @endif

        @include('partials.track-detail', [
            'report' => $report,
            'histories' => $histories,
            'statusLabels' => $statusLabels,
            'stages' => $stages,
            'waTersamar' => $waTersamar,
            // Pelapor TERVERIFIKASI (kode + WA) tetap melihat foto +
            // deskripsi laporannya SENDIRI meski belum disetujui —
            // penyembunyian opsi 1 hanya untuk publik, bukan pemilik.
            'tampilkanKontenPenuh' => true,
        ])
    </div>
@endsection
