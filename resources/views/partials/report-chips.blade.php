{{-- Baris chip bawah kartu laporan/aspirasi (seperti demo): chip kategori
     netral + lencana status OUTLINE + lencana TERBARU (filled merah,
     Hunt 22 r22: hanya bila status baru_masuk DAN umur laporan
     < 48 jam — laporan baru_masuk lama tidak lagi disebut TERBARU,
     lencana statusnya tetap "Baru Masuk") +
     lencana MENDESAK (filled merah, bila urgency tinggi / darurat) +
     lencana DATA DEMO.
     Dipakai kartu dashboard, Laporan, Laporan Hari Ini, dan Aspirasi. --}}
<div class="lc-report-chips lc-status-{{ $report->status }}">
    <span class="lc-chip-cat">{{ $report->category?->name ?? '—' }}</span>
    @include('partials.status-badge', ['status' => $report->status, 'labels' => $statusLabels])
    @if ($report->status === \App\Models\Report::STATUS_BARU && $report->created_at !== null && $report->created_at->gt(now()->subHours(48)))
        <span class="lc-badge-terbaru">TERBARU</span>
    @endif
    @if ($report->urgencyOrDefault() === \App\Models\Report::URGENSI_TINGGI || $report->is_darurat)
        <span class="lc-badge-mendesak">MENDESAK</span>
    @endif
    {{-- ZIP #74 (SLA): lencana MENUMPUK — definisi SATU sumber lewat
         Report::isMenumpuk() (biasa 7 hari, darurat 3 hari, lihat
         config/sla.php). Jangan menulis ulang ambang di sini.
         Muncul di semua kartu yang memakai partial ini (dashboard,
         Laporan, Laporan Hari Ini, Aspirasi). --}}
    @if ($report->isMenumpuk())
        <span class="lc-badge-menumpuk">MENUMPUK</span>
    @endif
    @if ($report->isDemoEfektif())
        <span class="badge-demo">DATA DEMO</span>
    @endif
</div>
