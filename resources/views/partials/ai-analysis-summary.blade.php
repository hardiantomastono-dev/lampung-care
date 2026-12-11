{{--
    Ringkasan "Hasil Analisis" (ZIP #68, Item 2) — versi RINGKAS,
    bukan duplikat kotak penuh (partials/ai-analysis-box).

    Dipasang di admin/reports/show.blade.php DI DALAM .lc-detail-grid,
    tepat sesudah judul laporan — supaya drawer detail (admin.js
    mengekstrak .lc-detail-grid) langsung menampilkannya di atas,
    tanpa admin harus menggulir ke kotak penuh di bawah.

    TIDAK PERNAH dipakai di view publik — hasil analisis hanya untuk
    admin. Logika badge mode sama seperti ai-analysis-box (H12-r06):
    ai_mode null → '—' (bukan "Mode Aturan").
--}}
@php
    $aiKategoriRingkasan = $report->aiCategory;
    $aiUrgensiRingkasan = \App\Models\Report::urgencyLabels()[$report->ai_urgency] ?? '—';
    $aiKelengkapanRingkasan = is_array($report->ai_completeness) ? $report->ai_completeness : [];
    $aiItemsRingkasan = is_array($aiKelengkapanRingkasan['items'] ?? null) ? $aiKelengkapanRingkasan['items'] : [];
    $aiLengkapRingkasan = collect($aiItemsRingkasan)->where('ok')->count();
@endphp
@if ($report->ai_analyzed_at)
    <section class="lc-ai-summary" aria-label="Ringkasan analisis">
        <div class="lc-ai-summary-head">
            <b>Hasil Analisis</b>
            <span class="lc-ai-conf">{{ $report->ai_mode === 'gemini' ? 'Dianalisis Gemini' : ($report->ai_mode === 'aturan' ? 'Mode Aturan' : '—') }}</span>
        </div>
        <dl class="lc-ai-summary-rows">
            <div class="lc-ai-summary-row"><dt>Kategori saran</dt><dd>{{ $aiKategoriRingkasan?->name ?? '—' }}</dd></div>
            <div class="lc-ai-summary-row"><dt>Urgensi saran</dt><dd>{{ $aiUrgensiRingkasan }}</dd></div>
            <div class="lc-ai-summary-row"><dt>Kelengkapan</dt><dd>{{ $aiItemsRingkasan !== [] ? $aiLengkapRingkasan.' / '.count($aiItemsRingkasan).' item lengkap' : '—' }}</dd></div>
        </dl>
        {{-- Hunt 27 B-r9: sama seperti kotak penuh — rekomendasi basi
             disembunyikan sesudah diteruskan/selesai/ditolak. --}}
        @if (in_array($report->status, [\App\Models\Report::STATUS_TERUSKAN, \App\Models\Report::STATUS_SELESAI, \App\Models\Report::STATUS_TOLAK], true) && $report->ai_recommendation)
            <p class="lc-ai-summary-rekom"><strong>Rekomendasi historis</strong> (tahap pemeriksaan awal; status sekarang: {{ \App\Models\Report::statusLabels()[$report->status] ?? $report->status }}): {{ \Illuminate\Support\Str::limit($report->ai_recommendation, 160) }}</p>
        @elseif ($report->ai_recommendation)
            <p class="lc-ai-summary-rekom">{{ \Illuminate\Support\Str::limit($report->ai_recommendation, 160) }}</p>
        @endif
        <p class="lc-ai-summary-link"><a href="{{ route('admin.reports.show', $report) }}#hasil-analisis-ai">Lihat analisis lengkap</a></p>
    </section>
@else
    <section class="lc-ai-summary lc-ai-summary--menunggu" aria-label="Ringkasan analisis">
        <p class="lc-ai-summary-menunggu"><b>Analisis — menunggu.</b> Laporan ini belum dianalisis.</p>
    </section>
@endif
