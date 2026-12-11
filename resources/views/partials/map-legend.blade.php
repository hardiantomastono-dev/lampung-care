{{-- Legenda warna penanda peta — SATU sumber untuk beranda (desktop +
     HP). Susunan + label mengikuti CONTOH USER 2026-12-06 ("dibuat
     gini dibawah petanya"): bilah hijau gelap, "Legenda" tebal di
     awal, 2 baris — baris 1: Menunggu Verifikasi + Dalam Proses;
     baris 2: Selesai + Pendidikan + Batas Lampung Timur (garis
     putus-putus kuning). CATATAN: label kuning di sini "Dalam
     Proses" dan biru "Pendidikan" (tanpa "(kecuali Selesai)"),
     SESUAI contoh user — BERBEDA dengan badge kartu yang memakai
     "Diteruskan". Perbedaan ini diketahui dan dicatat sebagai risiko
     (kebingungan badge vs legenda), JANGAN diubah sendiri.
     Hex sama dengan mapMarkerColor() (dan simbol pin di
     public/js/preview-map.js). Warna dot TIDAK memakai atribut
     inline style="background:..." — warna diberikan lewat class
     .lg-dot--* di public/css/public/02-laravel.css (2026-12-06):
     hash CSP di style-src ternyata TIDAK mengesahkan atribut style
     di Chromium — hash untuk atribut hanya berlaku bila tercantum
     di direktif style-src-attr bersama 'unsafe-hashes' (R11-02:
     header kini mengirim style-src-attr eksplisit, lihat
     app/Http/Middleware/ContentSecurityPolicy.php) — sehingga
     dot sempat tampil putih. Class CSS tidak kena CSP, jadi pola
     class ini DIPERTAHANKAN meski style-src-attr kini ada.
     Varian: 'inline' (beranda, .lgdb) atau 'list' (.map-legend —
     dulu halaman Peta, kini TIDAK dipakai lagi sejak /peta dihapus
     A31 2026-12-06; cabangnya dipertahankan supaya partial tetap
     lengkap). Isi dan urutan sama persis di kedua varian. --}}
@php
    // 'warna' = hex kanonis (sama dengan Report::markerPalette());
    // yang dirender adalah 'kelas' — background-nya didefinisikan
    // di 02-laravel.css, BUKAN dari 'warna' (lihat komentar atas).
    $itemLegenda = [
        ['warna' => '#dc2626', 'kelas' => 'lg-dot--merah', 'label' => 'Menunggu Verifikasi'],
        ['warna' => '#eab308', 'kelas' => 'lg-dot--kuning', 'label' => 'Dalam Proses'],
        ['warna' => '#16a34a', 'kelas' => 'lg-dot--hijau', 'label' => 'Selesai'],
        ['warna' => '#2563eb', 'kelas' => 'lg-dot--biru', 'label' => 'Pendidikan'],
    ];
@endphp
@if (($variant ?? 'inline') === 'list')
    <div class="map-legend" aria-label="Legenda warna penanda">
        <h2>Legenda</h2>
        <ul>
            @foreach ($itemLegenda as $item)
                <li><span class="legend-dot {{ $item['kelas'] }}"></span> {{ $item['label'] }}</li>
            @endforeach
            <li><span class="legend-dot legend-dot--batas"></span> Batas Lampung Timur</li>
        </ul>
        {{-- H16-r34: pengecualian kategori Pendidikan (Report::mapMarkerColor):
             laporan Pendidikan selalu biru, apa pun statusnya (kecuali Selesai). --}}
        <p class="hint">Pin biru = laporan kategori Pendidikan (apa pun statusnya, kecuali Selesai).</p>
    </div>
@else
    <div class="lgdb"><div class="lgdb-row"><b>Legenda</b>@foreach ($itemLegenda as $i => $item)@if ($i === 2)</div><div class="lgdb-row">@endif<span><i class="{{ $item['kelas'] }}"></i>{{ $item['label'] }}</span>@endforeach<span class="lgd-lt"><i></i>Batas Lampung Timur</span></div></div>
    {{-- H16-r34: pengecualian kategori Pendidikan (Report::mapMarkerColor):
         laporan Pendidikan selalu biru, apa pun statusnya (kecuali Selesai). --}}
    <p class="hint">Pin biru = laporan kategori Pendidikan (apa pun statusnya, kecuali Selesai).</p>
@endif
