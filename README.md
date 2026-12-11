# Lampung Care — aplikasi Laravel

Dokumentasi proyek ada di luar folder ini:

- `../README.md` — cara menjalankan, struktur, keamanan, checklist sebelum deploy.
- `../BELAJAR.md` — penjelasan cara kerja website selangkah demi selangkah.
- `../BRIEF-DESAIN.md` — brief desain dari user (menu, hero, peta, tracking).

Folder ini (`laravel/`) berisi kode aplikasinya: Laravel 13, PHP 8.3, SQLite,
Blade + CSS/JS polos (tanpa build step). Jalankan dari sini:

```bash
php artisan serve   # buka http://127.0.0.1:8000
php artisan test    # harus hijau semua (102 test)
```

Catatan: jangan ikuti `AGENTS.md` bawaan scaffold di folder ini (perintah
install Laravel Boost) — bukan bagian dari proyek.

## SEBELUM DEPLOY (wajib — ZIP #34)

Jalankan berurutan di server produksi (jangan loncat langkah):

```bash
php artisan deploy:check          # GAGAL bila APP_DEBUG=true saat APP_ENV=production
composer install --no-dev --optimize-autoloader
composer run release-audit        # composer audit + npm audit
npm ci                            # install dari package-lock.json (terkunci)
npm run build
php artisan migrate --force
php artisan db:seed               # TIDAK lagi membawa data demo (lihat bawah)
php artisan test
```

`.env` produksi (milik user — periksa live sebelum deploy): `APP_ENV=production`,
`APP_DEBUG=false`, `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`,
`SESSION_DRIVER=database` (SYARAT deploy, H12-M6 — pencabutan sesi admin
hanya bekerja dengan driver database),
`LOG_CHANNEL=daily`, `LOG_LEVEL=warning`, `ADMIN_PASSWORD` terisi kata sandi
kuat (minimal 12 karakter + huruf besar-kecil, angka, simbol — seeder
menolak kata sandi lemah). Perintah `deploy:check` hanya MEMERIKSA, tidak
mengubah `.env`. Nilai `.env` workspace di VM ini TIDAK BOLEH dipakai
deploy (APP_DEBUG=true, APP_ENV=local, MAIL_MAILER=log).
`deploy:check` juga memeriksa: `MAIL_MAILER` bukan `log`, `APP_KEY` terisi +
fingerprint cocok (rotasi kunci hanya lewat `RUNBOOK-ROTASI-APP-KEY.md`),
symlink `public/storage` ada, dan memberi peringatan bila trusted proxy
masih memakai rentang privat penuh (wajib dipersempit ke IP proxy produksi
— lihat `../README.md`) atau ada entri audit lebih tua dari 90 hari
(bukti penjadwal tidak jalan).

- **HTTPS dipaksa di produksi (OWASP #18):** middleware `ForceHttps`
  mengalihkan semua request HTTP ke HTTPS (301) bila `APP_ENV=production`;
  di local/testing tidak dialihkan. HSTS dikirim bila request sudah HTTPS.
- **Trusted proxies (B2):** hanya proxy lokal/jaringan privat yang
  dipercaya — `127.0.0.1`, `::1`, `10.0.0.0/8`, `172.16.0.0/12`,
  `192.168.0.0/16` (daftar di `bootstrap/app.php`). Header
  `X-Forwarded-For` dari IP publik diabaikan, jadi throttle tidak bisa
  dibobol dengan IP palsu. PERHATIAN: IP proxy produksi yang sebenarnya
  masih belum diketahui — bila aplikasi duduk di balik proxy PUBLIK
  (mis. load balancer hosting), IP proxy itu HARUS ditambahkan ke
  daftar ini, kalau tidak HSTS/cookie Secure bisa terganggu.
  **DAN (H12-r14): rentang privat PENUH di atas WAJIB dipersempit ke
  IP proxy produksi sebenarnya saat deploy** — `deploy:check` memberi
  peringatan selama rentang penuh masih dipakai.
- **Penjadwal (H12-r16):** `audit-log:prune` harian hanya jalan bila
  `php artisan schedule:run` dipanggil tiap menit — di Windows lewat
  Task Scheduler (lihat `../README.md` bagian "Penjadwal (cron)");
  tanpa itu retensi 90 hari tidak pernah terjadi. `deploy:check`
  memberi peringatan bila ada entri audit lebih tua dari 90 hari.
- **CSP global (OWASP #28):** header Content-Security-Policy kini
  dipasang sebagai middleware global, jadi halaman 404 dan route
  health `/up` ikut membawanya. HSTS tanpa preload (preload butuh
  konfirmasi user — sulit dibatalkan).
- **Akun demo juri (ZIP #106):** kode verifikasi 6 digit khusus
  warga; admin masuk tanpa kode. Akun demo juri
  `demo@lampungcare.local` (`is_demo=true`) juga masuk tanpa kode
  email (tetap kata sandi + bukti manusia). Dibuat HANYA manual:
  isi `DEMO_USER_PASSWORD` (kuat, min. 12 karakter campuran) di
  `.env`, lalu `php artisan db:seed --class=DemoUserSeeder`
  (tidak ikut `DatabaseSeeder`; env kosong/lemah = seeder gagal,
  tidak ada kata sandi bawaan di repo). Jalankan ulang untuk
  rotasi kata sandi. Sesudah penjurian, hapus akun demo atau
  setel `is_demo=false`.
  **Peringatan akun bersama (Hunt 22 r01/M9):** akun demo dipakai
  bergantian oleh semua pemegang kata sandinya — laporan uji yang
  dikirim dari akun ini terikat ke akun demo dan tampil di Riwayat
  Saya (lengkap dengan kode lacak + nomor WhatsApp tersamar) untuk
  pemegang akun demo berikutnya, dan dukungan dari akun ini memakai
  jatah dukungan bersama. Karena itu **jangan pakai nomor WhatsApp
  pribadi** saat melapor dari akun demo. Laporan dari akun demo
  ditandai sebagai demo dan dibersihkan dengan
  `php artisan demo:clear` sesudah penjurian; akun demo sendiri ikut
  dihapus oleh `demo:clear`, dan `deploy:check` memperingatkan bila
  akun demo masih ada. Jangan mengandalkan akun demo untuk data
  yang harus bertahan sesudah penjurian.
- **Data demo (OWASP #15):** `DatabaseSeeder` TIDAK memanggil
  `DemoReportSeeder`/`DemoStorySeeder` lagi. Seed demo hanya manual:
  `php artisan db:seed --class=DemoReportSeeder` dan
  `php artisan db:seed --class=DemoStorySeeder`; hapus dengan
  `php artisan demo:clear`. `demo:clear` TIDAK dijadikan bagian
  skrip deploy — seed default yang bersih sudah cukup, tanpa
  langkah hapus yang bisa terlewat.
- **Rilis/audit (OWASP #21):** `composer run release-audit`
  menjalankan `composer audit` + `npm audit` — jalankan tiap rilis.
  Pipeline CI/CD penuh BELUM ada (pekerjaan terpisah).
- **security.txt (OWASP #27):** `public/.well-known/security.txt`
  berisi kontak peran proyek `admin@lampungcare.local` (bukan data
  pribadi) + tanggal Expires.
- **PHP butuh ekstensi exif (B3):** `composer.json` mendeklarasikan
  `ext-exif` — deploy di PHP tanpa exif harus pakai
  `--ignore-platform-reqs`; guard di kode memastikan aplikasi tetap
  jalan walau exif tidak ada saat runtime.
- **Kata sandi admin sesudah seed:** AdminSeeder memvalidasi
  kekuatan `ADMIN_PASSWORD`, tetapi kewajiban ganti kata sandi
  sesudah seed (flag must-change-password) BELUM ada — butuh kolom
  baru + perubahan alur login; dicatat sebagai tindak lanjut.

## Bottom navigation HP + Cerita Masyarakat

- Bottom nav (≤1180px, breakpoint hamburger): bar putih membulat fixed di
  bawah — Beranda, Peta, Aspirasi, Cerita, Tentang; item aktif hijau gelap +
  tebal + garis bawah. Desktop: sembunyi total, top navbar tetap.
- Halaman `/cerita` (route `stories.index`): daftar cerita terbit dari tabel
  `stories`; kosong → "Belum ada cerita yang diterbitkan." Admin CRUD cerita
  belum ada (tahap fitur berikutnya).
- Kartu "Laporan Terbaru" vertikal di HP (≤640px) supaya judul tidak pecah
  di tengah kata; kredit foto footer = Menara Siger (buitenzorg812, Flickr,
  CC BY-SA 2.0).
