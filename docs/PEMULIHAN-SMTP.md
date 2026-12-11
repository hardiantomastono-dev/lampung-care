# Prosedur Pemulihan bila SMTP Mati / Terkunci dari Akun

Dokumen ini untuk **pemilik/pengelola server** Lampung Care (bukan untuk
pengguna umum, dan bukan halaman di website). Ditulis sesudah Hunt 21
M6 dan diperbarui Hunt 22 M12 mengikuti ZIP #106: kode verifikasi email
khusus **warga**. Yang bergantung pada email yang terkirim (SMTP) adalah
alur warga: **daftar, verifikasi email, kode masuk warga, dan lupa kata
sandi**. **Admin (termasuk Admin Utama) dan akun demo juri masuk tanpa
kode email** — cukup email + kata sandi + bukti manusia — jadi SMTP mati
atau kuota pengirim habis **tidak** mengunci admin dari Dashboard, tetapi
warga tidak bisa daftar/verifikasi/masuk/reset kata sandi sampai
pengiriman email pulih. Aplikasi **sengaja tidak** punya jalan pintas
melewati kode email warga; pemulihannya adalah memulihkan pengiriman
email, bukan menonaktifkan kode warga.

> Jangan pernah menulis kata sandi, kode verifikasi, atau isi `.env`
> di dokumen/chat/tiket. Dokumen ini hanya menyebut **nama**
> pengaturan.

## 1. Gejala dan pemeriksaan awal

Gejala: pesan "Kode verifikasi masuk gagal dikirim" / kode tidak
pernah sampai untuk warga, padahal kata sandi benar (admin tetap bisa
masuk Dashboard tanpa kode).

Periksa berurutan:

1. **Kuota akun pengirim** — akun Gmail pengirim punya batas kirim
   harian; banjir kode masuk bisa menghabiskannya. Tunggu kuota
   pulih (biasanya bergeser 24 jam) atau ganti akun pengirim
   (langkah 2). Selama kuota habis, jangan menyuruh pengguna
   mencoba berulang-ulang — itu tidak mempercepat pemulihan.
2. **Kredensial SMTP** — kata sandi aplikasi (app password) akun
   pengirim bisa dicabut/kedaluwarsa, atau verifikasi 2 langkah
   akun itu berubah. Buat app password baru di akun pengirim.
3. **Log server** — periksa log aplikasi di server untuk kegagalan
   mailer (kelas error-nya saja; isi email/kode tidak pernah
   dicatat di log).

## 2. Memulihkan pengiriman (jalur utama)

Di server (panel hosting / akses berkas server, **bukan** lewat
website):

1. Perbarui pengaturan mail di `.env` server: `MAIL_MAILER`,
   `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`,
   `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.
   Akun pengirim pengganti harus akun yang dikuasai pengelola dan
   app password-nya baru dibuat.
2. Muat ulang konfigurasi aplikasi di server
   (`php artisan config:clear`, lalu restart proses web bila
   hosting membutuhkannya) — server hanya membaca `.env` saat
   dinyalakan/dimuat ulang.
3. Uji kirim: daftar akun uji dengan email pengelola sendiri, atau
   masuk sebagai warga uji dan pastikan kode masuk sampai.
   (Admin masuk tanpa kode sejak ZIP #106 — uji SMTP harus
   lewat alur warga.)
   Hapus akun uji sesudahnya.
4. Beri tahu pengguna untuk mencoba masuk lagi. Kode lama yang
   kedaluwarsa tidak berlaku; pengguna meminta kode baru lewat
   alur masuk/kirim ulang biasa.

## 3. Email salah ketik

- **Staf**: Admin Utama mengoreksinya di Dashboard → Kelola Admin →
  Koreksi Email (wajib konfirmasi kata sandi Admin Utama, tercatat
  di Riwayat Audit, sesi staf itu ditendang). Staf lalu masuk
  dengan email yang benar.
- **Warga**: belum ada koreksi email warga di aplikasi. Warga
  daftar ulang dengan email yang benar (nomor WhatsApp yang sama
  boleh dipakai lagi). Akun lama yang belum terverifikasi tidak
  bisa dipakai masuk.
- **Admin Utama**: ganti email sendiri lewat Dashboard →
  Pengaturan (konfirmasi lewat email baru) **selagi masih bisa
  masuk**. Jangan menunggu sampai terkunci.

## 4. Terkunci total (Admin Utama tidak bisa masuk sama sekali)

Urutan pemulihan:

1. Admin masuk TANPA kode (ZIP #106), jadi SMTP mati tidak
   mengunci Admin Utama — masuk Dashboard tetap bisa dengan
   email + kata sandi + bukti manusia. Pulihkan SMTP (langkah 2)
   supaya warga bisa menerima kode lagi.
2. Bila email Admin Utama sendiri yang tidak bisa menerima email
   (kotak surat hilang/diblokir) dan SMTP sehat: pemilik server
   mengubah alamat email akun Admin Utama **langsung di database
   server** ke email pengelola yang bisa menerima, lewat akses
   hosting/database yang sah milik pengelola sendiri. Sesudah itu
   Admin Utama masuk normal dengan email baru + kata sandi (tanpa kode),
   lalu segera: ganti kata sandi, periksa Riwayat Audit, dan catat
   perubahan manual ini di catatan pengelola (tanggal, siapa, email
   lama → baru). Langkah ini hanya untuk pemilik server; jangan
   pernah meminta/menerima kata sandi dari siapa pun.
3. Bila kata sandi Admin Utama juga hilang **dan** email tidak bisa
   menerima: pemulihan hanya lewat akses server yang sah (reset
   kata sandi akun Admin Utama langsung di server oleh pemilik,
   lalu masuk dengan kata sandi baru itu, ganti kata
   sandi lagi dari Pengaturan, periksa Riwayat Audit). Tidak ada
   jalur pemulihan lewat website untuk keadaan ini — itu disengaja.

## 5. Pencegahan

- Pakai akun pengirim khusus (bukan email pribadi) dan pantau
  kuotanya; pertimbangkan layanan SMTP transaksional sebelum
  pengguna ramai.
- Pastikan email Admin Utama adalah kotak surat yang benar-benar
  dikuasai dan dipantau (konfirmasi ganti email dikirim ke sana);
  uji masuk warga berkode secara berkala.
- Simpan akses hosting/database di tempat aman milik pengelola —
  itulah kunci pemulihan terakhir.
- Jangan menonaktifkan kode masuk/verifikasi email warga sebagai
  "perbaikan sementara": itu membuka seluruh website hanya
  dengan kata sandi.
