# resources/views — tampilan semua halaman

Folder ini berisi **tampilan** (teks, susunan, tombol) semua halaman,
file `.blade.php`. Panduan lengkap: `../../PANDUAN-LENGKAP.md` Bab 2–3.

- `layouts/app.blade.php` — kerangka publik: menu atas, bottom-nav HP, footer.
- `layouts/admin.blade.php` — kerangka dashboard admin: sidebar + profil.
- `home.blade.php` — beranda. `auth/` — masuk/daftar/kode/lupa kata sandi.
- `reports/` — permasalahan + form lapor + berhasil. `track/` — lacak.
  `riwayat/` — Riwayat Saya. `darurat/`, `bantuan/`, `about/`, `stories/`.
- `admin/` — dashboard dan semua halaman admin.
- `partials/` — potongan dipakai berulang (kartu laporan, badge status,
  kotak Agen AI, captcha, meta SEO). Mengubah partial mengubah semua
  halaman yang memakainya.
- `emails/` — tampilan email kode verifikasi/lupa kata sandi.
- `errors/` — halaman error (403/404/419/429/500).

Cara mengubah teks: cari potongan teksnya dengan `Ctrl+Shift+F` di VS Code,
ubah di file hasil pencarian, simpan, refresh browser. Teks di dalam
`{{ ... }}` adalah data dari database/controller, bukan teks tetap.
Komentar `{{-- ... --}}` tidak tampil di browser — aman dibaca/diubah.
Logika halaman ada di `app/Http/Controllers/`, alamatnya di `routes/web.php`.
