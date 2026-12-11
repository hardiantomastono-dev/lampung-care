@extends('layouts.admin')

@section('title', 'Laporan Hari Ini — Dashboard Admin Lampung Care')
@section('page-title', 'Laporan Hari Ini')

@section('content')
    <p class="lc-page-sub">{{ now()->translatedFormat('l, d F Y') }} · Lampung Timur, Lampung</p>

    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Daftar laporan hari ini">
        <div class="lc-panel-head">
            <div>
                <h2>Laporan Hari Ini</h2>
                <p class="lc-panel-note">Hanya laporan yang masuk hari ini · tidak termasuk laporan contoh (DATA DEMO) dan yang disembunyikan @if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! auth('admin')->user()?->isSuperAdmin()) · cakupan Anda: diteruskan/selesai @endif · mendesak dulu, lalu terbaru</p>
            </div>
        </div>
        @include('partials.admin-filter', ['filterAction' => route('admin.reports.today'), 'searchLabel' => 'Cari laporan', 'daftarSubset' => true])

        @if ($reports->total() > 0)
            <p class="lc-count">Menampilkan <b>{{ $reports->firstItem() }}–{{ $reports->lastItem() }}</b> dari <b>{{ $reports->total() }}</b> laporan</p>
        @endif

        @if ($reports->isEmpty())
            {{-- H20-r22: bedakan kosong hari ini vs filter tanpa hasil. --}}
            {{-- Hunt 26 C-r03: pesan kosong menyebut cakupan Petugas. --}}
            @php
                $petugasHariIni = auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS
                    && ! auth('admin')->user()?->isSuperAdmin();
            @endphp
            @if (! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['category_id']) || ! empty($filters['district_id'] ?? null))
                <p class="empty-state">Tidak ada laporan hari ini yang cocok dengan filter ini{{ $petugasHariIni ? ' dalam cakupan Anda (diteruskan/selesai)' : '' }}.</p>
            @else
                <p class="empty-state">Belum ada laporan hari ini yang tampil (laporan contoh dan yang disembunyikan tidak termasuk daftar ini{{ $petugasHariIni ? '; cakupan Anda hanya laporan diteruskan/selesai' : '' }}).</p>
            @endif
        @else
            <ul class="lc-report-list">
                @foreach ($reports as $report)
                    <li class="lc-report-card">
                        <div class="lc-report-top">
                            <span class="track-code">{{ $report->tracking_code }}</span>
                            <span class="lc-kind-badge lc-kind-badge--laporan">Laporan</span>
                            <span class="lc-report-time" title="{{ $report->created_at->translatedFormat('d F Y, H:i') }} WIB">{{ $report->created_at->diffForHumans() }}</span>
                            @include('partials.report-hide-button', ['report' => $report])
                        </div>
                        <h3 class="lc-report-title">
                            <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">{{ $report->title }}</a>
                        </h3>
                        <p class="lc-report-meta">
                            {{ $report->district?->name ?? '—' }}@if ($report->village), {{ $report->village->name }}@endif
                        </p>
                        <p class="lc-report-desc">{{ \Illuminate\Support\Str::limit($report->description, 140) }}</p>
                        @include('partials.report-chips', ['report' => $report, 'statusLabels' => $statusLabels])
                        <div class="lc-report-foot">
                            <span>{{ $report->namaPelaporUntuk(auth('admin')->user()) }} · {{ $report->waTersamarUntuk(auth('admin')->user()) }}</span>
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
