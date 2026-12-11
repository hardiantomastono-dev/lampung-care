{{-- Daftar Permasalahan — dibangun ulang dari preview (v-permasalahan):
     chip status + pencarian + kartu laporan. Filter kategori/kecamatan
     dipertahankan (fungsionalitas Laravel + tes). Strip statistik
     ringkas DIHAPUS (2026-12-05): preview tidak memilikinya. --}}
@extends('layouts.app')

@section('title', 'Daftar Laporan — Lampung Care')

@section('content')
    @php
        // Chip filter memakai SATU sumber label dengan badge (partial
        // status-badge): Report::publicStatusLabels() — jadi chip dan
        // badge menampilkan nama status yang sama, mis. 'Diteruskan',
        // 'Baru Masuk', 'Menunggu Admin'. 'ditolak' dikecualikan dari
        // chip saja (laporan ditolak tidak tampil publik, jadi chipnya
        // selalu kosong) — publicStatusLabels() tetap dipakai badge
        // di halaman lacak/riwayat.
        $chipStatus = array_merge(['' => 'Semua'], array_diff_key(\App\Models\Report::publicStatusLabels(), [\App\Models\Report::STATUS_TOLAK => '']));
        // Dropdown filter memakai daftar yang SAMA dengan chip (R1,
        // putaran 3): 'ditolak' dikecualikan juga di sini, karena
        // laporan ditolak tidak tampil publik sehingga opsinya selalu
        // kosong. $statusLabels ASLI tetap dipakai badge di
        // report-card — jangan diubah.
        $statusDropdown = array_diff_key($statusLabels, [\App\Models\Report::STATUS_TOLAK => '']);
        $statusAktif = $filters['status'] ?? null;
        $queryDasar = array_filter([
            'q' => $filters['q'] ?? null,
            'category_id' => $filters['category_id'] ?? null,
            'district_id' => $filters['district_id'] ?? null,
        ]);
    @endphp

    <div class="v on pg" id="v-permasalahan">
        <h1>Permasalahan</h1>
        <p class="lead">Laporan yang tampil publik (laporan contoh berlabel DATA DEMO). Pilih status untuk menyaring.</p>

        <div class="chips" role="group" aria-label="Saring berdasarkan status">
            @foreach ($chipStatus as $nilai => $label)
                <a class="chip{{ $statusAktif === $nilai || ($nilai === '' && $statusAktif === null) ? ' on' : '' }}"
                   href="{{ route('reports.index', $nilai === '' ? $queryDasar : array_merge($queryDasar, ['status' => $nilai])) }}"
                   @if ($statusAktif === $nilai || ($nilai === '' && $statusAktif === null)) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </div>

        <form class="filter-bar" method="GET" action="{{ route('reports.index') }}">
            <input class="qi" id="q" name="q" type="search" value="{{ $filters['q'] ?? '' }}" placeholder="Cari laporan" maxlength="100" aria-label="Cari laporan">
            <div class="filter-field">
                <label for="category_id">Kategori</label>
                <select id="category_id" name="category_id">
                    <option value="">Semua kategori</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected(($filters['category_id'] ?? null) == $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-field">
                <label for="district_id">Kecamatan</label>
                <select id="district_id" name="district_id">
                    <option value="">Semua kecamatan</option>
                    @foreach ($districts as $district)
                        <option value="{{ $district->id }}" @selected(($filters['district_id'] ?? null) == $district->id)>{{ $district->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">Semua status</option>
                    @foreach ($statusDropdown as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? null) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn y" type="submit">Terapkan Filter</button>
        </form>

        @if ($reports->isEmpty())
            {{-- H20-r22: filter/pencarian tanpa hasil BUKAN "belum
                 ada laporan" — bedakan kosong total vs hasil saring. --}}
            @if (! empty($filters['q']) || ! empty($filters['category_id']) || ! empty($filters['district_id']) || ! empty($filters['status']))
                <p class="empty-state">Tidak ada laporan yang cocok dengan pencarian/filter ini. Coba kata kunci atau filter lain.</p>
            @else
                <p class="empty-state">Belum ada laporan. Jadilah yang pertama melapor — suara Anda yang memulai perubahan.</p>
            @endif
        @else
            <div class="lg" id="plist">
                @foreach ($reports as $report)
                    @include('partials.report-card', ['report' => $report, 'statusLabels' => $statusLabels, 'tampilkanDeskripsi' => true])
                @endforeach
            </div>

            {{ $reports->links() }}
        @endif
    </div>
@endsection
