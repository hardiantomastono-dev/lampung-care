{{-- Isi detail laporan untuk halaman lacak & Riwayat Saya — dipakai
     track/show.blade.php dan riwayat/show.blade.php supaya tampilannya
     satu sumber kebenaran. Variabel wajib: $report, $histories,
     $statusLabels, $stages. Opsional: $waTersamar (hanya Riwayat Saya,
     nomor TERSAMAR 5+****+5 — nomor lengkap tidak pernah tampil).
     Opsional: $tampilkanKontenPenuh (hanya Riwayat Saya = true):
     pelapor TERVERIFIKASI tetap melihat foto + deskripsi laporannya
     SENDIRI meski belum disetujui admin. Halaman lacak publik
     (track/show, tanpa flag ini) menyembunyikan foto + deskripsi
     laporan yang belum disetujui — opsi 1, 2026-12-07. --}}
@if (! empty($waTersamar ?? null))
    <p class="hint">Nomor WhatsApp yang dipakai saat melapor: <strong>{{ $waTersamar }}</strong></p>
@endif

@php
    $tahapAktif = collect($stages)->firstWhere('state', 'active');
    $tahapTerakhir = $histories->last();
    // H16-r16: "Terakhir diperbarui" = perubahan terakhir APA PUN.
    // Edit narasi/urgensi tanpa ganti status mengubah updated_at
    // tapi tidak menulis riwayat, jadi stempel riwayat terakhir
    // bisa lebih tua dari perubahan sebenarnya — pakai yang terbaru
    // antara updated_at laporan dan entri riwayat terakhir.
    $waktuTerakhir = $tahapTerakhir && $report->updated_at
        ? $report->updated_at->max($tahapTerakhir->created_at)
        : ($tahapTerakhir?->created_at ?? $report->updated_at);
    // H10-10(a): judul laporan yang BELUM disetujui admin ikut
    // DISEMBUNYIKAN dari publik — diganti teks pengganti yang sama
    // dengan deskripsi (keputusan user). Pemilik TERVERIFIKASI
    // ($tampilkanKontenPenuh = true, hanya Riwayat Saya) tetap
    // melihat judulnya sendiri.
    $judulTampil = ($report->kontenPublikDisembunyikan() && empty($tampilkanKontenPenuh ?? false))
        ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI
        : $report->title;
    $kelasNotice = match ($report->status) {
        \App\Models\Report::STATUS_SELESAI => 'track-notice--selesai',
        \App\Models\Report::STATUS_TOLAK => 'track-notice--ditolak',
        \App\Models\Report::STATUS_TERUSKAN => 'track-notice--proses',
        default => '',
    };
@endphp
<div class="track-notice {{ $kelasNotice }}" role="status">
    <span class="track-notice-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m8.5 12.5 2.5 2.5 5-5.5"/></svg>
    </span>
    <div>
        <p class="track-notice-title">Status saat ini: {{ $statusLabels[$report->status] ?? $report->status }}</p>
        <p class="track-notice-sub">
            @if ($tahapAktif)
                Tahap berjalan: {{ $tahapAktif['label'] }}.
            @elseif ($report->status === \App\Models\Report::STATUS_SELESAI)
                Laporan ini ditandai selesai oleh admin. Terima kasih atas partisipasi Anda.
            @elseif ($report->status === \App\Models\Report::STATUS_TOLAK)
                Laporan ini ditolak setelah diperiksa — tahapan berikutnya tidak berlanjut. Alasan penolakan ada di Riwayat Status di bawah.
            @endif
            @if ($waktuTerakhir)
                Terakhir diperbarui {{ $waktuTerakhir->translatedFormat('d F Y, H:i') }} WIB.
            @endif
        </p>
    </div>
</div>

<div class="detail-block">
    <h2>{{ $judulTampil }}</h2>
    <p>
        @include('partials.status-badge', ['status' => $report->status, 'labels' => $statusLabels])
        @if ($report->is_darurat)
            <span class="badge-darurat">Darurat</span>
        @endif
    </p>
    <dl class="detail-list">
        <dt>Kategori</dt>
        <dd>{{ $report->category?->name ?? '—' }}</dd>
        <dt>Lokasi</dt>
        <dd>{{ $report->district?->name }}@if ($report->village), {{ $report->village->name }}@endif</dd>
        <dt>Dikirim</dt>
        <dd>{{ $report->created_at->translatedFormat('d F Y, H:i') }} WIB</dd>
    </dl>
    {{-- Teks pengganti tampil MAKSIMAL 1x: <h2> di atas sudah memakai
         teks "Menunggu verifikasi admin." bila konten disembunyikan,
         jadi paragraf pengganti di sini tidak dirender (2026-12-07).
         Opsi 1 tetap berlaku: deskripsi + foto laporan belum
         disetujui DISEMBUNYIKAN dari halaman lacak publik. --}}
    @if (! $report->kontenPublikDisembunyikan() || ! empty($tampilkanKontenPenuh ?? false))
        <p>{{ $report->description }}</p>
        {{-- Hunt 30 C-r03: gerbang fotoUrl() juga (public_id kosong).
             Hunt 32 C-r03: hanya keadaan 'ada' yang dirender;
             'tidak_diketahui' (gangguan storage) catatan jujur,
             bukan img rusak ber-alt mengklaim ada foto. --}}
        @if ($report->keadaanFoto() === 'ada' && $report->fotoUrl())
            <img class="track-photo" loading="lazy" decoding="async" width="800" height="600" src="{{ $report->fotoUrl() }}" alt="Foto laporan {{ $judulTampil }}">
        @elseif ($report->keadaanFoto() === 'tidak_diketahui' && $report->photoPathTercatat())
            <p class="hint" role="note">Foto laporan sedang tidak dapat ditampilkan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti foto tidak ada.</p>
        @endif
    @endif
</div>

{{-- R11-18 (keputusan user: TAMPILKAN bila disetujui): kronologi /
     dampak / aspirasi ikut tampil di lacak + Riwayat bila laporan
     SUDAH disetujui — sama seperti reports/show.blade.php. Bila
     belum disetujui, tetap disembunyikan di /lacak publik — KECUALI
     untuk pemilik terverifikasi di Riwayat (keputusan user
     2026-12-07: "pemilik bisa lihat sendiri, only pemilik ya"):
     pemilik melihat narasi laporannya sendiri walau belum
     disetujui, sama seperti foto + deskripsi. --}}
@if (! $report->kontenPublikDisembunyikan() || ! empty($tampilkanKontenPenuh ?? false))
    @if ($report->kronologi)
        <article class="detail-block">
            <h2>Kronologi Permasalahan</h2>
            <p>{!! nl2br(e($report->kronologi)) !!}</p>
        </article>
    @endif

    @if ($report->dampak)
        <article class="detail-block" id="mengapa-penting">
            <h2>Mengapa Permasalahan Ini Penting?</h2>
            <p>{!! nl2br(e($report->dampak)) !!}</p>
        </article>
    @endif

    @if ($report->aspirasi)
        <article class="detail-block">
            <h2>Aspirasi Masyarakat</h2>
            <p>{!! nl2br(e($report->aspirasi)) !!}</p>
        </article>
    @endif
@endif

<h2 class="sec-title" style="margin-top:24px">Tahapan Laporan</h2>
<ol class="track-stages">
    @foreach ($stages as $index => $stage)
        <li class="track-stage track-stage--{{ $stage['state'] }}">
            <span class="track-stage-num" aria-hidden="true">{{ $index + 1 }}</span>
            <span class="track-stage-label">{{ $stage['label'] }}</span>
            <span class="track-stage-state">
                @if ($stage['state'] === 'done')
                    Selesai
                @elseif ($stage['state'] === 'active')
                    Sedang berjalan
                @elseif ($stage['state'] === 'rejected')
                    Ditolak
                @else
                    Menunggu
                @endif
            </span>
        </li>
    @endforeach
</ol>
<p class="hint">@if (in_array($report->status, \App\Models\Report::STATUS_MENUNGGU, true))Laporan yang sudah diverifikasi disiapkan untuk diteruskan kepada pihak terkait. @endif Lampung Care adalah inisiatif siswa, bukan website resmi pemerintah.</p>

<h2 class="sec-title" style="margin-top:24px">Riwayat Status</h2>
@if ($histories->isEmpty())
    <p class="empty-state">Belum ada riwayat status.</p>
@else
    <ol class="status-timeline">
        @foreach ($histories as $history)
            <li>
                <strong>{{ $statusLabels[$history->status] ?? $history->status }}</strong>
                @if ($history->notePublik())
                    <span> — {{ $history->notePublik() }}</span>
                @endif
                <time datetime="{{ $history->created_at->toIso8601String() }}">{{ $history->created_at->translatedFormat('d F Y, H:i') }} WIB</time>
            </li>
        @endforeach
    </ol>
@endif
