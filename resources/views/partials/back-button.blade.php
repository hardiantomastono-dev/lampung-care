{{-- Tombol kembali (2026-12-06): kembali ke halaman sebelumnya
     (history.back) bila ada riwayat, kalau tidak ke $fallback.
     Dipakai di semua halaman detail/sub-halaman supaya pengguna
     tidak harus lewat Beranda dulu baru balik lagi. JS-nya di
     app.js (initBackButton); tanpa JS, href $fallback tetap jalan. --}}
<a class="btn btn-back js-back" href="{{ $fallback }}" data-fallback="{{ $fallback }}">&larr; {{ $label ?? 'Kembali' }}</a>
