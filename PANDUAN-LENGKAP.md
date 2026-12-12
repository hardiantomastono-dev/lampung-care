# Panduan Lengkap Lampung Care — Peta Kode & Cara Mengubahnya


Dokumen ini untuk pemilik proyek, guru, dan juri. Tujuannya satu: membuka
folder proyek di VS Code tidak lagi membingungkan. Semua penjelasan memakai
bahasa manusia. Tidak ada kata sandi, kunci, atau data pribadi di dokumen ini.

> **Rumus paling penting (hafalkan ini saja):**
> **Alamat halaman** ada di `routes/web.php` → **logika** di
> `app/Http/Controllers/` → **tampilan (teks & gambar halaman)** di
> `resources/views/` → **bentuk data** di `app/Models/` → **struktur tabel**
> di `database/migrations/`.
> Warna & gaya di `public/css/`, gambar di `public/images/`, gerakan/JS di
> `public/js/`.

Semua path di dokumen ini relatif terhadap folder `laravel/`
(di laptop: `D:\LAMTIM PROJECT\laravel`).

---

---

## 1. Peta folder (apa isi tiap folder)


```

laravel/
├── PANDUAN-LENGKAP.md      <- dokumen ini, mulai dari sini
├── CATATAN-NODEJS.md       <- penjelasan real-time Node.js (ringkas di Bab 7)
├── README.md               <- catatan deploy & peringatan penting
├── routes/
│   └── web.php             <- DAFTAR ALAMAT semua halaman (/, /masuk, /lapor, /admin, ...)
├── app/
│   ├── Http/
│   │   ├── Controllers/    <- LOGIKA tiap halaman/fitur (otak per halaman)
│   │   └── Middleware/     <- penjaga pintu (wajib masuk, peran admin, keamanan header)
│   ├── Models/             <- bentuk data: Report, User, Category, Institution, ...
│   ├── Services/           <- pekerjaan khusus: Agen AI, captcha, foto, real-time, pola
│   │   └── AiAgent/        <- AGEN AI (4 tools + deteksi ganda), lihat README di foldernya
│   ├── Mail/               <- isi email kode verifikasi / lupa kata sandi
│   ├── Jobs/               <- pekerjaan latar belakang (analisis laporan)
│   ├── Observers/          <- pemicu otomatis (kabar real-time saat status berubah)
│   └── Support/            <- alat bantu kecil bersama
├── resources/views/        <- TAMPILAN semua halaman (file .blade.php), lihat README di foldernya
│   ├── layouts/            <- kerangka bersama: app (publik) & admin (dashboard)
│   ├── partials/           <- potongan tampilan dipakai berulang (kartu laporan, badge, dll.)
│   ├── home.blade.php      <- beranda
│   ├── auth/               <- masuk, daftar, kode masuk, verifikasi email, lupa kata sandi
│   ├── reports/            <- daftar/detail permasalahan, form lapor, halaman berhasil
│   ├── track/              <- lacak laporan
│   ├── riwayat/            <- Riwayat Saya
│   ├── darurat/ bantuan/ about/ stories/   <- darurat, bantuan, tentang, cerita warga
│   ├── admin/              <- dashboard & semua halaman admin
│   └── emails/             <- tampilan email
├── public/                 <- file yang boleh diakses browser langsung
│   ├── images/             <- GAMBAR & MASKOT (lihat README di foldernya)
│   ├── css/                <- WARNA & GAYA tampilan (lihat Bab 3 — ada aturan bundle!)
│   ├── js/                 <- JavaScript (peta, dashboard, form, dll.)
│   └── fonts/              <- file font (disimpan sendiri, bukan dari Google)
├── database/
│   ├── migrations/         <- riwayat perubahan struktur tabel, urut tanggal
│   └── seeders/            <- pengisi data awal (kategori, wilayah, admin, demo)
├── config/                 <- pengaturan aplikasi (jangan diubah sembarangan)
├── node-realtime/          <- server Node.js kecil untuk kabar langsung dashboard
├── tests/                  <- tes otomatis (bukti fitur tidak rusak)
└── storage/                <- file hasil jalan aplikasi (log, foto laporan) — JANGAN diedit manual

```

Folder yang **tidak perlu dibuka** untuk mengubah tampilan/teks:
`vendor/` (pustaka Laravel, hasil `composer install`), `bootstrap/cache/`,
`storage/framework/`. Mengedit `vendor/` selalu salah — perubahan akan hilang
dan bisa merusak aplikasi.

---

---

## 2. Di mana mengubah TEKS tiap halaman


Teks halaman hampir selalu ada di file tampilannya di `resources/views/`.
Cara tercepat: di VS Code tekan `Ctrl+Shift+F`, ketik potongan teks yang
terlihat di layar, hasil pencarian menunjukkan file-nya. Ubah teksnya,
simpan, refresh browser.

- Beranda (/)
  File tampilan: resources/views/home.blade.php
  Pengatur (controller): HomeController::index

- Masuk / Daftar
  File tampilan: resources/views/auth/login-register.blade.php
  Pengatur (controller): AuthController

- Kode masuk warga
  File tampilan: resources/views/auth/login-code.blade.php
  Pengatur (controller): AuthController

- Verifikasi email
  File tampilan: resources/views/auth/verify-email-code.blade.php
  Pengatur (controller): AuthController

- Lupa kata sandi
  File tampilan: resources/views/auth/forgot-password.blade.php
  Pengatur (controller): AuthController

- Form lapor `/lapor
  File tampilan: resources/views/reports/create.blade.php
  Pengatur (controller): ReportController::create/store

- Lapor berhasil (QR)
  File tampilan: resources/views/reports/berhasil.blade.php
  Pengatur (controller): ReportController::berhasil

- Daftar permasalahan
  File tampilan: resources/views/reports/index.blade.php
  Pengatur (controller): ReportController::index

- Detail permasalahan
  File tampilan: resources/views/reports/show.blade.php
  Pengatur (controller): ReportController::show

- Lacak `/lacak
  File tampilan: resources/views/track/index.blade.php` + `show.blade.php
  Pengatur (controller): TrackController

- Riwayat Saya
  File tampilan: resources/views/riwayat/index.blade.php` + `show.blade.php
  Pengatur (controller): RiwayatController

- Nomor darurat `/darurat
  File tampilan: resources/views/darurat/index.blade.php
  Pengatur (controller): HomeController::darurat

- Bantuan `/bantuan
  File tampilan: resources/views/bantuan/index.blade.php
  Pengatur (controller): HomeController::bantuan

- Tentang `/tentang
  File tampilan: resources/views/about/index.blade.php
  Pengatur (controller): HomeController::about

- Cerita warga
  File tampilan: resources/views/stories/index.blade.php` + `show.blade.php
  Pengatur (controller): StoryController

- Masuk admin
  File tampilan: resources/views/admin/login.blade.php
  Pengatur (controller): AdminAuthController

- Dashboard admin
  File tampilan: resources/views/admin/dashboard.blade.php
  Pengatur (controller): AdminController::dashboard

- Halaman admin lain
  File tampilan: resources/views/admin/` (reports, stories, map, settings, ...)
  Pengatur (controller): AdminController

- Menu atas, footer, bottom-nav HP (publik)
  File tampilan: resources/views/layouts/app.blade.php
  Pengatur (controller): — (kerangka bersama)

- Sidebar & kerangka dashboard
  File tampilan: resources/views/layouts/admin.blade.php
  Pengatur (controller): — (kerangka bersama)

- Kartu laporan (dipakai banyak halaman)
  File tampilan: resources/views/partials/report-card.blade.php

- Kotak hasil Agen AI di admin
  File tampilan: resources/views/partials/ai-analysis-box.blade.php

- Isi email kode
  File tampilan: resources/views/emails/
  Pengatur (controller): app/Mail/


Catatan penting soal teks:

- Teks di dalam `{{ ... }}` adalah **data dari database/logika**, bukan teks
  tetap. Contoh `{{ $report->title }}` = judul laporan dari database.
  Mengubahnya berarti mengubah data atau controller, bukan teks di view.
- Angka statistik beranda adalah **hitungan asli database** (laporan demo
  dikecualikan), bukan angka ketikan. Tempat hitungnya di `HomeController`.
- Nomor telepon darurat: tiap kartu di `darurat/index.blade.php` adalah
  tautan `tel:112`, `tel:110`, dst. Klik kartu → HP menelepon nomor itu.
  Sesederhana itu, memang tidak ada logika rumit di sana.
- Komentar di file Blade ditulis `{{-- ... --}}` dan **tidak tampil** di
  browser. File kunci sudah diberi penanda bagian berkomentar supaya mudah
  dibaca; komentar aman diubah/dihapus, tidak mengubah perilaku.

---

---

## 3. Di mana mengubah GAMBAR, MASKOT, WARNA, FONT, TOMBOL/MENU

---

### Gambar & maskot — `public/images/`


Lihat `public/images/README.md` untuk daftar lengkap. Yang paling sering
ditanyakan:

- **Maskot badak melambai:** `public/images/maskot-gajah-melambai.webp`
  (nama file masih memakai kata "gajah" dari maskot lama, tetapi gambarnya
  sudah badak Sumatra — jangan bingung). Dipakai di layar loading, halaman
  masuk/daftar, masuk admin, dan sidebar admin.
- **Avatar badak profil admin:** `public/images/avatar-gajah-profil.webp`
  (nama file lama juga, gambarnya badak).
- **Foto hero beranda:** `public/images/hero-laptop-user.jpg` (juga gambar
  pratinjau saat tautan dibagikan).
- **Latar peta:** `peta-satelit.jpg` dan `peta-terang.jpg`.
- **Foto laporan contoh (DATA DEMO):** `public/images/demo/`.

Cara mengganti gambar: timpa file-nya dengan gambar baru **bernama sama**,
atau ganti nama file yang disebut di view (cari nama file lama dengan
`Ctrl+Shift+F`). Foto laporan warga **bukan** di folder ini — foto warga
disimpan privat dan hanya tampil lewat route bergerbang status
(`FotoLaporanController`), supaya foto laporan yang belum disetujui tidak
bisa diakses publik.

---

### Warna — `public/css/` (baca aturan bundle ini dulu!)


CSS disusun dari potongan-potongan kecil (*partial*) bernomor urut, lalu
digabung menjadi satu file bundle yang dimuat browser:

- Halaman **publik** (beranda, permasalahan, cerita, tentang, darurat,
  bantuan): partial di `public/css/public/` → bundle `public/css/public.css`.
- Halaman **admin + masuk/daftar/kode** (gaya layar kunci): partial di
  `public/css/app/` → bundle `public/css/app.css`.

**Aturan emas: JANGAN edit `app.css` / `public.css` langsung** (itu hasil
gabungan otomatis, akan tertimpa). Edit partial-nya, lalu jalankan:

```powershell
python public\css\build-css.py

```

(dari folder `laravel`; di sebagian laptop perintahnya `python3`).

Tempat warna utama:

- Warna publik: baris `:root{--g:#1f3d2b;--y:#f4b41a;...}` di
  `public/css/public/01-preview.css` (`--g` hijau utama, `--y` kuning aksen,
  `--c` krem latar, `--t` warna teks).
- Warna admin/masuk: blok `:root { ... }` di `public/css/app/01-base.css`
  (palet resmi: Forest Green `#263D35`, Golden Yellow `#E5A900`,
  Soft Gold `#F2CB70`, Warm Cream `#F5F2E9`).
- Warna aksen dashboard juga bisa diganti dari halaman **Pengaturan admin**
  tanpa menyentuh kode (tersimpan di database, menimpa variabel CSS saat
  halaman dimuat — lihat `resources/views/layouts/admin.blade.php`).

Mengubah satu variabel warna mengubah semua tempat yang memakainya. Itu cara
paling aman mengubah warna; jangan mengganti kode warna satu-satu di banyak
tempat.

---

### Font


Font disimpan sendiri di `public/fonts/` (tidak mengambil dari Google,
supaya cepat dan tidak bergantung pihak ketiga):

- Publik: **Poppins** (teks) + **Playfair Display** (judul aksen) —
  dideklarasikan di `public/css/public/00-fonts.css`.
- Admin/masuk: **Plus Jakarta Sans** (teks) + **Fraunces** italic (aksen) —
  dideklarasikan di awal `public/css/app/01-base.css`.

Ganti font = ganti file `.woff2` di `public/fonts/` + nama font di deklarasi
`@font-face` dan variabel `--font`, lalu bangun ulang bundle CSS.

---

### Tombol & menu


- **Teks & tujuan tombol/menu publik** (navbar atas, bottom-nav HP, footer):
  `resources/views/layouts/app.blade.php`.
- **Menu sidebar dashboard admin:** `resources/views/layouts/admin.blade.php`.
- **Tombol di dalam halaman** (mis. tombol Lapor di beranda): file view
  halaman itu sendiri (Bab 2).
- **Bentuk/warna tombol:** CSS — publik di `public/css/public/`
  (kelas `.btn`), admin di `public/css/app/04-tombol.css` dan
  `13-admin.css`. Sesudah mengubah partial, bangun ulang bundle.

---

---

## 4. Alur satu klik: routes → controller → view → model


Contoh nyata: warga membuka beranda.

1. Browser meminta alamat `/`.
2. `routes/web.php` mencocokkan `/` → `HomeController::index`, dan penjaga
   pintu (middleware `wajib-masuk`) memeriksa: sudah masuk? Kalau belum,
   diarahkan ke halaman Masuk. (Terbuka untuk tamu hanya Masuk, Daftar,
   kode, verifikasi email, lupa kata sandi, masuk admin, Nomor Darurat,
   dan Bantuan.)
3. `HomeController` mengambil data lewat **Model** (mis. `Report`,
   `Category`) dari database, menghitung statistik, lalu menyerahkan data
   ke tampilan.
4. `resources/views/home.blade.php` menggambar halaman: teks tetap dari
   file itu + data dari controller di dalam `{{ ... }}`.
5. Browser menerima HTML jadi, lalu memuat `public/css/public.css`,
   gambar dari `public/images/`, dan JS dari `public/js/`.

Contoh kedua: warga mengirim laporan (`POST /lapor`).

1. `routes/web.php` → `ReportController::store`.
2. Controller memeriksa isian (validasi), batas kiriman (anti-spam),
   captcha, lalu menyimpan laporan lewat Model `Report` ke database.
   Nama & nomor WA pelapor **dienkripsi** sebelum disimpan (Bab 8).
3. Agen AI langsung memeriksa laporan itu di latar belakang (Bab 6):
   status berjalan `baru_masuk` → `diperiksa_ai` → `menunggu_admin`.
4. Warga diarahkan ke halaman berhasil berisi kode lacak + QR.
5. Admin melihat laporan di dashboard (kabar langsung via Node bila
   dijalankan, Bab 7), lalu menyetujui/meneruskan/menolak. Status berubah
   dan warga bisa melihatnya lewat `/lacak` dengan kode lacaknya.

Status laporan yang dikenal sistem: `baru_masuk`, `diperiksa_ai`,
`menunggu_admin`, `diteruskan`, `ditolak`, `selesai`.

---

---

## 5. Backend: Laravel (utama) + Node.js (pembantu real-time)


**Backend utama adalah Laravel (PHP 8.3, Laravel 13)** — semua hal penting
di sana: masuk/daftar, database laporan, dashboard admin, Agen AI,
keamanan. Database lokal memakai **SQLite** (satu file); saat deploy nanti
rencananya pindah ke MySQL (keputusan pemilik, diingatkan saat deploy).

**Node.js hanya pembantu satu tugas:** memberi kabar langsung ke dashboard
admin saat ada laporan baru / status berubah, supaya badge & notifikasi
berubah tanpa refresh dan tanpa menunggu polling 30 detik. Node tidak
menyimpan data apa pun dan tidak punya database. Kalau Node mati/tidak
dijalankan, website tetap berfungsi normal dengan polling seperti
sebelumnya. Penjelasan lengkap + cara menjalankan: `CATATAN-NODEJS.md`.
File-nya: `node-realtime/server.js` (tanpa `npm install`),
`app/Services/RealtimePublisher.php` (Laravel mengirim kabar),
`app/Http/Controllers/AdminRealtimeController.php` (tiket masuk dashboard).

Kenapa dua-duanya? Laravel kuat untuk logika + database + keamanan.
Sambungan real-time yang ditahan lama tidak cocok di server PHP bawaan
Windows (satu pekerja — satu sambungan bisa memblokir seluruh website),
sedangkan Node memang dirancang menahan banyak sambungan ringan. Jadi
masing-masing mengerjakan yang paling cocok untuknya.

---

---

## 6. Agen AI: 4 tools + jejak + deteksi ganda + peringatan pola


Agen AI bekerja **di latar belakang, bukan chatbot**. Setiap laporan baru
diperiksa otomatis oleh `app/Services/AiAgent/AiAgentService.php` yang
menjalankan empat alat pemeriksaan (*tools*):

1. **Klasifikasi** — `ReportClassifier.php`: menebak kategori laporan yang
   paling cocok.
2. **Kelengkapan** — `CompletenessChecker.php`: memeriksa isi laporan
   cukup lengkap atau masih kurang (judul, deskripsi, lokasi, foto, ...).
3. **Urgensi** — `UrgencyAssessor.php`: menilai tingkat mendesak.
4. **Rekomendasi** — `RecommendationComposer.php`: menyusun saran tindakan
   + dinas tujuan untuk admin.

Ditambah dua pemeriksa pendukung:

- **Deteksi laporan ganda** — `DuplicateDetector.php`: menandai laporan
  lain yang mirip (kecamatan sama dan isi teks mirip) supaya admin tahu
  kemungkinan laporan yang sama dikirim dua kali. Hanya tanda, tidak
  menghapus/menolak apa pun.
- **Peringatan pola** — `app/Services/PeringatanPola.php`: bila kategori +
  wilayah yang sama berulang dalam waktu pendek (bawaan: ≥3 laporan dalam
  7 hari), dashboard menampilkan peringatan bahasa manusia. Hanya
  peringatan, tidak mengubah status apa pun.

**Jejak agen (transparansi):** setiap langkah pemeriksaan dicatat apa
adanya dan ditampilkan ke admin di kotak "Hasil Analisis AI" (panel Jejak
Agen AI) — admin bisa melihat agen memeriksa apa dan menyimpulkan apa,
bukan sekadar hasil akhir. Tampilannya:
`resources/views/partials/ai-analysis-box.blade.php`.

**Mode Aturan vs Gemini:** tanpa kunci API, agen berjalan dalam **Mode
Aturan** (pemeriksaan kata kunci/logika di kode sendiri, tanpa internet).
Bila `GEMINI_API_KEY` diisi di `.env`, klasifikasi/rekomendasi dibantu
model Gemini (`GeminiClient.php`); bila Gemini gagal, agen otomatis
kembali ke Mode Aturan dan mencatatnya jujur di jejak. Kunci hanya dibaca
dari `.env`, tidak pernah tampil di halaman/log/database.

**Human-in-the-loop (manusia penentu akhir):** agen hanya memeriksa dan
memberi rekomendasi. Menyetujui, meneruskan ke dinas, menolak, dan
menyelesaikan laporan **selalu keputusan admin manusia**. Publik tidak
pernah melihat kata "AI" — di halaman lacak statusnya tertulis
"Menunggu Verifikasi".

---

---

## 7. (Sudah diringkas di Bab 5) — Node.js real-time


Rujukan lengkapnya `CATATAN-NODEJS.md`. Intinya: Laravel mengirim kabar
kecil ke Node dengan token rahasia (isi kabar hanya jenis peristiwa, judul,
status, hitungan antrean — **nama pelapor, nomor WA, kode lacak, isi
laporan, dan foto tidak pernah dikirim**); browser admin meminta tiket
singkat 5 menit ke Laravel sesudah terbukti login admin dan perannya boleh;
baru kemudian browser menyambung ke Node. Publik tidak bisa berlangganan.

---

---

## 8. Keamanan (yang menjaga data warga)


- **Kata sandi tidak pernah disimpan apa adanya.** Yang disimpan hanya
  *hash* satu arah (bcrypt bawaan Laravel). Bahkan admin/pemilik tidak bisa
  melihat kata sandi warga; lupa kata sandi ditangani lewat kode sekali
  pakai ke email, bukan dengan "mengirim kata sandi lama".
- **Data pelapor terenkripsi.** Nama pelapor dan nomor WhatsApp tersimpan
  terenkripsi di database (kuncinya `APP_KEY` di `.env` — karena itu
  `APP_KEY` tidak boleh hilang/berubah sembarangan, dan `.env` tidak boleh
  dibagikan). Nomor WA warga yang sudah daftar juga terenkripsi. Di publik,
  nomor WA hanya tampil tersamar (sebagian digit diganti `****`).
- **Laporan belum disetujui disembunyikan dari publik.** Foto, judul, dan
  deskripsi laporan berstatus awal tidak tampil di halaman publik sampai
  admin meneruskannya (tampil placeholder "Menunggu verifikasi admin.").
  Laporan ditolak tidak pernah tampil publik. Pemilik laporan yang
  terverifikasi tetap bisa melihat laporannya sendiri di Riwayat Saya.
- **Kode lacak itu rahasia.** Alamat publik laporan memakai pengenal acak
  lain (`public_id`), bukan kode lacak. Riwayat Saya wajib verifikasi kode
  lacak + nomor WA.
- **Kode masuk 6 digit khusus warga.** Sesudah kata sandi benar, warga
  memasukkan kode yang dikirim ke email sebelum sesi penuh diberikan.
  Admin masuk tanpa kode email (tetap kata sandi + bukti manusia/captcha).
  Akun demo juri juga bebas kode supaya penjurian lancar — jangan memakai
  nomor WA pribadi saat melapor dari akun demo.
- **Peran admin membatasi akses beneran, bukan sekadar label:**
  Admin Utama (semua + kelola admin), Admin (operasional penuh),
  Moderator (periksa/setujui/tolak/teruskan; tanpa hapus permanen &
  pengaturan situs), Petugas Lapangan (laporan diteruskan + update tindak
  lanjut), Pengamat (hanya melihat). Penjaganya di
  `app/Http/Middleware/EnsurePeran.php` + peta izin di `app/Models/User.php`.
- **Captcha buatan sendiri** (`app/Services/SimpleCaptcha.php`) di form
  masuk/daftar/lapor untuk menahan robot, tanpa layanan pihak ketiga.
- **Anti-spam laporan:** batas kiriman per IP dan per nomor WA dalam
  jendela geser 24 jam; dukungan laporan juga dibatasi.
- **Header keamanan & CSP** dipasang di semua halaman
  (`app/Http/Middleware/ContentSecurityPolicy.php`), HTTPS dipaksa di
  produksi, dan foto laporan hanya dilayani lewat route bergerbang status.
- **Riwayat audit admin** mencatat siapa melakukan apa di dashboard.

Yang **tidak boleh** dilakukan: membagikan file `.env`, mengunggah database
ke repo publik, menaruh kunci API di kode/chat, atau mematikan pemeriksaan
keamanan demi "biar cepat".

---

---

## 9. Database & migrasi


- Struktur tabel didefinisikan berurutan di `database/migrations/`
  (nama file diawali tanggal — urutan itu adalah riwayat perubahan skema).
- Tabel inti: `users` (warga + admin + peran), `reports` (laporan,
  termasuk hasil & jejak Agen AI), `categories`, `institutions` (dinas),
  `districts`/`villages` (kecamatan/desa), `stories` (cerita warga),
  `report_supports` (dukungan), `report_status_histories` (riwayat status),
  `admin_audit_logs`, `settings`, tabel kode verifikasi/OTP, dan
  `report_duplicate_marks` (tanda laporan ganda).
- Bentuk data & relasinya dibaca lewat Model di `app/Models/`
  (`Report.php` paling besar — di sana status, enkripsi pelapor, dan aturan
  tampil publik didefinisikan).
- Data awal (kategori, wilayah, dinas, akun admin) diisi seeder di
  `database/seeders/`. Data contoh berlabel **DATA DEMO** hanya diisi
  manual dan bisa dibersihkan; seed bawaan tidak membawa data demo.
- Perintah terkait (dari folder `laravel`):
  - `php artisan migrate` — menerapkan migrasi yang belum jalan.
    **Hanya jalankan bila catatan rilis ZIP menyebut ada migrasi.**
  - `php artisan db:seed` — mengisi data awal.
  - Jangan mengedit file migrasi lama yang sudah pernah jalan; perubahan
    skema selalu lewat file migrasi baru.

---

---

## 10. Cara menjalankan di laptop (persis, Windows PowerShell)


Syarat: PHP 8.3+ dan Composer terpasang (Node.js hanya bila mau real-time).

```powershell
cd "D:\LAMTIM PROJECT\laravel"
php artisan optimize:clear
php artisan serve

```

Lalu buka `http://127.0.0.1:8000` di Chrome. Biarkan jendela PowerShell
itu terbuka selama website dipakai; berhenti dengan `Ctrl+C`.

Catatan yang sering bikin bingung:

- Path `D:\LAMTIM PROJECT\...` **wajib dikutip** karena ada spasi. Tanpa
  tanda kutip, PowerShell memecahnya jadi dua perintah dan gagal.
- `php artisan optimize:clear` wajib sesudah memasang ZIP baru / mengubah
  file, supaya cache tampilan & konfigurasi lama dibersihkan. Gejala cache
  basi: halaman "tidak berubah" padahal file sudah diganti.
- Sesudah mengubah `.env`, server harus di-restart (`Ctrl+C` lalu
  `php artisan serve` lagi) — `.env` hanya dibaca saat server mulai.
- Migrasi hanya bila catatan ZIP menyebutnya:
  `php artisan migrate` (sesudah backup folder dulu).
- Real-time Node (opsional): klik dua kali
  `node-realtime\jalankan-realtime.bat` sesudah `REALTIME_TOKEN` diisi di
  `.env` — detail di `CATATAN-NODEJS.md`. Tanpa Node pun website normal.
- Halaman terlihat versi lama? Refresh paksa `Ctrl+F5`, dan pastikan yang
  dibuka tab baru (bukan tab lama sebelum server di-restart).

---

---

## 11. Cara mengetes (membuktikan tidak rusak)


```powershell
cd "D:\LAMTIM PROJECT\laravel"
php artisan test

```

Semua tes harus hijau. Tes ada di `tests/Feature/` (perilaku halaman &
fitur) dan `tests/Unit/`; nama file `ZipNNN...Test.php` menandai fitur dari
rilis ZIP nomor itu. Tes Node real-time: `node --test test.js` di folder
`node-realtime`. Kebiasaan proyek ini: setiap perubahan disertai tes, dan
rilis hanya dikirim sesudah suite penuh hijau — jadi kalau sesudah
mengubah sesuatu ada tes merah, perubahan itu yang perlu diperiksa, bukan
tesnya yang dihapus.

---

---

## 12. Jawaban siap pakai untuk guru / juri


**Backend-nya apa?**
"Backend utama Laravel (PHP) — login, database laporan, dashboard admin,
dan Agen AI semua di Laravel. Node.js hanya pembantu kecil untuk kabar
langsung ke dashboard admin; tanpa Node pun website jalan normal."

**Kenapa Laravel + Node, bukan satu saja?**
"Laravel kuat dan aman untuk logika, database, dan hak akses. Sambungan
real-time yang ditahan lama tidak cocok di server PHP bawaan, sedangkan
Node memang dirancang untuk banyak sambungan ringan. Jadi masing-masing
mengerjakan yang paling cocok, dan Node tidak menyimpan data apa pun."

**Di mana mengubah teks/gambar/warna halaman X?**
"Teks halaman ada di `resources/views/`, gambar di `public/images/`,
warna di variabel CSS `public/css/` (partial, lalu bangun ulang bundle).
Alamat halaman di `routes/web.php`, logikanya di Controller, bentuk data
di Model. Semua dipetakan di `PANDUAN-LENGKAP.md`."

**Bagaimana Agen AI bekerja? Itu chatbot?**
"Bukan chatbot. Agen bekerja di latar belakang: setiap laporan baru
diperiksa empat alat — klasifikasi kategori, cek kelengkapan, nilai
urgensi, susun rekomendasi — plus deteksi laporan ganda. Hasil dan jejak
langkahnya ditampilkan ke admin. Keputusan akhir selalu manusia
(human-in-the-loop): agen tidak pernah meneruskan atau menolak laporan
sendiri. Tanpa kunci API ia berjalan dalam Mode Aturan; dengan kunci
Gemini ia dibantu model bahasa, dan kegagalan Gemini otomatis kembali ke
Mode Aturan."

**Data pelapor aman?**
"Nama dan nomor WA pelapor tersimpan terenkripsi, di publik nomor WA
tersamar, foto/judul laporan belum disetujui disembunyikan sampai admin
meneruskannya, kode lacak rahasia, dan kata sandi hanya disimpan sebagai
hash satu arah. Peran admin juga membatasi siapa boleh melakukan apa."

**Alur lengkapnya bagaimana?**
"Warga daftar/masuk dengan kode email → melapor dengan foto → Agen AI
memeriksa dan memberi rekomendasi → admin menyetujui/meneruskan ke dinas
atau menolak → status diperbarui, dashboard admin menerima kabar langsung
via Node, dan warga melacak tindak lanjutnya dengan kode lacak."

**Kenapa kodenya banyak?**
"Karena fiturnya banyak dan keamanannya dijaga: melapor, lacak, riwayat,
peta, cerita, dashboard berperan, Agen AI, real-time, dan lebih dari
seribu tes otomatis. Strukturnya per folder sesuai tugasnya, dan panduan
ini memetakan semuanya."

**Data yang tampil ini asli?**
"Yang berlabel DATA DEMO adalah data contoh untuk pengujian, bukan data
warga asli. Statistik beranda menghitung laporan asli dan mengecualikan
demo."

**Tombol telepon darurat itu bagaimana cara kerjanya?**
"Tiap kartu di halaman darurat adalah tautan `tel:` berisi nomornya
(112, 110, 113, 119, dst.) di `resources/views/darurat/index.blade.php`.
Diklik, HP langsung menelepon. Memang sesederhana itu."

---

---

## 13. Daftar berkas penting per fitur (cheat sheet)


- Alamat semua halaman
  Berkas kunci: routes/web.php

- Beranda, darurat, bantuan, tentang
  Berkas kunci: app/Http/Controllers/HomeController.php`, `resources/views/home.blade.php`, `darurat/`, `bantuan/`, `about/

- Masuk/daftar/kode warga, lupa kata sandi
  Berkas kunci: AuthController.php`, `resources/views/auth/`, `app/Services/KodeMasukService.php

- Masuk admin
  Berkas kunci: AdminAuthController.php`, `resources/views/admin/login.blade.php

- Melapor + berhasil/QR
  Berkas kunci: ReportController.php`, `resources/views/reports/

- Lacak & Riwayat Saya
  Berkas kunci: TrackController.php`, `RiwayatController.php`, `resources/views/track/`, `riwayat/

- Dashboard & kelola laporan admin
  Berkas kunci: AdminController.php`, `resources/views/admin/

- Peran admin
  Berkas kunci: app/Models/User.php` (peta izin), `app/Http/Middleware/EnsurePeran.php

- Agen AI 4 tools + jejak + ganda
  Berkas kunci: app/Services/AiAgent/` (ada README-nya), `partials/ai-analysis-box.blade.php

- Peringatan pola
  Berkas kunci: app/Services/PeringatanPola.php

- Real-time Node
  Berkas kunci: node-realtime/server.js`, `app/Services/RealtimePublisher.php`, `AdminRealtimeController.php`, `CATATAN-NODEJS.md

- Peta & pin
  Berkas kunci: MapController.php`, `public/js/preview-map.js`, `public/js/admin-map.js

- Foto laporan bergerbang
  Berkas kunci: FotoLaporanController.php`, `app/Services/PhotoStorage.php

- Cerita warga
  Berkas kunci: StoryController.php`, `resources/views/stories/

- Dukung laporan
  Berkas kunci: SupportController.php`, `app/Services/SupportService.php

- Captcha
  Berkas kunci: app/Services/SimpleCaptcha.php`, `resources/views/partials/captcha.blade.php

- Email kode
  Berkas kunci: app/Mail/`, `resources/views/emails/

- Warna & gaya
  Berkas kunci: public/css/public/` + `public/css/app/` (partial) → `python public\css\build-css.py

- Gambar & maskot
  Berkas kunci: public/images/` (ada README-nya)

- Font
  Berkas kunci: public/fonts/`, `public/css/public/00-fonts.css`, `public/css/app/01-base.css

- Struktur tabel
  Berkas kunci: database/migrations/`, Model di `app/Models/

- Tes otomatis
  Berkas kunci: tests/Feature/`, `tests/Unit/


---

---

## 14. Aturan aman saat mengubah kode sendiri


1. **Backup dulu** (salin folder `laravel` atau simpan ZIP terakhir)
   sebelum mengubah apa pun.
2. Ubah **satu hal**, simpan, refresh, lihat hasilnya. Jangan mengubah
   banyak hal sekaligus — kalau rusak, tidak ketahuan yang mana penyebabnya.
3. Teks/gambar/warna aman diubah di tempatnya (Bab 2–3). Logika di
   Controller/Model/Service dan file di `config/`, `database/migrations/`
   lama, serta `.env` jangan diubah tanpa paham akibatnya.
4. Jangan pernah mengedit `vendor/`, bundle CSS (`app.css`/`public.css`),
   atau file di `storage/` secara manual.
5. Sesudah mengubah CSS partial: bangun ulang bundle. Sesudah memasang ZIP
   atau mengubah file: `php artisan optimize:clear`.
6. Jalankan `php artisan test` sesudah perubahan yang menyentuh logika.
7. Jangan membagikan `.env`, database, atau kunci API ke siapa pun —
   termasuk ke chat dan repo publik.
