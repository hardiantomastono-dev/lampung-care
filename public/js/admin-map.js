/* ==========================================================================
   LAMPUNG CARE — PETA ADMIN STATIS (tanpa Leaflet / tanpa CDN)
   --------------------------------------------------------------------------
   Latar basemap terang statis (peta-terang.jpg — ubin OSM wilayah yang
   SAMA dengan peta-satelit.jpg lama) + pin JS dari data nyata ($markers dari
   controller, tanpa nama pelapor / nomor WA). Proyeksi lat/lng -> %
   SAMA dengan peta publik (dikalibrasi untuk cakupan gambar ini):
       x% = ((lng - 105.05) / 1.10 * 100 - 49) * 1.25 + 49
       y% = (-4.55 - lat) / 1.13 * 100
   Pin = lingkaran bernomor berekor (.lc-pin), warna menurut status dari
   server; pin merah berdenyut bila mendesak.
   Klik pin -> LANGSUNG ke halaman detail laporan (m.url), tanpa popup.
   Zoom +/- (skala 1–2,5) + geser saat diperbesar, seperti peta publik.
   Tombol kompas mereset tampilan (zoom 1, posisi awal); tombol info (i)
   menampilkan/menyembunyikan kartu "Cara memakai peta".
   Basemap dibuat lebih hidup lewat filter di lapisan latar khusus
   (.adm-stage-bg) supaya pin tidak ikut tersaring; pin dijepit
   berdasarkan ukuran piksel peta supaya tidak pernah terpotong tepi.
   ========================================================================== */
window.LampungCareAdminMap = (function () {
    'use strict';

    /* Hunt 21 r08: jitter tampilan deterministik kecil dari kode
       laporan — pin se-kecamatan (jangkar sama persis) tidak
       bertumpuk di titik yang sama, dan offset-nya tetap sama
       tiap muat ulang. Posisi data tetap jangkar resmi. */
    function jitterPin(kunci) {
        var h = 0;
        var teks = String(kunci || '');
        for (var i = 0; i < teks.length; i++) {
            h = ((h << 5) - h + teks.charCodeAt(i)) | 0;
        }
        var a = ((h >>> 0) % 200) / 100 - 1;
        var b = (((h >>> 8) >>> 0) % 200) / 100 - 1;
        return { x: a * 1.1, y: b * 1.5 };
    }

    function project(lat, lng) {
        return {
            x: ((lng - 105.05) / 1.1 * 100 - 49) * 1.25 + 49,
            y: (-4.55 - lat) / 1.13 * 100
        };
    }

    function init(opts) {
        var el = opts && opts.el;
        if (!el) { return; }
        var markers = opts.markers || [];

        var stage = document.createElement('div');
        stage.className = 'adm-stage';
        /* Lapisan latar khusus (AJ): filter penegas (saturasi/kontras)
           hanya boleh mengenai basemap — bila dipasang di .adm-stage,
           pin ikut tersaring. Gambar pindah ke anak ini. */
        var stageBg = document.createElement('div');
        stageBg.className = 'adm-stage-bg';
        if (opts.bgUrl) { stageBg.style.backgroundImage = 'url(' + opts.bgUrl + ')'; }
        stage.appendChild(stageBg);
        el.appendChild(stage);

        var zc = document.createElement('div');
        zc.className = 'zc';
        zc.innerHTML = '<button class="zi" type="button" aria-label="Perbesar">+</button>'
            + '<button class="zo" type="button" aria-label="Perkecil">&minus;</button>';
        el.appendChild(zc);

        /* Kompas: reset tampilan (zoom 1, posisi awal). */
        var compass = document.createElement('button');
        compass.type = 'button';
        compass.className = 'adm-compass';
        compass.setAttribute('aria-label', 'Reset tampilan peta');
        compass.setAttribute('title', 'Reset tampilan peta');
        compass.textContent = 'N';
        el.appendChild(compass);

        /* Info (i): kartu "Cara memakai peta". */
        var info = document.createElement('button');
        info.type = 'button';
        info.className = 'adm-info';
        info.setAttribute('aria-label', 'Cara memakai peta');
        info.setAttribute('aria-expanded', 'false');
        info.textContent = 'i';
        el.appendChild(info);

        var infoCard = document.createElement('div');
        infoCard.className = 'adm-map-info';
        infoCard.hidden = true;
        infoCard.innerHTML = '<b>Cara memakai peta:</b> klik pin untuk membuka '
            + 'halaman detail laporannya. Nomor pada pin adalah 4 karakter '
            + 'terakhir kode lacak laporan (mis. LC-AB12CD34 → pin CD34).';
        el.appendChild(infoCard);

        info.addEventListener('click', function () {
            var open = infoCard.hidden;
            infoCard.hidden = !open;
            info.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        /* Gambar pin-pin lingkaran bernomor (.lc-pin). Dipisah jadi
           fungsi supaya filter kategori (opts.filterEl) bisa
           menggambar ulang pin tanpa membangun ulang peta. */
        function renderPins(list) {
            stage.querySelectorAll('.lc-pin').forEach(function (el) { el.remove(); });
            var placed = [];
            list.forEach(function (m) {
            if (m.lat == null || m.lng == null) { return; }
            var p = project(m.lat, m.lng);
            var jit = jitterPin(m.kode || m.judul);
            p.x += jit.x;
            p.y += jit.y;
            /* Geser TAMPILAN bila dua pin bertumpuk (display-only;
               posisi sebenarnya tetap di data) supaya keduanya bisa
               diketuk — sama seperti peta publik. Ambang diperbesar
               (AJ) supaya pin 31px tidak saling menumpuk. */
            placed.forEach(function (other) {
                if (Math.abs(other.x - p.x) < 4.2 && Math.abs(other.y - p.y) < 5.5) {
                    p.x += 2.2;
                    p.y -= 3.0;
                }
            });
            placed.push({ x: p.x, y: p.y });
            /* Jepit pin di dalam bingkai (AJ): margin dihitung dari
               ukuran pin dan ukuran peta saat ini — persen tetap
               [4,96]/[6,94] memotong pin di peta sempit (HP/mini).
               Titik jangkar = ujung ekor (translate -50%,-100%):
               lingkaran 31px menjulur ke atas titik, ekor 15px ke
               bawah titik, setengah lebar 17,5px ke kiri/kanan. */
            var mapW = el.clientWidth || 600;
            var mapH = el.clientHeight || 470;
            var mx = 19 / mapW * 100;
            var myTop = 33 / mapH * 100;
            var myBottom = 17 / mapH * 100;
            var x = Math.min(100 - mx, Math.max(mx, p.x));
            var y = Math.min(100 - myBottom, Math.max(myTop, p.y));
            var btn = document.createElement('button');
            btn.type = 'button';
            /* A2: denyut hanya untuk pin merah MENDESAK — hex harus
               sama dengan AdminController::warnaPinAdmin() (#dc2626);
               hex lama #c9331f tidak pernah cocok sehingga denyut
               mati total. */
            /* Hunt 21 r16: pin laporan contoh berlabel demo —
               kelas pembeda visual + label di aria/title, supaya
               tidak terlihat seperti laporan asli sebelum detail
               dibuka. Drawer detail sudah membawa lencana
               DATA DEMO dari halaman detail (.lc-report-top). */
            btn.className = 'lc-pin' + (m.warna === '#dc2626' ? ' lc-pin--pulse' : '')
                + (m.is_demo ? ' lc-pin--demo' : '');
            btn.style.left = x.toFixed(1) + '%';
            btn.style.top = y.toFixed(1) + '%';
            btn.style.background = m.warna;
            btn.style.setProperty('--lc-pin', m.warna);
            btn.textContent = String(m.kode).slice(-4);
            btn.setAttribute('aria-label', m.judul + (m.is_demo ? ' (DATA DEMO)' : '') + ' — buka detail laporan');
            if (m.is_demo) { btn.setAttribute('title', 'DATA DEMO — ' + m.judul); }
            /* Klik pin LANGSUNG ke halaman detail laporan (tanpa popup). */
            btn.addEventListener('click', function () {
                if (m.url) { window.location.href = m.url; }
            });
            stage.appendChild(btn);
            });
        }

        renderPins(markers);

        /* A45: filter kategori (select di admin/map/index.blade.php).
           Disaring di klien dari field 'kategori' tiap marker; nilai
           kosong = semua kategori. Peta mini dasbor tidak mengirim
           filterEl sehingga tetap menampilkan semua pin. */
        if (opts.filterEl) {
            opts.filterEl.addEventListener('change', function () {
                var kat = opts.filterEl.value;
                renderPins(kat ? markers.filter(function (m) { return m.kategori === kat; }) : markers);
            });
        }

        /* Zoom + geser: skala 1–2,5, tombol .zi/.zo, drag saat diperbesar. */
        var s = 1, x0 = 0, y0 = 0, p0 = null;
        function apply() {
            var W = el.clientWidth, H = el.clientHeight;
            x0 = Math.min(0, Math.max(W - W * s, x0));
            y0 = Math.min(0, Math.max(H - H * s, y0));
            stage.style.transform = 'translate(' + x0 + 'px,' + y0 + 'px) scale(' + s + ')';
        }
        function zoom(n) {
            n = Math.min(2.5, Math.max(1, n));
            var a = el.clientWidth / 2, b = el.clientHeight / 2;
            x0 = a - (a - x0) * n / s;
            y0 = b - (b - y0) * n / s;
            s = n;
            apply();
        }
        var zi = zc.querySelector('.zi');
        var zo = zc.querySelector('.zo');
        if (zi) { zi.addEventListener('click', function () { zoom(s * 1.4); }); }
        if (zo) { zo.addEventListener('click', function () { zoom(s / 1.4); }); }
        compass.addEventListener('click', function () {
            s = 1; x0 = 0; y0 = 0;
            apply();
        });
        el.addEventListener('pointerdown', function (e) {
            if (e.target.closest('button')) { return; }
            p0 = { x: e.clientX - x0, y: e.clientY - y0 };
        });
        el.addEventListener('pointermove', function (e) {
            if (!p0 || s === 1) { return; }
            x0 = e.clientX - p0.x;
            y0 = e.clientY - p0.y;
            apply();
        });
        window.addEventListener('pointerup', function () { p0 = null; });
    }

    return { init: init };
})();
