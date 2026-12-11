{{-- Isi hamburger — SATU sumber untuk #dmenu (desktop) dan #mmenu (HP)
     di layouts/app.blade.php. Isi FINAL (2026-12-06, perintah user —
     isi ulang total, menggantikan daftar lama; ditambah "Permasalahan"
     6 Des atas permintaan user): 8 baris, urut: Cari laporan,
     Permasalahan, Cerita (ditambah 7 Des 2026, keputusan user —
     posisi ke-3), Nomor Darurat, Bantuan, Riwayat Saya,
     Masuk/Keluar, Tentang Lampung Care. Peta dan Solusi DIHAPUS
     2026-12-06 (A31) — bukan sekadar tidak di menu. "Pantau"
     DIHAPUS 2026-12-06 atas permintaan user ("pantau buang aja") —
     bukan sekadar tidak di menu.
     Beranda/Lacak/Laporkan Masalah sudah ada di bottom nav + nav atas,
     jadi tidak di menu. Hunt 21 M5: staf (guard admin) melihat
     Dashboard + Keluar di sini; Hunt 21 r24: tamu melihat tanda
     wajib masuk di halaman terkunci (Nomor Darurat + Bantuan terbuka). --}}
@php
    $stafMenu = $stafPublik ?? auth('admin')->user();
    $tamuMenu = $tamuPublik ?? (! auth('web')->check() && $stafMenu === null);
@endphp
<a class="search" href="{{ route('reports.index') }}">
    Cari laporan... @if ($tamuMenu)<span class="nav-lock">wajib masuk</span>@endif
    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
</a>
<a href="{{ route('reports.index') }}" @if (request()->routeIs('reports.index') || request()->routeIs('reports.show')) class="active" aria-current="page" @endif>Permasalahan @if ($tamuMenu)<span class="nav-lock">wajib masuk</span>@endif</a>
<a href="{{ route('stories.index') }}" @if (request()->routeIs('stories.*')) class="active" aria-current="page" @endif>Cerita @if ($tamuMenu)<span class="nav-lock">wajib masuk</span>@endif</a>
<a href="{{ route('darurat.index') }}" @if (request()->routeIs('darurat.*')) class="active" aria-current="page" @endif>Nomor Darurat</a>
<a href="{{ route('bantuan.index') }}" @if (request()->routeIs('bantuan.*')) class="active" aria-current="page" @endif>Bantuan</a>
<a href="{{ route('riwayat.index') }}" @if (request()->routeIs('riwayat.*')) class="active" aria-current="page" @endif>Riwayat Saya @if ($tamuMenu)<span class="nav-lock">wajib masuk</span>@endif</a>
@if (auth('web')->check())
    <form method="POST" action="{{ route('auth.logout') }}">
        @csrf
        <button class="hdrop-link" type="submit">Keluar</button>
    </form>
@else
    <a href="{{ route('auth.login') }}" @if (request()->routeIs('auth.*')) class="active" aria-current="page" @endif>Masuk</a>
@endif
<a href="{{ route('about.index') }}" @if (request()->routeIs('about.*')) class="active" aria-current="page" @endif>Tentang Lampung Care @if ($tamuMenu)<span class="nav-lock">wajib masuk</span>@endif</a>
