{{-- Meta SEO + pratinjau tautan (ZIP #125 kualitas teknis).
     Dipakai layout publik, layout admin, dan halaman Masuk
     tersendiri. Parameter opsional saat @include:
     $metaJudul, $metaDeskripsi, $metaNoindex (true untuk admin/
     halaman akun supaya tidak masuk mesin pencari). --}}
@php
    $metaJudul = $metaJudul ?? 'Lampung Care — Suara Masyarakat, Langkah Nyata untuk Perubahan';
    $metaDeskripsi = $metaDeskripsi ?? 'Lampung Care adalah wadah laporan warga Lampung Timur: laporkan jalan rusak, lampu jalan mati, drainase, dan permasalahan lingkungan lain, lalu lacak tindak lanjutnya secara terbuka.';
@endphp
<meta name="description" content="{{ $metaDeskripsi }}">
<meta name="theme-color" content="#1B4332">
@if (! empty($metaNoindex))
<meta name="robots" content="noindex, nofollow">
@endif
<meta property="og:type" content="website">
<meta property="og:site_name" content="Lampung Care">
<meta property="og:locale" content="id_ID">
<meta property="og:title" content="{{ $metaJudul }}">
<meta property="og:description" content="{{ $metaDeskripsi }}">
<meta property="og:url" content="{{ url()->current() }}">
<meta property="og:image" content="{{ asset('images/hero-laptop-user.jpg') }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $metaJudul }}">
<meta name="twitter:description" content="{{ $metaDeskripsi }}">
<meta name="twitter:image" content="{{ asset('images/hero-laptop-user.jpg') }}">
