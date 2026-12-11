{{-- Filter daftar admin — dipakai dashboard, Laporan, Laporan Hari Ini, dan
     Aspirasi (semuanya menerima $filters, $statusLabels, $categories).
     Kotak cari + dropdown KUSTOM status & kategori. Dropdown kustom
     supaya highlight opsi terpilih GELAP (#1f3d2b, bukan biru bawaan
     <select> native); memilih opsi langsung mengirim form, kotak cari
     terkirim saat Enter / 800 mdtk sesudah berhenti mengetik (JS:
     public/js/admin.js). Tanpa dropdown kecamatan dan tanpa tombol
     Filter (2026-12-06).
     Parameter: $filterAction (URL tujuan form), $searchLabel (opsional),
     $daftarSubset (opsional, Hunt 29 C-r10): true bila permukaan ini
     hanya subset laporan (Dashboard maks. 10 + tersembunyi dikecualikan,
     Laporan Hari Ini, Aspirasi, Daftar Laporan selain tersembunyi) —
     label "Semua status" dikualifikasi "(dalam daftar ini)". --}}
@php
    $kategoriAktif = $categories->firstWhere('id', $filters['category_id']);
    // H20-r22: Petugas Lapangan hanya ditawari status cakupannya
    // (diteruskan/selesai) — opsi di luar cakupan selalu kosong dan
    // menyesatkan. Label status terpilih tetap dari daftar penuh.
    $penggunaFilter = auth('admin')->user();
    $labelSemuaStatus = (($daftarSubset ?? false) || ($showHidden ?? false) || ($menumpuk ?? false)
        || ($penggunaFilter !== null && $penggunaFilter->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! $penggunaFilter->isSuperAdmin()))
        ? 'Semua status (dalam daftar ini)'
        : 'Semua status';
    $opsiStatusFilter = ($penggunaFilter !== null
        && $penggunaFilter->peranEfektif() === \App\Models\User::PERAN_PETUGAS
        && ! $penggunaFilter->isSuperAdmin())
        ? array_intersect_key($statusLabels, array_flip([\App\Models\Report::STATUS_TERUSKAN, \App\Models\Report::STATUS_SELESAI]))
        : $statusLabels;
@endphp
<form class="lc-filter" action="{{ $filterAction }}" method="get" data-autosubmit>
    <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Cari judul, isi, atau kode…" aria-label="{{ $searchLabel ?? 'Cari laporan' }}" maxlength="100">
    {{-- H11-04: di tab Tersembunyi (?hidden=1), pertahankan mode
         tersembunyi saat form dikirim ulang (ketik di kotak cari /
         ganti dropdown) — tanpa ini browser pindah ke daftar biasa
         dan laporan tersembunyi lenyap dari hasil. --}}
    @if ($showHidden ?? false)
        <input type="hidden" name="hidden" value="1">
    @endif
    {{-- Hunt 25 C-S1: mode Menumpuk/antrean dipertahankan saat filter
         dikirim ulang — tanpa ini mencari di daftar prioritas/antrean
         diam-diam kembali ke daftar biasa (termasuk demo). --}}
    {{-- Satu mode efektif saja: antrean menang atas menumpuk di server. --}}
    @if (($antrean ?? false))
        <input type="hidden" name="antrean" value="1">
    @elseif ($menumpuk ?? false)
        <input type="hidden" name="menumpuk" value="1">
    @endif
    {{-- Pertahankan filter kecamatan yang sedang aktif saat form
         dikirim ulang (hanya bila query district_id memang ada). --}}
    @if (request()->query('district_id'))
        <input type="hidden" name="district_id" value="{{ request()->query('district_id') }}">
    @endif
    <div class="lc-filter-row">
        {{-- Hunt 26 C-r04: di mode antrean server membuang filter status,
             jadi dropdown status tidak ditawarkan (hint di bawah form).
             $antrean hanya diteruskan daftar laporan; permukaan lain
             (dashboard/Hari Ini/Aspirasi) tidak mengirimnya. --}}
        @unless ($antrean ?? false)
        <div class="lc-dd" data-lc-dd>
            <input type="hidden" name="status" value="{{ $filters['status'] ?? '' }}">
            <button type="button" class="lc-dd-btn" aria-haspopup="listbox" aria-expanded="false">
                <span class="lc-dd-label">{{ $filters['status'] !== null ? ($statusLabels[$filters['status']] ?? $labelSemuaStatus) : $labelSemuaStatus }}</span>
                <svg class="lc-dd-chevron" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
            <ul class="lc-dd-list" role="listbox" aria-label="Filter status" hidden>
                <li role="option" data-value="" aria-selected="{{ $filters['status'] === null ? 'true' : 'false' }}" tabindex="-1">{{ $labelSemuaStatus }}</li>
                @foreach ($opsiStatusFilter as $value => $label)
                    <li role="option" data-value="{{ $value }}" aria-selected="{{ $filters['status'] === $value ? 'true' : 'false' }}" tabindex="-1">{{ $label }}</li>
                @endforeach
            </ul>
        </div>
        @endunless
        <div class="lc-dd" data-lc-dd>
            <input type="hidden" name="category_id" value="{{ $filters['category_id'] ?? '' }}">
            <button type="button" class="lc-dd-btn" aria-haspopup="listbox" aria-expanded="false">
                <span class="lc-dd-label">{{ $kategoriAktif?->name ?? 'Semua kategori' }}</span>
                <svg class="lc-dd-chevron" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
            <ul class="lc-dd-list" role="listbox" aria-label="Filter kategori" hidden>
                <li role="option" data-value="" aria-selected="{{ $filters['category_id'] === null ? 'true' : 'false' }}" tabindex="-1">Semua kategori</li>
                @foreach ($categories as $category)
                    <li role="option" data-value="{{ $category->id }}" aria-selected="{{ $filters['category_id'] === $category->id ? 'true' : 'false' }}" tabindex="-1">{{ $category->name }}</li>
                @endforeach
            </ul>
        </div>
    </div>
    @if ($antrean ?? false)
        {{-- Hunt 27 C-r09: pencarian/kategori tetap menyaring antrean. --}}
        <p class="lc-panel-note">Filter status tidak berlaku di mode antrean — antrean berisi laporan baru masuk, diperiksa, dan menunggu persetujuan. Pencarian, filter kategori, dan filter kecamatan (bila aktif) tetap menyaring daftar ini, jadi hasilnya bisa sebagian dari seluruh antrean yang dihitung badge.</p>
    @endif
</form>
