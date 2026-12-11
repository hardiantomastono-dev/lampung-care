@extends('layouts.admin')

@section('title', 'Aspirasi Warga — Dashboard Admin Lampung Care')
@section('page-title', 'Aspirasi Warga')

@section('content')
    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Daftar aspirasi warga">
        <div class="lc-panel-head">
            <div>
                <h2>Daftar Aspirasi</h2>
                <p class="lc-panel-note">Aspirasi warga · terbaru dulu · termasuk laporan contoh berlabel DATA DEMO; tidak termasuk ditolak dan yang disembunyikan · klik judul untuk membuka detail</p>
            </div>
        </div>
        @include('partials.admin-filter', ['filterAction' => route('admin.aspirations.index'), 'searchLabel' => 'Cari aspirasi', 'daftarSubset' => true])

        @if ($reports->total() > 0)
            <p class="lc-count">Menampilkan <b>{{ $reports->firstItem() }}–{{ $reports->lastItem() }}</b> dari <b>{{ $reports->total() }}</b> aspirasi</p>
        @endif

        @if ($reports->isEmpty())
            {{-- H20-r22: bedakan kosong total vs filter tanpa hasil. --}}
            @if (! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['category_id']) || ! empty($filters['district_id'] ?? null))
                <p class="empty-state">Tidak ada aspirasi yang cocok dengan filter ini.</p>
            @else
                <p class="empty-state">Belum ada aspirasi warga yang tampil (laporan contoh, ditolak, dan yang disembunyikan tidak termasuk daftar ini).</p>
            @endif
        @else
            <ul class="lc-report-list">
                @foreach ($reports as $report)
                    <li class="lc-report-card">
                        <div class="lc-report-top">
                            <span class="track-code">{{ $report->tracking_code }}</span>
                            <span class="lc-kind-badge lc-kind-badge--aspirasi">Aspirasi</span>
                            <span class="lc-report-time" title="{{ $report->created_at->translatedFormat('d F Y, H:i') }} WIB">{{ $report->created_at->diffForHumans() }}</span>
                        </div>
                        <p class="lc-aspirasi-text">{{ $report->aspirasi }}</p>
                        <p class="lc-report-meta">
                            {{ $report->district?->name ?? '—' }}@if ($report->village), {{ $report->village->name }}@endif
                        </p>
                        <p class="lc-report-desc">{{ \Illuminate\Support\Str::limit($report->description, 140) }}</p>
                        @include('partials.report-chips', ['report' => $report, 'statusLabels' => $statusLabels])
                        <div class="lc-report-foot">
                            <span>{{ $report->namaPelaporUntuk(auth('admin')->user()) }} · {{ $report->waTersamarUntuk(auth('admin')->user()) }}</span>
                            <span>Dinas: {{ $report->dinasEfektif()?->name ?? '—' }}</span>
                            <span>{{ $report->supports_count }} dukungan</span>
                            <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">Buka Detail</a>
                        </div>
                    </li>
                @endforeach
            </ul>

            {{ $reports->links() }}
        @endif
    </section>
@endsection
