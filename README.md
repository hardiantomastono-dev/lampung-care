# Lampung Care — Website Pengaduan Masyarakat Lampung Timur

**Tim:** Tim Lampung Care — SMA N 1 Purbolinggo (Ihsan Sanjaya, Calista Stefani Aghata, Azkha Atmanaya Sutedja, Nayaka Damar Aulya).
**Cabang:** Software Development, Tech League GDGoC IPB 2026/27.
**Tema:** Agentic Era: Human-AI Collaboration — agen AI yang bekerja, manusia yang memutuskan.
**Tagline:** "Peduli Lingkungan, Suarakan Perubahan."

- **Repo:** https://github.com/hardiantomastono-dev/lampung-care
- **Aplikasi live:** https://lampung-care.fadehost.app
- **Video demo:** menyusul (90 detik s.d. 3 menit, satu take, data dummy)
- **Poster:** 1080×1350, QR menyusul setelah live stabil

## 1. Project Header

**Lampung Care** adalah aplikasi web pengaduan masyarakat Kabupaten Lampung Timur.
Warga masuk dengan kode email, melapor dengan foto sebagai bukti, laporan diproses
Agen AI di latar belakang, admin meninjau dan menyetujui, warga melacak status
sampai selesai.

## 2. Key Features (fitur utama)

1. **Masuk warga pakai kode email** — sesudah kata sandi benar, kode 6 digit dikirim
   ke email (berlaku 10 menit, sekali pakai). Admin masuk tanpa kode email.
2. **Melapor dengan foto wajib** — JPG/PNG/WebP maks 5 MB, di-encode ulang,
   EXIF/GPS dihapus. Nomor WA wajib, tampil publik tersamar.
3. **Agen AI (latar belakang, bukan chatbot)** — begitu laporan tersimpan, agen jalan
   otomatis dan memanggil 4 tools berurutan: `ReportClassifier` (saran kategori dari
   7 kategori), `CompletenessChecker` (cek kelengkapan), `UrgencyAssessor` (saran
   urgensi), `RecommendationComposer` (rekomendasi + instansi tujuan). Hasil hanya
   tampil untuk admin di kotak "Hasil Analisis AI" lengkap dengan jejak langkahnya.
   Publik tidak melihat kata "AI" (status tampil "Menunggu Verifikasi").
4. **Human-in-the-loop** — admin menyetujui / menolak (tolak wajib alasan) dan bisa
   mengubah saran AI sebelum diteruskan. Keputusan akhir selalu di tangan manusia.
5. **Lacak status 6 tahap** — baru masuk, diperiksa AI, menunggu admin, diteruskan,
   ditolak, selesai. Lacak pakai kode laporan + WA (verifikasi, tanpa login).
6. **Peta interaktif** — 24 kecamatan + 264 desa Lampung Timur, pin di pusat
   kecamatan laporan (merah menunggu, kuning diteruskan, hijau selesai).
7. **Dukung laporan** — 1 dukungan per laporan per browser, ada batas per IP dan
   per akun; laporan ditolak tidak bisa didukung.
8. **Cerita Masyarakat** — cerita warga berlabel DATA DEMO; dasbor statistik laporan
   per kecamatan/kategori/bulan.
9. **Privasi pelapor** — nama + WA terenkripsi di database, tidak pernah tampil
   publik; laporan yang masih berstatus awal: foto + judul + deskripsi disembunyikan
   dari publik (placeholder "Menunggu verifikasi admin.").
10. **Peran admin** — Admin Utama, Admin, Moderator, Petugas Lapangan, Pengamat.
    Peran membatasi akses beneran, bukan sekadar label.

## 3. Tech Stack

- Bahasa: PHP ^8.3
- Framework: Laravel ^13
- Database: SQLite (lokal); MySQL saat deploy (FadeHost)
- Frontend: Blade + CSS/JS polos (tanpa build step)
- Peta: Leaflet.js (self-hosted, tanpa CDN)
- Font: Plus Jakarta Sans + Fraunces (self-hosted)
- Agen AI: Google Gemini, model `gemini-2.0-flash` (opsional — tanpa kunci, agen
  jalan Mode Aturan, tanpa jaringan)
- Real-time: Node.js kecil untuk kabar langsung dashboard (opsional, tanpa Node
  website tetap jalan normal)
- Pengujian: PHPUnit — 1844 tes / 17831 assertions, 0 gagal (ZIP #137, 11 Des 2026)
- Keamanan: validasi server-side, CSRF, throttle, enkripsi data pelapor,
  SimpleCaptcha buatan sendiri, CSP

## 4. System Prerequisites

- PHP 8.3+ dengan ekstensi: `sqlite3`, `mbstring`, `openssl`, `curl`, `gd`, `exif`
- Composer 2.x
- Node.js 18+ (hanya untuk real-time, opsional)
- Git

## 5. Environment Variables

Salin `.env.example` menjadi `.env` dan isi yang berikut. **Jangan pernah commit
`.env` atau menulis kunci asli di README/chat.**

```
APP_KEY=                 # php artisan key:generate
APP_URL=https://lampung-care.fadehost.app
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=sqlite     # lokal; mysql saat deploy
GEMINI_API_KEY=          # opsional; tanpa ini agen jalan Mode Aturan
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=           # Gmail pengirim kode OTP
MAIL_PASSWORD=<redacted> # Sandi Aplikasi Gmail (bukan kata sandi Gmail)
MAIL_FROM_ADDRESS=       # sama dengan MAIL_USERNAME
ADMIN_PASSWORD=          # kata sandi admin awal, min 12 karakter campuran
DEMO_USER_PASSWORD=      # kata sandi akun demo juri, min 12 karakter campuran
```

## 6. Getting Started

```bash
git clone https://github.com/hardiantomastono-dev/lampung-care.git
cd lampung-care
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve        # buka http://127.0.0.1:8000
```

Tes:

```bash
php artisan test
```

Data demo (preview saja, hapus sebelum penjurian selesai):

```bash
php artisan db:seed --class=DemoReportSeeder   # laporan contoh, label DATA DEMO
php artisan db:seed --class=DemoStorySeeder    # cerita contoh, label DATA DEMO
php artisan db:seed --class=DemoUserSeeder     # akun demo juri (butuh DEMO_USER_PASSWORD di .env)
php artisan demo:clear                          # hapus semua data demo + akun demo
```

Seeder demo TIDAK ikut `DatabaseSeeder` — tidak masuk produksi selama tidak
dijalankan manual.

## 7. Usage Example

**Warga melapor:**

1. Daftar / masuk (kode 6 digit ke email).
2. Buka "Lapor", isi kecamatan + desa + alamat, judul, deskripsi, unggah foto bukti.
3. Kirim, dapat kode lacak + QR.
4. Lacak di `/lacak` dengan kode lacak + WA, status bergerak sampai "Selesai".

**Admin meninjau (human-in-the-loop):**

1. Masuk `/admin` dengan akun admin.
2. Buka laporan, baca kotak "Hasil Analisis AI" (kategori saran, urgensi,
   kelengkapan, rekomendasi, instansi tujuan, jejak langkah, badge mode).
3. Setujui (status maju ke "Diteruskan", instansi terisi dari saran AI) atau Tolak
   (wajib alasan).

## 8. Demo Credentials

**Akun demo juri (bebas kode email, tetap kata sandi + captcha):**

- Email: `demo@lampungcare.local`
- Kata sandi: `LampungCare2026!`

Akun demo dipakai bergantian oleh semua juri — jangan pakai nomor WhatsApp pribadi
saat melapor dari akun demo. Laporan dari akun demo ditandai demo dan bisa
dibersihkan dengan `php artisan demo:clear` sesudah penjurian.

**Peringatan akun bersama (Hunt 22 r01/M9):** akun demo dipakai bergantian oleh
semua pemegang kata sandinya — laporan uji yang dikirim dari akun ini terikat ke
akun demo dan tampil di Riwayat Saya (lengkap dengan kode lacak + nomor WhatsApp
tersamar) untuk pemegang akun demo berikutnya, dan dukungan dari akun ini memakai
jatah dukungan bersama. Karena itu jangan pakai nomor WhatsApp pribadi saat
melapor dari akun demo. Laporan dari akun demo ditandai sebagai demo dan
dibersihkan dengan `php artisan demo:clear` sesudah penjurian; akun demo sendiri ikut dihapus oleh `demo:clear`, dan `deploy:check` memperingatkan bila akun demo masih ada. Jangan mengandalkan akun demo untuk data yang harus bertahan sesudah
penjurian.

**Akun admin utama:** `admin@lampungcare.local` — kata sandi diatur lewat
`ADMIN_PASSWORD` di `.env` (wajib diganti sebelum dibuka untuk umum, jangan tulis
kata sandi di sini).

## 9. License & Acknowledgments

- **Lisensi:** MIT.
- **Ucapan terima kasih:** GDGoC IPB Tech League 2026/27; Google AI Studio (Gemini);
  Laravel; Leaflet + OpenStreetMap; foto Menara Siger oleh buitenzorg812 (Flickr,
  CC BY-SA 2.0); data wilayah 24 kecamatan + 264 desa Lampung Timur.
- **Deklarasi penggunaan AI tools:** asisten AI (Muse) dipakai untuk brainstorming,
  penulisan kode/dokumentasi, debugging, dan refactoring — dideklarasikan di surat
  orisinalitas sesuai aturan guidebook.
- **Data:** semua data yang tampil di video demo dan demo juri adalah data dummy /
  sintetis berlabel DATA DEMO atau data wilayah publik; tidak ada data pribadi warga
  asli tanpa persetujuan tertulis.

---

## Catatan Deploy (internal, bukan bagian lomba)

Dokumentasi proyek ada di luar folder ini:

- `../README.md` — cara menjalankan, struktur, keamanan, checklist sebelum deploy.
- `../BELAJAR.md` — penjelasan cara kerja website selangkah demi selangkah.
- `../BRIEF-DESAIN.md` — brief desain dari user (menu, hero, peta, tracking).
- `PANDUAN-LENGKAP.md` — peta kode dan cara mengubahnya.
- `CATATAN-NODEJS.md` — penjelasan real-time Node.js.

Jalankan dari folder ini:

```bash
php artisan serve   # buka http://127.0.0.1:8000
php artisan test    # harus hijau semua
```

### SEBELUM DEPLOY (wajib)

```bash
php artisan deploy:check          # GAGAL bila APP_DEBUG=true saat APP_ENV=production
composer install --no-dev --optimize-autoloader
composer run release-audit        # composer audit + npm audit
npm ci
npm run build
php artisan migrate --force
php artisan db:seed
php artisan test
```

`.env` produksi: `APP_ENV=production`, `APP_DEBUG=false`,
`APP_URL=https://lampung-care.fadehost.app`, `SESSION_SECURE_COOKIE=true`,
`SESSION_DRIVER=database` (SYARAT deploy — pencabutan sesi admin hanya bekerja
dengan driver database), `LOG_CHANNEL=daily`, `LOG_LEVEL=warning`,
`ADMIN_PASSWORD` terisi kata sandi kuat (minimal 12 karakter + huruf
besar-kecil, angka, simbol — seeder menolak kata sandi lemah).
`deploy:check` hanya MEMERIKSA, tidak mengubah `.env`.

- **HTTPS dipaksa di produksi:** middleware `ForceHttps` mengalihkan semua
  request HTTP ke HTTPS (301) bila `APP_ENV=production`.
- **Trusted proxies:** hanya proxy lokal/jaringan privat yang dipercaya —
  `127.0.0.1`, `::1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`
  (daftar di `bootstrap/app.php`).
- **Penjadwal:** `audit-log:prune` harian hanya jalan bila
  `php artisan schedule:run` dipanggil tiap menit.
- **CSP global:** header Content-Security-Policy dipasang sebagai middleware
  global, jadi halaman 404 dan route health `/up` ikut membawanya.
- **Akun demo juri:** dibuat HANYA manual: isi `DEMO_USER_PASSWORD` di `.env`,
  lalu `php artisan db:seed --class=DemoUserSeeder` (tidak ikut
  `DatabaseSeeder`; env kosong/lemah = seeder gagal). Sesudah penjurian, hapus
  akun demo atau setel `is_demo=false`.
- **Data demo:** `DatabaseSeeder` TIDAK memanggil `DemoReportSeeder` /
  `DemoStorySeeder`. Seed demo hanya manual; hapus dengan
  `php artisan demo:clear`.
- **security.txt:** `public/.well-known/security.txt` berisi kontak peran
  proyek `admin@lampungcare.local` + tanggal Expires.
- **PHP butuh ekstensi exif:** `composer.json` mendeklarasikan `ext-exif`.
