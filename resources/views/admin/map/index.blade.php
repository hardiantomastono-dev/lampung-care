{{-- Peta admin: latar basemap terang statis (peta-terang.jpg, ubin OSM) +
     pin JS (tanpa Leaflet/ubin CDN — peta tetap tampil penuh tanpa
     internet). Pin dari $markers controller; klik pin langsung ke
     halaman detail laporan. --}}
@extends('layouts.admin')

@section('title', 'Peta Laporan — Dashboard Admin Lampung Care')
@section('page-title', 'Peta Laporan — Lampung Timur')

@section('content')
    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Peta laporan Lampung Timur">
        <div class="lc-panel-head">
            <div>
                <h2>Peta Laporan — Lampung Timur</h2>
                <p class="lc-panel-note">Pin merah berdenyut = laporan baru atau mendesak · nomor pin adalah akhiran kode lacak</p>
            </div>
        </div>
        @include('partials.admin-map-legend')
        {{-- H16-r30: marker dibatasi 500 terbaru (AdminController::mapIndex) —
             tampilkan penandanya bila batas itu menyentuh; $petaTerbatas
             diisi controller, guard supaya view lama tetap jalan. --}}
        @if (! empty($petaTerbatas ?? null))
            <p class="hint">Menampilkan laporan terbaru (dibatasi).</p>
        @endif
        {{-- Filter kategori (A45): disaring di klien oleh admin-map.js
             dari field 'kategori' tiap marker. Daftar kategori diambil
             dari marker yang ada (AdminController::mapIndex tidak
             mengirim daftar kategori master). --}}
        @php
            $kategoriPeta = collect($markers)->pluck('kategori')->unique()->sort()->values();
        @endphp
        <div class="adm-map-filters" role="group" aria-label="Filter peta">
            <label>Kategori
                <select id="lc-map-filter-kategori" aria-label="Filter kategori peta">
                    <option value="">Semua kategori (dari penanda yang tampil)</option>
                    @foreach ($kategoriPeta as $kategori)
                        <option value="{{ $kategori }}">{{ $kategori }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <style nonce="{{ $cspNonce ?? '' }}">.lc-bg-terang{background-image:url({{ asset('images/peta-terang.jpg') }})}</style>
        <div class="adm-map adm-map--full lc-bg-terang" id="lc-map-full" role="application" aria-label="Peta laporan Lampung Timur"></div>
        @if (empty($markers))
            <p class="adm-map-empty">Belum ada laporan berlokasi yang tampil di peta ini — laporan yang disembunyikan tidak ditampilkan di peta ini, dan laporan yang belum punya titik lokasi kecamatan/desa juga tidak bisa tampil sebagai penanda.</p>
        @endif
        <p class="adm-map-foot">Cara memakai peta: klik pin untuk membuka halaman detail laporannya. Nomor pada pin adalah 4 karakter terakhir kode lacak laporan (mis. LC-AB12CD34 → pin CD34). · Basemap © OpenStreetMap contributors.</p>
    </section>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-map.js') }}?v={{ filemtime(public_path('js/admin-map.js')) }}" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.addEventListener('DOMContentLoaded', function () {
            if (window.LampungCareAdminMap) {
                window.LampungCareAdminMap.init({
                    el: document.getElementById('lc-map-full'),
                    bgUrl: @json(asset('images/peta-terang.jpg')),
                    markers: @json($markers),
                    filterEl: document.getElementById('lc-map-filter-kategori')
                });
            }
        });
    </script>
@endpush
