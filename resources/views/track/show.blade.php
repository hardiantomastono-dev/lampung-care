{{-- Hasil lacak — TIDAK ADA di preview; dibangun dalam bahasa visual
     preview (.pg, kartu putih, pil .badge, tahapan 6 langkah). Tanpa data
     pelapor. Isi detailnya di partials/track-detail (dipakai bersama
     Riwayat Saya). --}}
@extends('layouts.app')

@section('title', 'Status Laporan — Lampung Care')

@section('content')
    <div class="v on pg" id="v-lacak-hasil">
        @include('partials.back-button', ['fallback' => route('track.index'), 'label' => 'Kembali ke Lacak'])
        <h2>Status Laporan</h2>
        <p class="lead">Kode lacak: <span class="track-code">{{ $report->tracking_code }}</span>
            <button type="button" class="btn btn-sm track-copy-btn" data-copy="{{ $report->tracking_code }}" aria-live="polite">Salin Kode</button>
        </p>

        @if (session('success'))
            <p class="flash flash-ok">{{ session('success') }}</p>
        @endif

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
        ])
    </div>
@endsection
