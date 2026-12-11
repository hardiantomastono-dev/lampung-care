# Catatan Node.js — Real-Time Lampung Care (ZIP #124)


## Backend sebelumnya apa?

Backend utama Lampung Care dari dulu — dan **tetap** —
**Laravel (PHP)**: login warga/admin, database laporan, dashboard,
Agen AI, semua di Laravel. ZIP ini **tidak mengganti** backend.

## Node.js ditambahkan untuk apa?

Tugasnya satu: **kabar perubahan langsung** (real-time). Dulu
dashboard nanya ke server tiap 30 detik (*polling*). Sekarang,
kalau Node.js jalan, dashboard langsung tahu begitu ada:

- laporan baru masuk,
- status laporan berubah (termasuk langkah Agen AI:
  baru masuk → diperiksa AI → menunggu admin),
- admin lain menyetujui/menolak/menyelesaikan laporan.

Badge antrean dan toast berubah **tanpa refresh**, tidak nunggu
30 detik lagi.

## Cara kerjanya (alur)

1. Ada laporan baru / status berubah di Laravel.
2. Laravel mengirim kabar kecil ke Node lewat HTTP lokal
   (`http://127.0.0.1:3001/publish`) dengan **token rahasia**
   (`REALTIME_TOKEN` di `.env`). Isi kabar hanya: jenis peristiwa,
   judul laporan, status, hitungan antrean. **Nama pelapor, nomor WA,
   kode lacak, isi laporan, foto — tidak pernah dikirim.**
3. Browser admin yang membuka dashboard meminta **tiket singkat**
   (berlaku 5 menit) ke Laravel. Laravel memeriksa dulu: sudah login
   admin? perannya boleh melihat antrean? Kalau tidak, ditolak (403).
4. Browser menyambung ke Node dengan tiket itu (teknologi SSE /
   Server-Sent Events). Node memeriksa tanda tangan tiket, lalu
   meneruskan kabar dari langkah 2 ke browser itu.
5. Begitu kabar tiba, dashboard langsung memeriksa ulang antrean ke
   Laravel (jalur polling yang sama) — jadi angka/toast yang tampil
   tetap dari Laravel, bukan dari Node.

Kenapa browser tidak lewat PHP saja? Server PHP bawaan Windows
cuma punya satu pekerja. Satu sambungan real-time ditahan PHP,
seluruh website ikut macet. Makanya browser nyambung langsung
ke Node, tapi cuma sesudah Laravel kasih tiket.

Node **tidak nyimpan data apa pun**, tidak punya database.
Server-nya (`node-realtime/server.js`) hanya memakai bawaan Node —
**tidak perlu `npm install`** sama sekali.

## Cara menjalankan di laptop (Windows)

Syarat: Node.js terpasang. Cek di PowerShell/CMD:

```
node --version
```

Kalau muncul nomor versi (mis. `v20.x` / `v22.x`), siap. Kalau
"tidak dikenali", pasang Node.js LTS dari https://nodejs.org dulu.

Lalu **sekali saja**, isi token di file `.env` (folder `laravel`):

```
REALTIME_TOKEN=<token acak panjang buatan sendiri, minimal 16 karakter, tanpa spasi/kutip>
```

Contoh membuat token: ketik acak panjang dari keyboard, atau pakai
password manager. Token ini rahasia — jangan dikirim ke chat/repo.

Sesudah itu, setiap mau real-time:

1. Jalankan website seperti biasa (`php artisan serve`).
2. Klik dua kali `node-realtime\jalankan-realtime.bat`
   (token dibaca otomatis dari `.env`), **atau** manual di PowerShell:

   ```
   cd "D:\LAMTIM PROJECT\laravel\node-realtime"
   $env:REALTIME_TOKEN="<token yang sama dengan .env>"
   node server.js
   ```

3. Muncul tulisan `Lampung Care real-time (Node) jalan di
   http://127.0.0.1:3001`. Biarkan jendela itu terbuka.
4. Buka dashboard admin. Kirim laporan uji dari tab lain — badge/toast
   berubah seketika.

**Mematikan:** tutup jendela Node-nya, atau tekan `Ctrl+C` di jendela
itu. Tidak ada yang perlu dibersihkan.

## Kalau Node mati / tidak dijalankan?

Website **tetap berfungsi normal, persis seperti sebelumnya**:
dashboard kembali ke polling 30 detik, laporan tetap bisa dikirim,
status tetap bisa diubah. Real-time hanya mempercepat kabar; bukan
syarat apa pun. Ini dibuktikan tes otomatis (Node mati tidak
menggagalkan kirim laporan / ubah status).

Juga bila `REALTIME_TOKEN` dikosongkan, fitur ini mati total dan
tidak ada sambungan keluar sama sekali.

## Keamanan token

- Token hanya ada di `.env` Laravel dan di proses Node. Token
  **tidak pernah** dikirim ke browser; browser hanya memegang tiket
  5 menit yang tidak berisi data pribadi.
- Node menolak kabar tanpa token yang benar (401) dan menolak
  pelanggan tanpa tiket sah (401). Publik tidak bisa berlangganan.
- Di laptop Node hanya mendengar di `127.0.0.1` (komputer sendiri),
  tidak terbuka ke jaringan/Wi-Fi.
- Ganti token = ubah di `.env`, restart Laravel (`php artisan serve`)
  dan Node. Tiket lama otomatis tidak berlaku.

## Kesiapan deploy (FadeHost nanti)

Belum di-deploy sekarang — ini persiapan saja:

- Laravel tetap aplikasi utama di FadeHost seperti rencana.
- Node perlu dijalankan sebagai proses terpisah di server (bila
  hosting mengizinkan proses Node jangka panjang) dan diberi alamat
  publik HTTPS, mis. `https://realtime.contoh.id`, biasanya lewat
  reverse proxy. Lalu di `.env` produksi:
  - `REALTIME_TOKEN=` token acak baru khusus produksi,
  - `REALTIME_NODE_URL=` alamat Node dari sisi Laravel
    (mis. `http://127.0.0.1:3001` bila satu server),
  - `REALTIME_PUBLIC_URL=https://realtime.contoh.id`
    (alamat dari sisi browser pengunjung/admin).
- Di sisi Node produksi: `REALTIME_ALLOWED_ORIGIN=https://<domain
  situs>` supaya hanya situs Lampung Care yang boleh berlangganan.
- Bila hosting ternyata tidak bisa menjalankan Node jangka panjang,
  tidak masalah: kosongkan `REALTIME_TOKEN`, website jalan penuh
  dengan polling seperti sekarang. Keputusan itu diambil saat deploy,
  bukan sekarang.

## File yang terkait

- `node-realtime/server.js` — server Node (tanpa dependensi).
- `node-realtime/jalankan-realtime.bat` — klik dua kali untuk jalan.
- `node-realtime/test.js` — tes Node (`node --test test.js`).
- `app/Services/RealtimePublisher.php` — Laravel mengirim kabar.
- `app/Observers/ReportRealtimeObserver.php` — pemicu kabar.
- `app/Http/Controllers/AdminRealtimeController.php` — tiket admin.
- Tes PHP: `tests/Feature/Zip124NodeRealtimeTest.php`.
