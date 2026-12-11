{{-- Kode QR kode lacak (ZIP #77) — dipindai untuk membuka
     /lacak/{kode} (wajib masuk; kode tidak disimpan di intended,
     jadi bila belum masuk kode diketik ulang sesudah masuk). QR HANYA tampil di tempat kode lacak itu
     sendiri tampil (halaman sukses pengirim (ZIP #95) + Riwayat terverifikasi
     miliknya) — tidak pernah di halaman publik. $qrDataUri: data URI
     PNG dari QrCodeGenerator (dibuat di controller); $code: kode
     lacak. Bila $qrDataUri kosong (gagal dibuat), tidak ada yang
     dirender — kode lacak tetap tampil seperti biasa. --}}
@if (! empty($qrDataUri) && ! empty($code))
    <figure class="track-qr">
        <img src="{{ $qrDataUri }}" alt="Kode QR untuk melacak laporan Anda" width="180" height="180">
        <figcaption>Scan kode QR ini untuk membuka halaman Lacak (wajib masuk; bila belum masuk di browser itu, masuk dulu lalu masukkan kode lacak di atas — kode harus diketik ulang)</figcaption>
    </figure>
@endif
