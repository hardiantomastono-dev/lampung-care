/* Lapor Masalah — pemilih foto (preview .lc-up): tampilkan nama file
   + pratinjau. Dipindah dari <script> inline di
   resources/views/reports/create.blade.php (bug A14: CSP tanpa
   'unsafe-inline' — skrip inline pindah ke file).
   Pemeriksaan klien SEBELUM upload: tipe harus JPG/PNG/WebP, ukuran
   maksimal 5 MB, resolusi maksimal 24 megapiksel, lebar/tinggi
   maksimal 8000 piksel di salah satu sisi — angka-angka ini SAMA
   dengan batas server (validasi 'max:5120' + mimes di
   ReportController, batas 24 MP dan 8000 px di PhotoStorage) supaya
   pengguna diberi tahu duluan, bukan sesudah submit gagal. File yang
   tidak lolos ditolak di sini (input dikosongkan) dan pengguna bisa
   memilih ulang; file yang lolos berperilaku seperti sebelumnya. */
(function () {
    'use strict';

    var TIPE_DIDUKUNG = ['image/jpeg', 'image/png', 'image/webp'];
    var MAKS_UKURAN_BYTE = 5 * 1024 * 1024; // 5 MB
    var MAKS_MEGAPIKSEL = 24 * 1000 * 1000; // 24 MP
    var MAKS_DIMENSI_PIKSEL = 8000; // lebar/tinggi maks per sisi (PhotoStorage)

    document.addEventListener('DOMContentLoaded', function () {
        var input = document.getElementById('photo');
        var box = document.getElementById('lcUp');
        var name = document.getElementById('photoName');
        var prev = document.getElementById('photoPrev');
        if (!input || !box || !name || !prev) return;

        /* Tolak file: kosongkan input supaya file yang tidak valid
           tidak ikut ter-upload, sembunyikan pratinjau, tampilkan
           alasan penolakan di tempat nama file. */
        function tolakFoto(pesan) {
            input.value = '';
            box.classList.remove('has');
            name.textContent = pesan;
            prev.hidden = true;
            prev.removeAttribute('src');
        }

        function tipeDidukung(file) {
            if (file.type) {
                return TIPE_DIDUKUNG.indexOf(file.type) !== -1;
            }
            /* Sebagian browser tidak mengisi file.type — fallback ke
               ekstensi nama file. */
            return /\.(jpe?g|png|webp)$/i.test(file.name || '');
        }

        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) {
                box.classList.remove('has');
                name.textContent = 'Belum ada foto dipilih — ketuk untuk memilih dari galeri atau kamera.';
                prev.hidden = true;
                prev.removeAttribute('src');
                return;
            }
            if (!tipeDidukung(file)) {
                tolakFoto('Format foto tidak didukung — pilih foto JPG, PNG, atau WebP.');
                return;
            }
            if (file.size > MAKS_UKURAN_BYTE) {
                tolakFoto('Foto terlalu besar — ukuran maksimal 5 MB. Pilih foto yang lebih kecil.');
                return;
            }
            var reader = new FileReader();
            reader.onload = function (e) {
                /* Periksa resolusi dari hasil baca sebelum menampilkan
                   pratinjau — foto di atas 24 MP ditolak di sini. */
                var img = new Image();
                img.onload = function () {
                    // Cek dimensi per sisi DULU (hunt putaran 8 #15):
                    // foto panorama >8000 px di satu sisi tapi di
                    // bawah 24 MP lolos cek megapiksel, lalu ditolak
                    // server (PhotoStorage). Tolak di sini dengan
                    // pesan yang menyebut batas dimensinya.
                    if (img.naturalWidth > MAKS_DIMENSI_PIKSEL || img.naturalHeight > MAKS_DIMENSI_PIKSEL) {
                        tolakFoto('Foto terlalu besar — lebar atau tinggi foto maksimal 8000 piksel. Pilih foto yang lebih kecil.');
                        return;
                    }
                    if (img.naturalWidth * img.naturalHeight > MAKS_MEGAPIKSEL) {
                        tolakFoto('Foto terlalu besar — resolusi maksimal 24 megapiksel. Pilih foto yang lebih kecil.');
                        return;
                    }
                    box.classList.add('has');
                    name.textContent = file.name;
                    prev.src = e.target.result;
                    prev.hidden = false;
                };
                img.onerror = function () {
                    tolakFoto('Foto tidak dapat dibaca — pilih foto JPG, PNG, atau WebP yang valid.');
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        });
    });
})();
