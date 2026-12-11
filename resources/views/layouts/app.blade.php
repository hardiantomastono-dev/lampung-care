{{-- PENANDA ZIP #126 — KERANGKA PUBLIK: menu atas, bottom-nav HP, footer,
     layar loading maskot. Teks menu/tombol bersama diubah DI SINI; isi tiap
     halaman ada di file view halamannya. Warna: public/css/public/ (partial,
     lalu bangun ulang bundle). Peta lengkap: PANDUAN-LENGKAP.md. --}}
{{-- Layout PUBLIK — dibangun ulang dari preview
     lampung-care-final.html (acuan mutlak): nav.top sticky +
     .mhead HP + bottom nav + sprite ikon SVG preview + footer .foot.
     CSS: css/public.css (bundle dari public/css/public/, dibangun dari
     preview). Admin TIDAK memakai layout ini (layouts/admin). --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>@yield('title', 'Lampung Care')</title>
    {{-- Favicon (R11-05, hunt putaran 11): maskot badak, sebelumnya 0 byte
         tanpa <link rel="icon">. --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" type="image/x-icon">
    {{-- Font self-hosted (temuan keamanan 2026-12-07): Playfair Display
         + Poppins dimuat dari public/fonts/ lewat @font-face di
         public/css/public/00-fonts.css — tanpa Google Fonts. --}}
    @include('partials.meta-seo', ['metaJudul' => trim($__env->yieldContent('title', 'Lampung Care — Suara Masyarakat, Langkah Nyata untuk Perubahan')), 'metaDeskripsi' => trim($__env->yieldContent('meta_description')) ?: null])
    {{-- Preload font teks utama + judul supaya teks tidak berkedip
         berganti font (ZIP #125); font lain tetap dimuat CSS. --}}
    <link rel="preload" href="{{ asset('fonts/poppins-400.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('fonts/playfair-display.woff2') }}" as="font" type="font/woff2" crossorigin>
    @yield('preload')
    <link rel="stylesheet" href="{{ asset('css/public.css') }}?v={{ filemtime(public_path('css/public.css')) }}">
</head>
<body>
    <a class="lc-skip" href="#konten-utama">Lewati ke konten utama</a>
    @php
        // Hunt 21 M5: layout publik mengenal guard admin (nama +
        // Keluar), bukan hanya guard web. Hunt 21 r24: tamu
        // (kedua guard kosong) melihat tanda wajib masuk di menu
        // halaman terkunci; Nomor Darurat + Bantuan terbuka untuk tamu (Hunt 22 M6).
        $stafPublik = auth('admin')->user();
        $tamuPublik = ! auth('web')->check() && $stafPublik === null;
    @endphp
    {{-- Intro / layar loading (±1,4 dtk, sekali per sesi) — maskot badak +
         nama "Lampung Care" utuh + bilah muat, di-port dari intro dashboard
         admin. CSS: public/css/public/03-intro.css; logika tampil di
         public/js/app.js (initIntroPublic). Tanpa JS, layar ini
         disembunyikan (noscript) supaya tidak menutupi halaman. --}}
    {{-- H20-r28: kontainer intro TIDAK aria-hidden (berisi tombol
         Lewati yang fokusabel); hanya dekorasi di dalamnya yang
         aria-hidden/alt kosong. --}}
    <div class="lc-intro" id="lc-intro">
        <img class="lc-intro-mascot" src="{{ asset('images/maskot-gajah-melambai.webp') }}" alt="" width="168" height="168" decoding="async">
        <span class="lc-intro-mark" aria-hidden="true"><svg viewBox="0 0 48 32" fill="none"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#e8c766"/><rect x="4" y="26" width="40" height="3.5" fill="#e8c766"/></svg></span>
        <p class="lc-intro-name" aria-hidden="true"><span>L</span><span>A</span><span>M</span><span>P</span><span>U</span><span>N</span><span>G</span><span>&nbsp;</span><span>C</span><span>A</span><span>R</span><span>E</span></p>
        <span class="lc-intro-line" aria-hidden="true"><i></i></span>
        <button class="lc-intro-skip" type="button" id="lc-intro-skip" aria-label="Lewati animasi pembuka">Lewati</button>
    </div>
    <noscript><style nonce="{{ $cspNonce ?? '' }}">.lc-intro{display:none!important}</style></noscript>

    {{-- Sprite ikon SVG (preview): dipakai lewat <svg><use href="#i-..."/></svg>. --}}
    <svg width="0" height="0" style="position:absolute" aria-hidden="true">
        <defs>
            <symbol id="i-home" viewBox="0 0 24 24"><path d="M3 11l9-8 9 8M5 10v10h5v-6h4v6h5V10"/></symbol>
            <symbol id="i-search" viewBox="0 0 24 24"><path d="M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM20 20l-4-4"/></symbol>
            <symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></symbol>
            <symbol id="i-user" viewBox="0 0 24 24"><path d="M12 4a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM4 21c0-4 4-6 8-6s8 2 8 6"/></symbol>
            <symbol id="i-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
            <symbol id="i-mega" viewBox="0 0 24 24"><path d="M3 10v4l12 5V5zM18 9a4 4 0 0 1 0 6M6 14l1 5h3l-1-4"/></symbol>
            <symbol id="i-pin" viewBox="0 0 24 24"><path d="M12 21s7-6.5 7-12a7 7 0 0 0-14 0c0 5.5 7 12 7 12zM12 6.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z"/></symbol>
            <symbol id="i-doc" viewBox="0 0 24 24"><path d="M7 3h8l4 4v14H7zM15 3v4h4M10 12h6M10 16h6"/></symbol>
            <symbol id="i-warn" viewBox="0 0 24 24"><path d="M12 3 2 20h20zM12 10v4.5M12 17.2v.6"/></symbol>
            <symbol id="i-check" viewBox="0 0 24 24"><path d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM8 12l3 3 5-6"/></symbol>
            <symbol id="i-cal" viewBox="0 0 24 24"><path d="M4 5h16v15H4zM4 10h16M8 3v4M16 3v4"/></symbol>
            <symbol id="i-arrow" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></symbol>
            <symbol id="i-map" viewBox="0 0 24 24"><path d="M3 6l6-2 6 2 6-2v14l-6 2-6-2-6 2zM9 4v14M15 6v14"/></symbol>
            <symbol id="i-book" viewBox="0 0 24 24"><path d="M12 6c-2-2-5-2-9-2v14c4 0 7 0 9 2 2-2 5-2 9-2V4c-4 0-7 0-9 2zM12 6v14"/></symbol>
            <symbol id="i-cap" viewBox="0 0 24 24"><path d="M2 9l10-5 10 5-10 5zM6 11v5c3 2 9 2 12 0v-5"/></symbol>
            <symbol id="i-phone" viewBox="0 0 24 24"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8.1 10a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.6 2z"/></symbol>
        </defs>
    </svg>

    @php($tanpaHeader = trim($__env->yieldContent('tanpa-header')) !== '')
    @if (! $tanpaHeader)
    <nav class="top" aria-label="Navigasi utama">
        <a class="logo" href="{{ route('home') }}">
            <svg viewBox="0 0 48 32" aria-hidden="true"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#e8c766"/><rect x="4" y="26" width="40" height="3.5" fill="#e8c766"/></svg>
            <span>LAMPUNG CARE</span>
        </a>
        {{-- Nav atas desktop: 5 item, masing-masing halaman
             terpisah — Beranda, Lapor, Cerita, Lacak, Riwayat Saya.
             Cerita di posisi ke-3 (keputusan user 2026-12-07;
             sebelumnya DIHAPUS 2026-12-06 (A31), DIKEMBALIKAN sebagai
             S-04 hanya lewat URL langsung, lalu ditambahkan ke nav).
             Permasalahan dan Tentang Kami tetap ada sebagai route,
             hanya tidak di nav atas. Di nav atas tidak ada tautan ke
             Tentang; Tentang ada di hamburger + footer, Nomor Darurat
             di hamburger + footer. Peta dan Solusi DIHAPUS 2026-12-06
             (A31) — bukan sekadar tidak ada di nav. --}}
        <div class="links">
            <a href="{{ route('home') }}" @if (request()->routeIs('home')) class="active" aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-home"/></svg>
                Beranda @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif
            </a>
            <a href="{{ route('reports.create') }}" @if (request()->routeIs('reports.create') || request()->routeIs('reports.store') || request()->routeIs('reports.success')) class="active" aria-current="page" @endif>Lapor @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif</a>
            <a href="{{ route('stories.index') }}" @if (request()->routeIs('stories.*')) class="active" aria-current="page" @endif>Cerita @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif</a>
            <a href="{{ route('track.index') }}" @if (request()->routeIs('track.*')) class="active" aria-current="page" @endif>Lacak @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif</a>
            <a href="{{ route('riwayat.index') }}" @if (request()->routeIs('riwayat.*')) class="active" aria-current="page" @endif>Riwayat Saya @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif</a>
        </div>
        <div class="sp"></div>
        {{-- Hunt 21 M5: layout publik mengenal KEDUA guard. Staf
             (guard admin) melihat nama + Dashboard + Keluar di
             halaman publik, bukan tombol Masuk; warga (guard web)
             Keluar seperti semula. "Riwayat Saya" sudah ada di
             .links di atas — jangan ditambah lagi di sini. --}}
        @if (auth('web')->check())
            {{-- ZIP #133: Keluar website hanya menutup sesi website,
                 tidak pernah sesi dashboard. --}}
            <form class="nav-logout" method="POST" action="{{ route('auth.logout') }}">
                @csrf
                <button class="btn" type="submit">Keluar</button>
            </form>
        @else
            <a class="btn" href="{{ route('auth.login') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-user"/></svg>
                Masuk
            </a>
        @endif
        <button class="thbtn hdr-theme" type="button" aria-label="Ganti tampilan gelap atau terang" title="Tampilan gelap / terang">
            <svg viewBox="0 0 24 24" class="ic-moon" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
            <svg viewBox="0 0 24 24" class="ic-sun" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
        </button>
        <a class="btn y" href="{{ route('reports.create') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-plus"/></svg>
            Laporkan Masalah @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif
        </a>
        <div class="hmenu">
            <button class="hbtn" id="dmenu-btn" type="button" aria-label="Menu lainnya" aria-expanded="false" aria-controls="dmenu" aria-haspopup="true"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-menu"/></svg></button>
            <div class="hdrop" id="dmenu" hidden>
                @include('partials.hamburger-menu')
            </div>
        </div>
    </nav>

    <div class="mhead mb">
        <a class="logo" href="{{ route('home') }}">
            <svg viewBox="0 0 48 32" aria-hidden="true"><path d="M4 26 L8 9 L14 20 L19 5 L24 18 L29 5 L34 20 L40 9 L44 26 Z" fill="#e8c766"/><rect x="4" y="26" width="40" height="3.5" fill="#e8c766"/></svg>
            <span>LAMPUNG CARE</span>
        </a>
        <div class="r">
            @if ($stafPublik !== null)
                {{-- ZIP #130: tanpa tombol Dashboard di website. --}}
            @elseif (auth('web')->check())
                <a class="mb-login" href="{{ route('riwayat.index') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-user"/></svg>
                    Riwayat Saya
                </a>
            @else
                <a class="mb-login" href="{{ route('auth.login') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-user"/></svg>
                    Masuk
                </a>
            @endif
            <button class="thbtn hdr-theme" type="button" aria-label="Ganti tampilan gelap atau terang" title="Tampilan gelap / terang">
                <svg viewBox="0 0 24 24" class="ic-moon" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                <svg viewBox="0 0 24 24" class="ic-sun" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
            </button>
            <div class="hmenu">
                <button class="hbtn" id="mmenu-btn" type="button" aria-label="Buka menu" aria-expanded="false" aria-controls="mmenu" aria-haspopup="true"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-menu"/></svg></button>
                <div class="hdrop" id="mmenu" hidden>
                    {{-- Isi sama dengan #dmenu — lihat partials/hamburger-menu. --}}
                    @include('partials.hamburger-menu')
                </div>
            </div>
        </div>
    </div>

    @endif

    <main id="konten-utama" tabindex="-1">
        @yield('content')
    </main>

    {{-- Footer preview (.foot): di semua halaman publik. Tiga tautan —
         Tentang Kami + Bantuan + Nomor Darurat — plus baris copyright
         (dikembalikan atas permintaan user 6 Des; tautan lain tetap
         dibuang). Halaman Peta/Solusi/Cerita tidak ada lagi (dihapus
         A31, 2026-12-06). --}}
    @if (! $tanpaHeader)
    <footer class="foot">
        <nav class="foot-links" aria-label="Tautan lainnya">
            <a href="{{ route('about.index') }}">Tentang Kami @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif</a>
            <a href="{{ route('bantuan.index') }}">Bantuan</a>
            {{-- Nomor Darurat + Bantuan terbuka untuk tamu (Hunt 21 M6, Hunt 22 M6): tanpa tanda. --}}
            <a href="{{ route('darurat.index') }}">Nomor Darurat</a>
        </nav>
        <p>&copy; 2026 Lampung Care. Hak Cipta Dilindungi Undang-Undang.</p>
    </footer>

    {{-- Bottom nav HP (preview .bn): 3 item — Beranda, Lapor (tengah,
         megafon emas terangkat), Lacak. Bilah ini memang didesain
         tetap 3 item — Cerita TIDAK ditambahkan ke sini (keputusan
         user 2026-12-07 hanya untuk nav desktop + hamburger).
         Tentang/Nomor Darurat bisa dibuka lewat hamburger + footer.
         Peta/Solusi DIHAPUS 2026-12-06 (A31) — tidak ada lagi
         sebagai route. --}}
    <nav class="bottom-nav" aria-label="Navigasi bawah">
        <a href="{{ route('home') }}" @if (request()->routeIs('home')) class="active" aria-current="page" @endif @if ($tamuPublik) aria-label="Beranda (wajib masuk)" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-home"/></svg>
            <span>Beranda</span>
            @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif
        </a>
        <a href="{{ route('reports.create') }}" @if (request()->routeIs('reports.create') || request()->routeIs('reports.store') || request()->routeIs('reports.success')) class="mid active" aria-current="page" @else class="mid" @endif @if ($tamuPublik) aria-label="Lapor (wajib masuk)" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-mega"/></svg>
            <span>Lapor</span>
            @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif
        </a>
        <a href="{{ route('track.index') }}" @if (request()->routeIs('track.*')) class="active" aria-current="page" @endif @if ($tamuPublik) aria-label="Lacak (wajib masuk)" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-search"/></svg>
            <span>Lacak</span>
            @if ($tamuPublik)<span class="nav-lock">wajib masuk</span>@endif
        </a>
    </nav>

    @endif

    <script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}" defer></script>
    @stack('scripts')
</body>
</html>
