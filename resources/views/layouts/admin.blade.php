{{-- PENANDA ZIP #126 — KERANGKA DASHBOARD ADMIN: sidebar menu, kartu profil,
     layar loading maskot. Teks menu admin diubah DI SINI; isi dashboard ada
     di admin/dashboard.blade.php. Warna: public/css/app/ (partial, lalu
     bangun ulang bundle) atau Pengaturan admin. Peta: PANDUAN-LENGKAP.md. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard Admin — Lampung Care')</title>
    {{-- Favicon (R11-05, hunt putaran 11). --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    @include('partials.meta-seo', ['metaJudul' => 'Dashboard Admin — Lampung Care', 'metaDeskripsi' => 'Dashboard admin Lampung Care untuk memeriksa dan menindaklanjuti laporan warga.', 'metaNoindex' => true])
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
    {{-- Warna aksen + glass frost dashboard admin (diatur di
         /admin/pengaturan). Aksen tidak hanya menimpa --lc-gold: keluarga
         hijau (--lc-green/-deep/-bright) ikut ditimpa varian aksen
         supaya sidebar, hero, menu aktif, dan sorotan berubah mengikuti
         aksen (AH). Aksen bawaan #1B4332 menghasilkan persis palet
         bawaan CSS — tampilan default tidak berubah. --}}
    <style nonce="{{ $cspNonce ?? '' }}">body.lc-admin{--lc-gold:{{ $accentColor ?? '#1B4332' }};--lc-gold-bright:{{ $accentColorBright ?? '#82988E' }};--lc-gold-on:{{ $accentColorOn ?? '#FFFFFF' }};--lc-green:{{ $accentColorSurface ?? '#1B4332' }};--lc-green-deep:{{ $accentColorDeep ?? '#0F2E22' }};--lc-green-bright:{{ $accentColorLight ?? '#2D6A4F' }};--lc-glass-blur:{{ $glassBlurPx ?? 18 }}px;}</style>
</head>
<body class="lc-admin">
<a class="lc-skip" href="#konten-utama">Lewati ke konten utama</a>
@php
    $namaAdmin = auth('admin')->user()->name ?? 'Admin';
    $kataNama = preg_split('/\s+/', trim($namaAdmin));
    $inisialAdmin = strtoupper(mb_substr($kataNama[0] ?? 'A', 0, 1) . mb_substr($kataNama[1] ?? '', 0, 1));
    // Sapaan memakai NAMA LENGKAP admin yang login dari database
    // (mis. "Halo, Ihsan Sanjaya!") — bukan kata pertama saja.
    // Nama diganti lewat Pengaturan → Ubah Nama (ZIP #88).
@endphp

{{-- Intro sinematik (±1,4 dtk, sekali per sesi) — maskot + nama + bilah muat.
     Bukan layar kunci: login server-side tetap berlaku apa adanya. --}}
{{-- H20-r28: kontainer intro TIDAK aria-hidden (berisi tombol
     Lewati yang fokusabel); hanya dekorasi yang aria-hidden. --}}
<div class="lc-intro" id="lc-intro">
    <img class="lc-intro-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="" width="168" height="168" decoding="async">
    <span class="lc-intro-mark" aria-hidden="true"><svg viewBox="0 0 48 32" fill="none"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#e8c766"/><rect x="4" y="26" width="40" height="3.5" fill="#e8c766"/></svg></span>
    <p class="lc-intro-name" aria-hidden="true"><span>L</span><span>A</span><span>M</span><span>P</span><span>U</span><span>N</span><span>G</span><span>&nbsp;</span><span>C</span><span>A</span><span>R</span><span>E</span></p>
    <p class="lc-intro-sub" aria-hidden="true">DASHBOARD ADMIN</p>
    <span class="lc-intro-line" aria-hidden="true"><i></i></span>
    <button class="lc-intro-skip" type="button" id="lc-intro-skip" aria-label="Lewati animasi pembuka">Lewati</button>
</div>

{{-- Bilah atas HP (hanya tampil ≤900px, lihat 13-admin.css). --}}
<div class="lc-mobilebar">
    <button class="lc-hamburger" type="button" id="lc-hamburger" aria-controls="lc-sidebar" aria-expanded="false" aria-label="Buka menu admin">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16"/><path d="M4 12h16"/><path d="M4 17h16"/></svg>
    </button>
    <span class="lc-mobilebar-brand"><span class="lc-brand-mark" aria-hidden="true"><svg viewBox="0 0 48 32" fill="none"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#1b4332"/><rect x="4" y="26" width="40" height="3.5" fill="#1b4332"/></svg></span>
    <span class="lc-mobilebar-text"><strong>Lampung Care</strong><span>Lampung Timur · Admin</span></span></span>
    <button class="lc-mobilebar-search" type="button" id="lc-mobilebar-search" aria-label="Cari laporan">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
    </button>
</div>

{{-- Sidebar admin (fixed, 276px). Hunt 21 r14: data-admin-id
     membuat kunci posisi scroll sidebar per akun (admin.js) —
     posisi scroll tidak bertahan melewati ganti akun. --}}
<aside class="lc-sidebar" id="lc-sidebar" aria-label="Navigasi admin" data-admin-id="{{ auth('admin')->id() }}">
    <div class="lc-sidebar-inner">
        <a class="lc-brand" href="{{ route('admin.dashboard') }}">
            <span class="lc-brand-mark" aria-hidden="true"><svg viewBox="0 0 48 32" fill="none"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#1b4332"/><rect x="4" y="26" width="40" height="3.5" fill="#1b4332"/></svg></span>
            <span class="lc-brand-text">
                <span class="lc-brand-name">Lampung <em>Care</em></span>
                <span class="lc-brand-sub">Lampung Timur · Dashboard Admin</span>
            </span>
        </a>

        <div class="lc-mascot">
            <img src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="Maskot badak Lampung Care melambai" width="92" height="92" decoding="async">
            <p><b>Halo, {{ $namaAdmin }}!</b><span>Saya Agen AI Lampung Care, siap membantu memeriksa laporan warga.</span></p>
        </div>

        <button class="lc-sidebar-close" type="button" id="lc-sidebar-close" aria-label="Tutup menu admin">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>

        <nav class="lc-nav" aria-label="Menu admin">
            <p class="lc-nav-label">Beranda</p>
            <a class="lc-nav-item @if (request()->routeIs('admin.dashboard')) is-active @endif" href="{{ route('admin.dashboard') }}" @if (request()->routeIs('admin.dashboard')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg></span>
                <span>Dashboard</span>
            </a>

            <p class="lc-nav-label">Laporan</p>
            <a class="lc-nav-item @if (request()->routeIs('admin.reports.index')) is-active @endif" href="{{ route('admin.reports.index', ['antrean' => 1]) }}" @if (request()->routeIs('admin.reports.index')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 13h6"/><path d="M9 17h6"/></svg></span>
                <span>Laporan</span>
                {{-- ZIP #68 (Item 1): badge SELALU dirender (id + data-count)
                     — hidden bila 0 — supaya JS polling selalu bisa
                     memperbaruinya tanpa reload. ZIP #96: angkanya
                     ANTREAN menunggu tindakan admin (baru_masuk +
                     diperiksa_ai + menunggu_admin), bertahan sampai
                     laporan diteruskan/ditolak; Petugas Lapangan
                     menerima 0 (saringan peran di controller/composer). --}}
                <span class="lc-nav-badge" id="lc-nav-badge" data-count="{{ $badgeBaru ?? 0 }}" @if (($badgeBaru ?? 0) > 0) aria-label="{{ $badgeBaru }} laporan menunggu pemeriksaan" @else hidden @endif>{{ $badgeBaru ?? 0 }}</span>
            </a>
            <a class="lc-nav-item @if (request()->routeIs('admin.reports.today')) is-active @endif" href="{{ route('admin.reports.today') }}" @if (request()->routeIs('admin.reports.today')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 15l4-5 3 3 5-7"/></svg></span>
                <span>Laporan Hari Ini</span>
            </a>

            {{-- ZIP #94: menu mengikuti peran staf (penegakan
                 aslinya middleware 'peran' di route). --}}
            @if (auth('admin')->user()?->boleh('pemantauan.lihat') || auth('admin')->user()?->boleh('cerita.lihat') || auth('admin')->user()?->boleh('pengumuman.lihat'))
            <p class="lc-nav-label">Konten</p>
            @endif
            @if (auth('admin')->user()?->boleh('pemantauan.lihat'))
            <a class="lc-nav-item @if (request()->routeIs('admin.aspirations.*')) is-active @endif" href="{{ route('admin.aspirations.index') }}" @if (request()->routeIs('admin.aspirations.*')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5c-1.5 0-3-.4-4.2-1.1L3 20l1.1-5.3A8.5 8.5 0 1 1 21 11.5Z"/></svg></span>
                <span>Aspirasi</span>
            </a>
            @endif
            @if (auth('admin')->user()?->boleh('cerita.lihat'))
            <a class="lc-nav-item @if (request()->routeIs('admin.stories.*')) is-active @endif" href="{{ route('admin.stories.index') }}" @if (request()->routeIs('admin.stories.*')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg></span>
                <span>Cerita Lampung Care</span>
            </a>
            @endif
            @if (auth('admin')->user()?->boleh('pengumuman.lihat'))
            <a class="lc-nav-item @if (request()->routeIs('admin.pengumuman.*')) is-active @endif" href="{{ route('admin.pengumuman.index') }}" @if (request()->routeIs('admin.pengumuman.*')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg></span>
                <span>Pengumuman</span>
            </a>
            @endif
            @if (auth('admin')->user()?->boleh('darurat.lihat'))
            <a class="lc-nav-item @if (request()->routeIs('admin.nomor-darurat.*')) is-active @endif" href="{{ route('admin.nomor-darurat.index') }}" @if (request()->routeIs('admin.nomor-darurat.*')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8.1 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.6 2z"/></svg></span>
                <span>Nomor Darurat</span>
            </a>
            @endif

            @if (auth('admin')->user()?->boleh('pemantauan.lihat'))
            <p class="lc-nav-label">Peta</p>
            <a class="lc-nav-item @if (request()->routeIs('admin.map.*')) is-active @endif" href="{{ route('admin.map.index') }}" @if (request()->routeIs('admin.map.*')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg></span>
                <span>Peta Laporan</span>
            </a>
            @endif

            <p class="lc-nav-label">Pengaturan</p>
            <a class="lc-nav-item @if (request()->routeIs('admin.settings')) is-active @endif" href="{{ route('admin.settings') }}" @if (request()->routeIs('admin.settings')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></span>
                <span>Pengaturan</span>
            </a>
            {{-- S-14: halaman Riwayat Audit (/admin/audit-log) kini
                 terjangkau dari sidebar. ZIP #94: hanya peran
                 audit.lihat (admin + pengamat). --}}
            @if (auth('admin')->user()?->boleh('audit.lihat'))
            <a class="lc-nav-item @if (request()->routeIs('admin.audit-log')) is-active @endif" href="{{ route('admin.audit-log') }}" @if (request()->routeIs('admin.audit-log')) aria-current="page" @endif>
                <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 6h13"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M3 6h.01"/><path d="M3 12h.01"/><path d="M3 18h.01"/></svg></span>
                <span>Riwayat Audit</span>
            </a>
            @endif
            {{-- ZIP #89: Kelola Admin khusus Admin Utama — menu
                 hanya tampil untuknya (route + controller juga
                 digerbangi; menyembunyikan menu saja tidak cukup). --}}
            @if (auth('admin')->user()?->isSuperAdmin())
                <a class="lc-nav-item @if (request()->routeIs('admin.admins.*')) is-active @endif" href="{{ route('admin.admins.index') }}" @if (request()->routeIs('admin.admins.*')) aria-current="page" @endif>
                    <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg></span>
                    <span>Kelola Admin</span>
                </a>
            @endif
            <form method="POST" action="{{ route('admin.logout') }}" class="lc-nav-logout">
                @csrf
                <button class="lc-nav-item lc-nav-item--button" type="submit">
                    <span class="lc-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg></span>
                    <span>Keluar</span>
                </button>
            </form>
        </nav>

        <div class="lc-sidebar-spacer" aria-hidden="true"></div>

        {{-- Kartu profil admin: avatar badak (karakter baru, close-up
             wajah + mahkota siger emas — beda dari maskot melambai di
             halaman auth) + nama. DIKUNCI, tidak bisa diklik (permintaan
             user 6 Des: "icon itu jangan bisa dipencet kunci aja"). --}}
        <div class="lc-admin-card">
            {{-- ZIP #101: foto profil unggahan admin sendiri bila
                 ada; belum ada (atau wajib ganti kata sandi, route
                 foto ikut tergerbang) = avatar badak bawaan. --}}
            @if (auth('admin')->user()?->punyaFotoProfil() && ! auth('admin')->user()?->must_change_password)
                <img class="lc-avatar" src="{{ route('admin.settings.photo.show') }}" alt="Foto profil {{ $namaAdmin }}" width="44" height="44" loading="lazy" decoding="async">
            @else
                <img class="lc-avatar" src="{{ asset('images/avatar-gajah-profil.webp') }}" alt="Ilustrasi badak, avatar bawaan akun {{ $namaAdmin }}" width="44" height="44" loading="lazy" decoding="async">
            @endif
            <span class="lc-admin-card-text">
                <strong>{{ $namaAdmin }}</strong>
                {{-- ZIP #89: label mengikuti penanda Admin Utama;
                     ZIP #94: peran staf (Admin/Moderator/Petugas
                     Lapangan/Pengamat) dari labelPeran(). --}}
                <span>{{ auth('admin')->user()?->labelPeran() }}</span>
            </span>
        </div>

        <p class="lc-sidebar-copy">&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>
    </div>
</aside>

{{-- Scrim drawer HP. --}}
<div class="lc-scrim" id="lc-scrim" aria-hidden="true"></div>

<div class="lc-main">
    <div class="lc-topbar">
        <div class="lc-topbar-date">{{ now()->translatedFormat('l, j F Y') }} · Lampung Timur, Lampung</div>
        <div class="lc-topbar-row">
            <h1 class="lc-page-title">@yield('page-title', 'Dashboard Admin')</h1>
            <div class="lc-head-actions">
                <form class="lc-search" action="{{ route('admin.reports.index') }}" method="get" role="search">
                    <button type="submit" aria-label="Cari">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
                    </button>
                    <input type="search" id="lc-search" name="q" value="{{ request('q') }}" placeholder="Cari laporan…" aria-label="Cari laporan" maxlength="100">
                    {{-- Pertahankan filter yang sedang aktif saat pencarian
                         topbar dikirim (hanya bila query terkait ada). --}}
                    @if (request()->query('status'))
                        <input type="hidden" name="status" value="{{ request()->query('status') }}">
                    @endif
                    @if (request()->query('category_id'))
                        <input type="hidden" name="category_id" value="{{ request()->query('category_id') }}">
                    @endif
                    @if (request()->query('district_id'))
                        <input type="hidden" name="district_id" value="{{ request()->query('district_id') }}">
                    @endif
                    {{-- H11-04: pencarian topbar juga mempertahankan tab
                         Tersembunyi yang sedang aktif. --}}
                    @if (request()->query('hidden'))
                        <input type="hidden" name="hidden" value="1">
                    @endif
                    {{-- Hunt 27 C-r09: mode antrean/Menumpuk juga
                         dipertahankan — mencari dari daftar itu lewat
                         bilah atas tidak diam-diam keluar mode (sama
                         seperti form filter, Hunt 25 C-S1). --}}
                    @if (request()->query('antrean'))
                        <input type="hidden" name="antrean" value="1">
                    @elseif (request()->query('menumpuk'))
                        <input type="hidden" name="menumpuk" value="1">
                    @endif
                    {{-- Hunt 27 C-r09: handler menerima Ctrl+K dan Cmd+K. --}}
                    <kbd class="lc-kbd" aria-hidden="true">Ctrl/⌘K</kbd>
                </form>
                @yield('head-actions')
            </div>
        </div>
    </div>

    <main class="lc-content" id="konten-utama" tabindex="-1">
        @if (session('success'))
            <p class="flash flash-ok" role="status">{{ session('success') }}</p>
        @endif
        @if (session('warning'))
            {{-- Hunt 32 C-r04: peringatan kuning sendiri, beda dari error merah. --}}
            <p class="flash flash-warning" role="alert">{{ session('warning') }}</p>
        @endif
        @if (session('error'))
            <p class="flash flash-rejected" role="alert">{{ session('error') }}</p>
        @endif

        @yield('content')
    </main>
</div>

{{-- Panel detail (drawer) gaya preview: diisi lewat JS dari halaman detail
     laporan; tanpa JS, tautan "Buka Detail" tetap membuka halaman detail. --}}
<div class="lc-drawer-backdrop" id="lc-drawer-backdrop" aria-hidden="true"></div>
<aside class="lc-drawer" id="lc-drawer" aria-label="Detail laporan terpilih" aria-hidden="true">
    <div class="lc-drawer-head">
        <div>
            <p class="lc-drawer-label">Detail Laporan</p>
            <p class="lc-drawer-code"><span class="track-code" id="lc-drawer-code">—</span> <span id="lc-drawer-badges"></span></p>
        </div>
        <button class="lc-drawer-close" type="button" id="lc-drawer-close" aria-label="Tutup detail">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
    </div>
    <div class="lc-drawer-body" id="lc-drawer-body">
        <p class="lc-drawer-loading" role="status">Memuat detail laporan…</p>
    </div>
    <div class="lc-drawer-actions">
        <a class="lc-btn-ghost" id="lc-drawer-open-page" href="{{ route('admin.reports.index') }}">Buka Halaman Detail</a>
    </div>
</aside>

{{-- ZIP #68 (Item 1): toast notifikasi laporan baru — diisi + ditampilkan
     JS polling (public/js/admin.js). URL polling lewat atribut data;
     toast bertahan sampai ditutup/diklik (tanpa auto-hide), tetapi
     angkanya diperbarui turun/hilang mengikuti antrean (Hunt 27 C-r01).
     data-admin-id = kunci baseline localStorage per akun (A-r05);
     data-login-url = tautan masuk ulang bila sesi berakhir (A-r06). --}}
<div class="lc-notif-toast" id="lc-notif-toast" role="status" aria-live="polite" hidden data-poll-url="{{ route('admin.notifikasi-baru') }}" data-admin-id="{{ auth('admin')->id() }}" data-login-url="{{ route('admin.login') }}" data-boleh-antrean="{{ auth('admin')->user()?->boleh('laporan.antrean') ? '1' : '0' }}" data-realtime-tiket-url="{{ route('admin.realtime.tiket') }}">
    <p class="lc-notif-toast-text" id="lc-notif-toast-text"></p>
    <a class="lc-notif-toast-link" href="{{ route('admin.reports.index', ['antrean' => 1]) }}">Lihat</a>
    <button class="lc-notif-toast-close" type="button" id="lc-notif-toast-close" aria-label="Tutup pemberitahuan">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
    </button>
</div>

<script src="{{ asset('js/admin.js') }}?v={{ filemtime(public_path('js/admin.js')) }}" defer></script>
@stack('scripts')
</body>
</html>
