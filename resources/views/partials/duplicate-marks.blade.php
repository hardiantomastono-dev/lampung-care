{{--
    Bagian "Laporan Mirip" (ZIP #122) di kotak admin Hasil Analisis.

    Tanda laporan kemungkinan ganda dari analisis agen: tautan ke
    laporan mirip + alasan kemiripan bahasa manusia. Keputusan
    abaikan/gabungkan hanya untuk peran laporan.kelola
    (Admin/Moderator/Admin Utama); Pengamat hanya melihat,
    Petugas Lapangan hanya melihat pasangan yang sudah
    diteruskan/selesai (cakupan perannya) — pasangan di luar
    cakupan tidak ditampilkan judul/tautan/alasannya.
    TIDAK PERNAH dipakai di view publik mana pun.
--}}
@php
    $stafMirip = auth('admin')->user();
    $tandaMiripSemua = $report->duplicateMarks()
        ->with(['duplicateReport:id,title,tracking_code,status', 'decidedBy:id,name'])
        ->get()
        ->concat($report->duplicateMarksDari()
            ->with(['report:id,title,tracking_code,status', 'decidedBy:id,name'])
            ->get())
        ->unique('id')
        ->sortByDesc('skor')
        ->values();
    $petugasMirip = $stafMirip !== null
        && $stafMirip->peranEfektif() === \App\Models\User::PERAN_PETUGAS;
    $tandaMirip = $tandaMiripSemua->filter(function ($tanda) use ($report, $petugasMirip) {
        $lain = $tanda->laporanLain($report);
        if ($lain === null) {
            return false;
        }
        // Petugas hanya membuka laporan diteruskan/selesai —
        // pasangan di luar itu tidak bocor judul/tautan/alasannya.
        return ! $petugasMirip
            || in_array($lain->status, [\App\Models\Report::STATUS_TERUSKAN, \App\Models\Report::STATUS_SELESAI], true);
    })->values();
    $tandaDiLuarCakupan = $tandaMiripSemua->count() - $tandaMirip->count();
    $sudahDicekMirip = collect(is_array($report->ai_trace) ? ($report->ai_trace['langkah'] ?? []) : [])
        ->contains(fn ($langkah) => ($langkah['tool'] ?? null) === 'duplikat');
    $bolehPutuskanMirip = $stafMirip !== null && $stafMirip->boleh('laporan.kelola');
@endphp
<p class="lc-ai-rekom-label">Laporan Mirip (kemungkinan ganda)</p>
@if ($tandaMirip->isNotEmpty())
    <ul class="lc-ai-jejak">
        @foreach ($tandaMirip as $tanda)
            @php($lainMirip = $tanda->laporanLain($report))
            <li>
                <b><a href="{{ route('admin.reports.show', ['report' => $lainMirip->id]) }}">{{ $lainMirip->title }}</a></b>
                <span class="lc-ai-jejak-hasil">{{ $lainMirip->tracking_code }} — status: {{ \App\Models\Report::statusLabels()[$lainMirip->status] ?? $lainMirip->status }} — {{ $tanda->labelStatus() }}@if ($tanda->decided_at) oleh {{ $tanda->decidedBy?->name ?? 'admin' }} pada {{ $tanda->decided_at->translatedFormat('d F Y, H:i') }} WIB @endif</span>
                <span class="lc-ai-jejak-alasan">Alasan mirip: {{ $tanda->alasan ?? 'Tidak ada alasan tercatat untuk tanda ini.' }}</span>
                @if ($bolehPutuskanMirip && $tanda->status === \App\Models\ReportDuplicateMark::STATUS_DITANDAI)
                    <span class="lc-ai-jejak-hasil">
                        <form method="post" action="{{ route('admin.reports.duplicate-decision', ['report' => $report->id, 'mark' => $tanda->id]) }}" style="display:inline">
                            @csrf
                            <input type="hidden" name="keputusan" value="abaikan">
                            <button class="lc-btn-ghost" type="submit" data-confirm="Tandai pasangan ini BUKAN duplikat? Keputusan tercatat dan pasangan ini tidak ditandai ulang pada analisis berikutnya.">Bukan Duplikat (Abaikan)</button>
                        </form>
                        <form method="post" action="{{ route('admin.reports.duplicate-decision', ['report' => $report->id, 'mark' => $tanda->id]) }}" style="display:inline">
                            @csrf
                            <input type="hidden" name="keputusan" value="gabungkan">
                            <button class="lc-btn-ghost" type="submit" data-confirm="Gabungkan sebagai laporan yang sama? Keputusan tercatat di audit. Kedua laporan tetap tersimpan, tidak ada yang dihapus, dan statusnya tidak berubah otomatis — Anda tetap memprosesnya seperti biasa.">Gabungkan (Laporan yang Sama)</button>
                        </form>
                    </span>
                @endif
            </li>
        @endforeach
    </ul>
    @unless ($sudahDicekMirip)
        <p class="lc-note">Tanda di atas ditemukan saat laporan pasangannya dianalisis; laporan ini sendiri belum diperiksa laporan miripnya pada analisis terakhirnya.</p>
    @endunless
@elseif ($tandaDiLuarCakupan > 0)
    <p class="lc-ai-rekom">Ada laporan mirip di luar cakupan peran Anda; detailnya hanya untuk admin pemeriksa.</p>
@elseif ($sudahDicekMirip)
    <p class="lc-ai-rekom">Tidak ditemukan laporan mirip pada analisis terakhir.</p>
@else
    <p class="lc-ai-rekom">Pemeriksaan laporan mirip belum tersedia untuk analisis lama — analisis ini dibuat sebelum deteksi laporan ganda dicatat. Jalankan ulang analisis untuk memeriksanya.</p>
@endif
@if ($tandaMirip->isNotEmpty() && $tandaDiLuarCakupan > 0)
    <p class="lc-note">Selain itu ada laporan mirip lain di luar cakupan peran Anda.</p>
@endif
