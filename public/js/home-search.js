/* Beranda — saring kartu Laporan Terverifikasi Terbaru (preview
   .srch) berdasarkan judul/lokasi/kategori (data-q).
   Hunt 21 r07: pencocokan KATA UTUH per token, semedan dengan
   pencarian server /permasalahan (ReportController
   terapkanFilterPublik/whereKataUtuh) — dulu substring frasa
   utuh, jadi "jalan rus" ketemu di beranda tetapi kosong di
   tautan "Lihat semua hasil", dan "a" menandai hampir semua
   kartu cocok. Token "lampung"/"timur" diabaikan di kedua sisi
   (semua laporan memang di Lampung Timur). Pencarian ini hanya
   menyaring kartu yang tampil di seksi ini (maks. 3) — teks
   placeholder + pesan kosong di home.blade.php menyebut itu.
   Dipindah dari <script> inline di resources/views/home.blade.php
   (bug A14: CSP tanpa 'unsafe-inline' — skrip inline pindah ke file). */
(function () {
    'use strict';

    /* Pecah teks jadi kata-kata utuh (huruf/angka), sama seperti
       tokenisasi server: tanda baca yang menempel di kata tidak
       menghalangi kecocokan ("Jalan, rusak!" cocok untuk "jalan"). */
    function kataUtuh(teks) {
        return String(teks || '').toLowerCase().split(/[^a-z0-9]+/).filter(function (k) { return k !== ''; });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var input = document.getElementById('repSearch');
        var none = document.getElementById('repNone');
        // Tautan "Lihat semua hasil di Daftar Permasalahan" di #repNone:
        // href-nya dilengkapi ?q=<kata kunci> supaya /permasalahan
        // membuka hasil pencarian yang sama (ReportController@index
        // menerima parameter q). Tanpa kata kunci, tautan polos.
        var noneLink = document.getElementById('repNoneLink');
        var noneLinkBase = noneLink ? noneLink.getAttribute('href') : null;
        if (!input) return;
        var cards = Array.prototype.slice.call(document.querySelectorAll('.rep .rg .card'));
        input.addEventListener('input', function () {
            var token = kataUtuh(input.value).filter(function (k) {
                return k !== 'lampung' && k !== 'timur';
            });
            var shown = 0;
            cards.forEach(function (card) {
                var kataKartu = kataUtuh(card.getAttribute('data-q') || '');
                var match = token.every(function (k) { return kataKartu.indexOf(k) !== -1; });
                card.style.display = match ? '' : 'none';
                if (match) shown++;
            });
            if (none) none.hidden = shown !== 0;
            if (noneLink && noneLinkBase) {
                var q = input.value.trim();
                noneLink.href = q
                    ? noneLinkBase + '?q=' + encodeURIComponent(q)
                    : noneLinkBase;
            }
        });
    });
})();
