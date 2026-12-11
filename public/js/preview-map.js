/* ==========================================================================
   LAMPUNG CARE — PETA SATELIT ALA PREVIEW
   --------------------------------------------------------------------------
   Perilaku disalin dari preview (lampung-care-final.html):
   - Pin TEARDROP (.hs, SVG 44x54 persis preview) di atas foto satelit,
     warna menurut Report::mapMarkerColor() yang dikirim API sebagai
     marker.warna (SATU sumber kebenaran, berbasis STATUS, kecuali
     kategori Pendidikan yang selalu biru): merah = Menunggu
     Verifikasi (baru masuk / diperiksa AI / menunggu admin), kuning =
     Diteruskan, hijau = Selesai, biru = Pendidikan (kecuali Selesai);
     ikon di dalam pin: centang / topi wisuda / seru / segitiga.
     Warna pin di-set lewat style color inline dari marker.warna —
     TIDAK ada lagi kelas warna status (pinClass dihapus, A1/A42).
   - Label nama tempat (.lb) + garis batas kuning putus-putus (.lt-zone)
     + tag "LAMPUNG TIMUR" — posisi disalin dari skrip LC-MAP-LT preview
     (desktop 11 label, HP 10 label).
   - Filter 7 chip (.mf) persis preview: Semua, Infrastruktur,
     Kebersihan & Lingkungan, Air & Listrik, Kesehatan, Pendidikan,
     Keamanan — klik chip menyaring marker lewat /api/peta/markers.
   - Tombol zoom .zi/.zo: skala 1 s.d. 2,5 (langkah x1,4), geser peta saat
     diperbesar (pointer drag).
   - Klik pin -> KARTU LAPORAN DI BAWAH PETA (ala preview openPin):
     pin diketuk disorot (class 'on', cincin emas berdenyut), kartu di
     bawah peta terisi data laporan itu (foto, judul, lokasi, chip
     kategori, deskripsi singkat) + tautan "Lihat Detail" ke halaman
     detail — TANPA popup overlay dan TANPA langsung pindah halaman.
     Pin merah (#dc2626, Menunggu Verifikasi) tetap berdenyut
     (.hs--pulse). Peta admin TIDAK berubah (klik pin di sana
     tetap langsung ke detail).
   Yang BERBEDA dari preview: pin BUKAN gambar menempel — posisinya
   dihitung dari lat/lng marker API /api/peta/markers (proyeksi yang sama
   dengan home-map.js lama, dikalibrasi untuk peta-satelit.jpg):
       x% = ((lng - 105.05) / 1.10 * 100 - 49) * 1.25 + 49
       y% = (-4.55 - lat) / 1.13 * 100
   Semua teks dari API di-escape (stored XSS) sebelum masuk innerHTML.
   ========================================================================== */
window.LampungCareMap = (function () {
    'use strict';

    /* Warna marker (dari server) -> arti + simbol pin, sama seperti
       home-map.js lama: hijau selesai = centang, biru pendidikan = topi
       wisuda, kuning diteruskan = segitiga peringatan,
       merah/default = seru (menunggu verifikasi). */
    var WARNA = {
        '#16a34a': { simbol: 'check', jenis: 'Selesai' },
        '#2563eb': { simbol: 'cap', jenis: 'Pendidikan' },
        '#eab308': { simbol: 'warn', jenis: 'Diteruskan' },
        '#dc2626': { simbol: 'bang', jenis: 'Menunggu Verifikasi' }
    };

    /* Bentuk pin teardrop + lingkaran putih di dalamnya, persis SVG
       preview (.dpn/.hs viewBox 0 0 44 54); warna pin = currentColor. */
    var TEARDROP = '<svg viewBox="0 0 44 54" aria-hidden="true"><path d="M22 1.5C11.2 1.5 2.5 10 2.5 20.3 2.5 32.8 22 52.5 22 52.5S41.5 32.8 41.5 20.3C41.5 10 32.8 1.5 22 1.5Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="22" cy="20" r="11" fill="#fff" stroke="none"/>';

    /* Ikon di dalam lingkaran putih pin, persis path preview. */
    var IKON_PATH = {
        check: '<path d="M16.2 20.6l4 4L28 16.8" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>',
        cap: '<path d="M22 15.3 32 19.9 22 24.5 12 19.9Z" fill="currentColor" stroke="none"/><path d="M17.2 22.2v4.2c0 1.5 9.6 1.5 9.6 0v-4.2" fill="none" stroke="currentColor" stroke-width="2.1"/><path d="M32 19.9v4.6" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" fill="none"/>',
        warn: '<path d="M22 13.4 29.8 26.6H14.2Z" fill="currentColor" stroke="none"/><path d="M22 18.8v3.4" stroke="#fff" stroke-width="2.1" stroke-linecap="round" fill="none"/><circle cx="22" cy="24.2" r="1.1" fill="#fff" stroke="none"/>',
        bang: '<path d="M22 14.8v6.4" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" fill="none"/><circle cx="22" cy="25.6" r="1.9" fill="currentColor" stroke="none"/>'
    };

    function pinSvg(simbol) {
        return TEARDROP + (IKON_PATH[simbol] || IKON_PATH.bang) + '</svg>';
    }

    /* Warna pin TIDAK lagi dihitung di JS (A1): satu-satunya sumber
       adalah marker.warna dari API (Report::mapMarkerColor()).
       Kelas warna status lama (pinClass) DIHAPUS — warna pin di-set
       lewat style color inline di renderPins().
       Ikon + arti tetap dipetakan dari hex di sini. */

    /* Label nama tempat + garis batas — posisi disalin dari skrip
       LC-MAP-LT preview. Desktop (peta utama + strip beranda): 11 label.
       HP (stage beranda): 11 label, posisi berbeda — Labuhan Ratu
       ditambahkan ke set HP supaya tidak hilang di HP; "Metro"
       dikoreksi jadi "Metro Kibang". Posisi HP Labuhan Ratu TIDAK
       sama dengan desktop: di desktop (73%, 58%) ia aman, tapi di HP
       ia menimpa Sukadana (63%, 57%) dan Way Jepara (77%, 54%)
       karena label dipusatkan (translate -50%) dan stage HP hanya
       ±328px — jadi di HP ia digeser ke bawah (73%, 68%), baris yang
       kosong (jarak 11% dari baris Sukadana/Way Jepara, 15% dari
       Bandar Sribhawono). Nama-nama ini kecamatan/desa Lampung
       Timur yang sudah ada di data wilayah.
       KOREKSI 2026-12-06 (Sukadana desktop): posisi lama (27%, 86%)
       jatuh di tepi laut kiri-bawah citra satelit — Sukadana itu
       ibu kota di pedalaman, BUKAN di pinggir laut. Posisi baru
       (45%, 44%): daratan tengah, tepat di bawah Way Bungur
       (43%, 21%) dan di atas Batanghari (34%, 60%) — cocok dengan
       geografi sebenarnya, dan sama dengan proyeksi pin project()
       untuk koordinat Sukadana (±-5,05 / 105,55 -> 44,6% / 44,2%).
       Jarak ke label tetangga terdekat (Batanghari 11% mendatar,
       16% menurun; Way Bungur 23% menurun) cukup — tidak ada
       tabrakan baru. Posisi HP Sukadana (63%, 57%) TIDAK diubah. */
    var LABEL_DESKTOP = {
        zone: 'left:20%;top:5%;width:76%;height:90%',
        tag: ['21%', '4%'],
        labels: [
            ['Purbolinggo', '26%', '21%'], ['Way Bungur', '43%', '21%'],
            ['Metro Kibang', '15%', '30%'], ['Sukadana', '45%', '44%'],
            ['Labuhan Maringgai', '96.5%', '88%', 'r'],
            ['Pekalongan', '7%', '58%'], ['Batanghari', '34%', '60%'],
            ['Sekampung', '47%', '82%'], ['Way Jepara', '63%', '27%'],
            ['Labuhan Ratu', '73%', '58%'], ['Bandar Sribhawono', '84%', '80%']
        ]
    };
    var LABEL_MOBILE = {
        zone: 'left:8%;top:4%;width:88%;height:92%',
        tag: ['16%', '4.5%'],
        labels: [
            ['Purbolinggo', '31%', '17%'], ['Way Bungur', '33%', '25%'],
            ['Metro Kibang', '13%', '50%'], ['Sukadana', '63%', '57%'],
            ['Labuhan Maringgai', '97%', '33%', 'r'],
            ['Pekalongan', '17%', '76%'], ['Batanghari', '52%', '32%'],
            ['Sekampung', '31%', '87%'], ['Way Jepara', '77%', '54%'],
            ['Labuhan Ratu', '73%', '68%'],
            ['Bandar Sribhawono', '83%', '83%']
        ]
    };

    /* Label + batas disalin dari skrip LC-MAP-LT preview. Bila set
       mobile diberikan (halaman Peta), posisi mengikuti lebar layar:
       <=860px memakai posisi HP preview, selebihnya posisi desktop —
       supaya label tidak bertabrakan di layar sempit. */
    function decorateMap(container, set, mobileSet) {
        if (!container || container.querySelector('.lt-zone')) { return; }
        var z = document.createElement('div');
        z.className = 'lt-zone';
        container.insertBefore(z, container.firstChild);
        var tag = document.createElement('span');
        tag.className = 'lt-tag';
        tag.textContent = 'LAMPUNG TIMUR';
        z.after(tag);
        var labelEls = set.labels.map(function (L) {
            var s = document.createElement('span');
            s.className = 'lb' + (L[3] === 'r' ? ' r' : '');
            s.textContent = L[0];
            tag.after(s);
            return { el: s, name: L[0] };
        });
        function applySet(active) {
            z.style.cssText = active.zone;
            tag.style.left = active.tag[0];
            tag.style.top = active.tag[1];
            /* Cocokkan berdasarkan NAMA (jumlah label desktop 11,
               HP 11 — keduanya memuat Labuhan Ratu). */
            labelEls.forEach(function (item) {
                var found = null;
                active.labels.forEach(function (L) { if (L[0] === item.name) { found = L; } });
                if (found) {
                    item.el.style.display = '';
                    item.el.style.left = found[1];
                    item.el.style.top = found[2];
                } else {
                    item.el.style.display = 'none';
                }
            });
        }
        if (mobileSet && window.matchMedia) {
            var mq = window.matchMedia('(max-width: 860px)');
            var sync = function () { applySet(mq.matches ? mobileSet : set); };
            sync();
            if (mq.addEventListener) { mq.addEventListener('change', sync); }
            else if (mq.addListener) { mq.addListener(sync); }
        } else {
            applySet(set);
        }
    }

    /* Hunt 21 r08: jitter tampilan deterministik kecil dari
       public_id — pin se-kecamatan (jangkar sama persis) tidak
       lagi bertumpuk di titik yang sama; offset-nya tetap sama
       tiap muat ulang untuk laporan yang sama. Posisi API tetap
       jangkar resmi (S-01), ini hanya geseran gambar ±1% lebar
       peta. Geseran tabrakan besar di renderPins tetap jadi
       pengaman terakhir. */
    function jitterPin(kunci) {
        var h = 0;
        var teks = String(kunci || '');
        for (var i = 0; i < teks.length; i++) {
            h = ((h << 5) - h + teks.charCodeAt(i)) | 0;
        }
        var a = ((h >>> 0) % 200) / 100 - 1;        // -1..0.99
        var b = (((h >>> 8) >>> 0) % 200) / 100 - 1;
        return { x: a * 1.1, y: b * 1.5 };
    }

    function project(lat, lng) {
        return {
            x: ((lng - 105.05) / 1.1 * 100 - 49) * 1.25 + 49,
            y: (-4.55 - lat) / 1.13 * 100
        };
    }

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function pinInfo(marker) {
        return WARNA[marker.warna] || { simbol: 'bang', jenis: 'Menunggu Verifikasi' };
    }

    function badgeClass(statusLabel) {
        if (statusLabel === 'Selesai') { return 'badge badge--selesai'; }
        if (statusLabel === 'Diteruskan') { return 'badge badge--proses'; }
        if (statusLabel === 'Ditolak') { return 'badge badge--ditolak'; }
        return 'badge badge--menunggu';
    }

    function lokasiSingkat(marker) {
        return marker.kecamatan ? marker.kecamatan + ', Lampung Timur' : (marker.desa || 'Lampung Timur');
    }

    /* Deskripsi singkat untuk kartu di bawah peta (ala home-map.js lama):
       kalimat pertama yang utuh (bukan potongan di tengah kalimat);
       bila kalimat pertama > 90 karakter, potong 55 karakter. */
    function summarizeDescription(deskripsi) {
        var desc = deskripsi ? String(deskripsi) : '';
        var firstSentence = desc.split('. ')[0];
        if (firstSentence && firstSentence.length <= 90 && firstSentence.length < desc.length) {
            return firstSentence + '.';
        }
        if (desc.length > 55) {
            return desc.slice(0, 55).replace(/\s+\S*$/, '') + '…';
        }
        return desc;
    }

    /* API /api/peta/markers tidak lagi mengembalikan 'kode'
       (tracking_code) — gantinya 'detail_url' (tautan detail siap
       pakai) + 'id' internal. Pakai detail_url; bila kosong, JANGAN
       merakit URL dari id (A44): route reports.show menuntut
       kode LC-[A-Z0-9]{8}, jadi '/permasalahan/<id numerik>' pasti
       404. Kembalikan null dan biarkan pemanggil menampilkan kartu
       TANPA tautan. */
    function detailUrl(detailBase, marker) {
        if (marker.detail_url) { return marker.detail_url; }
        return null;
    }

    /* Kartu laporan DI BAWAH peta (ala preview openPin): pin diketuk
       disorot (class 'on', dilepas dari pin lain), kartu di bawah peta
       terisi data marker itu, kartu ditampilkan lalu di-scroll halus
       ke tampilan. Semua data pengguna di-escape (stored XSS).
       TIDAK ada navigasi di sini — halaman detail hanya lewat tautan
       "Lihat Detail" di dalam kartu. */
    function openPinCard(cardEl, marker, detailBase, btn, stageEl) {
        if (stageEl) {
            stageEl.querySelectorAll('.hs').forEach(function (o) { o.classList.remove('on'); });
        }
        if (btn) {
            btn.classList.remove('on');
            void btn.offsetWidth; /* mulai ulang sorotan seperti preview */
            btn.classList.add('on');
        }
        if (!cardEl) {
            return;
        }
        var desc = summarizeDescription(marker.deskripsi);
        var detail = detailUrl(detailBase, marker);
        /* Bila detail null (A44: detail_url kosong), foto TIDAK
           dibungkus tautan dan tautan "Lihat Detail" TIDAK ditampilkan
           — jangan pernah menampilkan tautan yang pasti 404. */
        var foto = marker.foto
            ? (detail
                ? '<a class="map-card-photo-link" href="' + escapeHtml(detail) + '"><img class="map-card-photo" src="' + escapeHtml(marker.foto) + '" alt="Foto laporan ' + escapeHtml(marker.judul) + '"></a>'
                : '<img class="map-card-photo" src="' + escapeHtml(marker.foto) + '" alt="Foto laporan ' + escapeHtml(marker.judul) + '">')
            : '<div class="map-card-photo map-card-photo--empty" aria-hidden="true">' + escapeHtml((marker.kategori || '?').charAt(0)) + '</div>';
        cardEl.innerHTML = foto
            + '<div class="map-card-body">'
            + '<b>' + escapeHtml(marker.judul) + '</b>'
            + (marker.is_demo ? ' <span class="badge-demo">DATA DEMO</span>' : '')
            + '<small>' + escapeHtml(lokasiSingkat(marker)) + '</small>'
            + '<span class="bd">' + escapeHtml(marker.kategori) + '</span>'
            + '<small>' + escapeHtml(desc) + '</small>'
            + (detail ? '<a class="map-card-link" href="' + escapeHtml(detail) + '">Lihat Detail &rarr;</a>' : '')
            + '</div>';
        cardEl.hidden = false;
        if (cardEl.scrollIntoView) {
            cardEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    /* Gambar pin-pin teardrop di dalam .stage (desktop: stage di dalam
       .mp; HP: stage di dalam .mv); klik pin -> kartu laporan di bawah
       peta (openPinCard), pin disorot.
       Pin merah (#dc2626, Menunggu Verifikasi) berdenyut (.hs--pulse).
       Kartu disembunyikan lagi setiap pin dirender ulang (mis. ganti
       filter chip), supaya kartu tidak menampilkan laporan yang
       pin-nya sudah tidak ada. */
    function renderPins(stageEl, markers, detailBase, cardEl) {
        if (!stageEl) {
            return;
        }
        stageEl.querySelectorAll('.hs').forEach(function (el) { el.remove(); });
        if (cardEl) {
            cardEl.hidden = true;
            cardEl.innerHTML = '';
        }
        var placed = [];
        markers.forEach(function (marker) {
            if (marker.lat == null || marker.lng == null) {
                return;
            }
            var p = project(marker.lat, marker.lng);
            var jit = jitterPin(marker.public_id || marker.judul);
            p.x += jit.x;
            p.y += jit.y;
            /* Geser TAMPILAN bila dua pin bertumpuk (dua laporan Way
               Bungur hanya ~2 km apart): supaya keduanya bisa diketuk
               dan tidak tabrakan. Posisi sebenarnya tetap di API —
               ini hanya offset tampilan, seperti yang dulu dilakukan
               home-map.js. PERBAIKAN 6 Des 2026 ("tabrakan"): offset
               lama (1,8% / -2,6%, sekali, ambang 3,2% / 4,5%)
               terlalu kecil — pin 44x54px tetap tumpang-tindih.
               Sekarang: ambang 6,5% / 11% (selebar pin), offset
               5% / -7% per putaran, diulang sampai tidak ada yang
               tumpang-tindih (maks 6 putaran). */
            var bentrok = true;
            var putaran = 0;

            while (bentrok && putaran < 6) {
                bentrok = false;
                putaran++;

                placed.forEach(function (other) {
                    if (Math.abs(other.x - p.x) < 6.5 && Math.abs(other.y - p.y) < 11) {
                        p.x += 5;
                        p.y -= 7;
                        bentrok = true;
                    }
                });
            }
            placed.push({ x: p.x, y: p.y });
            var x = Math.min(96, Math.max(4, p.x));
            var y = Math.min(94, Math.max(6, p.y));
            var info = pinInfo(marker);
            var btn = document.createElement('button');
            btn.type = 'button';
            /* Warna pin = marker.warna dari server (A1, satu sumber
               kebenaran: Report::mapMarkerColor()). SVG pin memakai
               currentColor, jadi warna di-set lewat style color inline
               — kelas warna status lama (r/y/g/b) tidak dipakai lagi.
               Pin merah (#dc2626, Menunggu Verifikasi)
               berdenyut (.hs--pulse, border denyutnya #dc2626 di CSS).
               A42 ikut selesai: tidak ada lagi urutan prioritas
               kelas vs warna yang bisa bertentangan. */
            btn.className = 'hs' + (marker.warna === '#dc2626' ? ' hs--pulse' : '');
            btn.style.color = marker.warna || '#dc2626';
            btn.style.left = x.toFixed(1) + '%';
            btn.style.top = y.toFixed(1) + '%';
            btn.setAttribute('aria-label', marker.judul + ' — lihat laporan');
            btn.innerHTML = pinSvg(info.simbol);
            /* Klik pin -> kartu laporan di bawah peta (bukan popup,
               bukan langsung pindah halaman). Abaikan klik yang
               sebenarnya ujung dari drag/geser peta: pointerup sesudah
               drag memasang flag __lcDragged di stage (initZoom) —
               tanpa ini, geseran peta membuka kartu pin tak sengaja. */
            btn.addEventListener('click', function () {
                if (stageEl && stageEl.__lcDragged) { return; }
                openPinCard(cardEl, marker, detailBase, btn, stageEl);
            });
            stageEl.appendChild(btn);
        });
    }

    /* Zoom + geser ala preview: skala 1–2,5, tombol .zi/.zo, drag saat
       diperbesar. */
    function initZoom(mvEl, stageEl) {
        if (!mvEl || !stageEl) {
            return;
        }
        var s = 1, x = 0, y = 0, p = null, moved = 0;
        var zi = mvEl.querySelector('.zi');
        var zo = mvEl.querySelector('.zo');
        function apply() {
            var W = mvEl.clientWidth, H = mvEl.clientHeight;
            x = Math.min(0, Math.max(W - W * s, x));
            y = Math.min(0, Math.max(H - H * s, y));
            stageEl.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + s + ')';
        }
        function zoom(n) {
            n = Math.min(2.5, Math.max(1, n));
            var a = mvEl.clientWidth / 2, b = mvEl.clientHeight / 2;
            x = a - (a - x) * n / s;
            y = b - (b - y) * n / s;
            s = n;
            apply();
        }
        if (zi) { zi.addEventListener('click', function () { zoom(s * 1.4); }); }
        if (zo) { zo.addEventListener('click', function () { zoom(s / 1.4); }); }
        mvEl.addEventListener('pointerdown', function (e) {
            p = { x: e.clientX - x, y: e.clientY - y, sx: e.clientX, sy: e.clientY };
            moved = 0;
        });
        mvEl.addEventListener('pointermove', function (e) {
            if (!p || s === 1) { return; }
            if (Math.abs(e.clientX - p.sx) + Math.abs(e.clientY - p.sy) > 6) { moved = 1; }
            x = e.clientX - p.x;
            y = e.clientY - p.y;
            apply();
        });
        window.addEventListener('pointerup', function () {
            /* Drag baru saja terjadi (moved diset di pointermove):
               tandai stage supaya klik pin yang terpicu oleh
               pointerup yang sama diabaikan (renderPins membaca
               flag ini). Flag hidup 200 mdtk — klik asli sesudahnya
               tetap jalan. */
            if (moved && stageEl) {
                stageEl.__lcDragged = true;
                setTimeout(function () { stageEl.__lcDragged = false; }, 200);
            }
            p = null;
            setTimeout(function () { moved = 0; }, 50);
        });
    }

    function fetchMarkers(apiUrl, params, signal) {
        var url = apiUrl;
        if (params) {
            var q = new URLSearchParams(params).toString();
            if (q) { url += '?' + q; }
        }
        return fetch(url, { headers: { Accept: 'application/json' }, signal: signal })
            .then(function (r) {
                /* Hunt 21 M8: 401 = sesi kedaluwarsa di tengah alur.
                   Arahkan ke Masuk (pesan sesi habis di sana), bukan
                   pesan menyesatkan "gagal muat, muat ulang". */
                if (r.status === 401) {
                    return r.json().catch(function () { return {}; }).then(function (data) {
                        window.location.href = data.login_url || '/masuk?sesi=habis';
                        throw new Error('Sesi berakhir');
                    });
                }
                /* H10-R11: respons bukan-2xx (mis. 500) juga gagal —
                   jangan coba parse JSON-nya lalu diam-diam
                   mengembalikan daftar kosong. */
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.json();
            })
            /* Hunt 27 C-r08: petaTerbatas diteruskan ke pemanggil —
               teks hitungan tidak boleh mengklaim subset 500
               penanda terbaru sebagai total. */
            .then(function (data) {
                return {
                    markers: data.markers || [],
                    petaTerbatas: data.petaTerbatas === true,
                    batasPenanda: (typeof data.batasPenanda === 'number' && data.batasPenanda > 0) ? data.batasPenanda : null
                };
            });
    }

    /* Chip filter ala preview (.mf): klik chip -> tandai aktif di SEMUA
       baris chip peta ini, lalu muat ulang marker dengan kategori itu.
       data-category-id kosong = "Semua". Bila chip hanya membawa
       data-category-name (beranda — chip dibangun dari data
       kategori, Hunt 21 r08), filter dilakukan dari nama
       kategori marker. */
    function bindChips(chipRows, onSelect) {
        var rows = (chipRows || []).filter(function (el) { return !!el; });
        if (!rows.length) { return; }
        var chips = [];
        rows.forEach(function (row) {
            row.querySelectorAll('button[data-f]').forEach(function (ch) { chips.push(ch); });
        });
        chips.forEach(function (ch) {
            ch.addEventListener('click', function () {
                var f = ch.getAttribute('data-f');
                chips.forEach(function (o) { o.classList.toggle('on', o.getAttribute('data-f') === f); });
                var params = {};
                var catId = ch.getAttribute('data-category-id');
                var catName = ch.getAttribute('data-category-name');
                if (catId) { params.category_id = catId; }
                else if (catName) { params.category_name = catName; }
                onSelect(params);
            });
        });
    }

    function setMnone(noteEls, show) {
        (noteEls || []).forEach(function (el) { if (el) { el.hidden = !show; } });
    }

    /* Beranda: pin strip desktop + pin HP (klik pin -> kartu di bawah
       peta), chip filter + label. Peta desktop (.mp) kini punya stage
       sendiri (opts.stageDmEl) + tombol zoom .zc di dalam .mp — sama
       seperti peta HP (.mv + stageEl): zoom di-wire ke stage desktop,
       decorateMap + renderPins desktop menarget stage itu (bukan .mp
       langsung), supaya latar satelit ikut membesar saat zoom dan
       tombol zoom tidak ikut membesar.
       Marker diambil sekali lalu disaring di klien saat chip diklik
       (chip beranda dibangun dari data kategori dan memakai nama
       kategori — hasil tampil sama dengan filter server). */
    function initHome(opts) {
        if (!opts || !opts.apiUrl) {
            return;
        }
        initZoom(opts.mvEl, opts.stageEl);
        initZoom(opts.mpEl, opts.stageDmEl);
        decorateMap(opts.stageDmEl, LABEL_DESKTOP);
        decorateMap(opts.stageEl, LABEL_MOBILE);
        var cached = null;
        var cachedTerbatas = false;
        var cachedBatasPenanda = null; /* Hunt 30 C-r07: dari JSON batasPenanda, bukan hardcode. */

        /* Hunt 21 r08: batas pin beranda naik 40 -> 100 dan TIDAK
           lagi diam-diam — keterangan jumlah tampil/total selalu
           ditulis di bawah peta (countEls) bila ada penanda. */
        var BATAS_PIN_BERANDA = 100;
        function tampil(markers) {
            var digambar = markers.slice(0, BATAS_PIN_BERANDA);
            renderPins(opts.stageEl, digambar, opts.detailBase, opts.cardMwEl);
            if (opts.stageDmEl) {
                renderPins(opts.stageDmEl, digambar, opts.detailBase, opts.cardDmEl);
            }
            setMnone(opts.mnoneEls, markers.length === 0);
            (opts.countEls || []).forEach(function (el) {
                if (!el) { return; }
                el.hidden = markers.length === 0;
                /* Hunt 27 C-r08: "dari N" = penanda yang DIMUAT;
                   bila API memotong di 500 terbaru, katakan terus
                   terang laporan berjangkar lebih lama tidak ikut. */
                var teks = markers.length > digambar.length
                    ? 'Menampilkan ' + digambar.length + ' dari ' + markers.length + ' penanda laporan yang dimuat di peta.'
                    : 'Menampilkan ' + markers.length + ' penanda laporan di peta.';
                if (cachedTerbatas) {
                    teks += ' Data peta dibatasi' + (cachedBatasPenanda ? ' ' + cachedBatasPenanda : '') + ' penanda laporan berjangkar terbaru — laporan yang lebih lama tidak ikut tampil di peta ini.';
                }
                el.textContent = teks;
            });
        }

        /* H10-R11: peta beranda gagal dimuat WAJIB menampilkan pesan
           gagal yang jelas — jangan menelan error diam-diam (catch
           kosong lama membuat peta tampil kosong tanpa penjelasan).
           Pesan dibuat di JS (home.blade.php di luar cakupan file
           ini) dan disisipkan sesudah wadah peta di tiap seksi
           (desktop + HP); catatan "tidak ada laporan" (mnone)
           disembunyikan supaya tidak menyesatkan — ini gagal muat,
           bukan kosong. Teks dibuat lewat textContent (aman, tanpa
           innerHTML). */
        function tampilkanGalatPeta() {
            [opts.mpEl, opts.mvEl].forEach(function (wadah) {
                if (!wadah || !wadah.parentNode || wadah.parentNode.querySelector('.map-error')) { return; }
                var p = document.createElement('p');
                p.className = 'map-error';
                p.setAttribute('role', 'alert');
                p.textContent = 'Gagal memuat penanda peta. Coba muat ulang halaman.';
                wadah.parentNode.insertBefore(p, wadah.nextSibling);
            });
            setMnone(opts.mnoneEls, false);
        }

        var muatUrutan = 0;
        var muatAbort = null;
        function muat(params) {
            var urutan = ++muatUrutan;
            if (muatAbort) { muatAbort.abort(); muatAbort = null; }
            if (cached) {
                var filtered = (params && params.category_name)
                    ? cached.filter(function (m) { return m.kategori === params.category_name; })
                    : cached;
                tampil(filtered);
                return;
            }
            muatAbort = ('AbortController' in window) ? new AbortController() : null;
            fetchMarkers(opts.apiUrl, null, muatAbort ? muatAbort.signal : undefined).then(function (hasil) {
                if (urutan !== muatUrutan) { return; }
                cached = hasil.markers;
                cachedTerbatas = hasil.petaTerbatas;
                cachedBatasPenanda = hasil.batasPenanda;
                muat(params);
            }).catch(function (err) {
                if (urutan !== muatUrutan || (err && err.name === 'AbortError')) { return; }
                if (err && err.message === 'Sesi berakhir') { return; }
                tampilkanGalatPeta();
            });
        }

        bindChips(opts.chipRows, muat);
        muat({});
    }

    /* Halaman Peta: pin (klik -> kartu di bawah peta) + chip filter + daftar wilayah + jumlah. */
    function initMapPage(opts) {
        if (!opts || !opts.apiUrl) {
            return;
        }
        var grid = opts.gridEl;
        var emptyEl = opts.emptyEl;
        var countEl = opts.countEl;
        var loadingEl = opts.loadingEl;

        initZoom(opts.mvEl, opts.stageEl);
        decorateMap(opts.stageEl, LABEL_DESKTOP, LABEL_MOBILE);

        function cardHtml(marker) {
            var foto = marker.foto
                ? '<div class="ph" style="background-image:url(' + escapeHtml(marker.foto) + ')"></div>'
                : '<div class="ph np">' + escapeHtml((marker.kategori || '?').charAt(0)) + '</div>';
            /* Bila detail_url kosong (A44), kartu dirender sebagai
               <div> tanpa tautan — jangan pernah menautkan ke URL
               rakitan yang pasti 404. */
            var detail = detailUrl(opts.detailBase, marker);
            /* Hunt 32 C-r05: panah "go" adalah penanda bisa-dibuka —
               hanya bila kartu benar-benar bertautan; kartu non-tautan
               (public_id kosong) tanpa affordance navigasi. */
            var isi = foto
                + '<div class="in"><span class="' + badgeClass(marker.status) + '">' + escapeHtml(marker.status) + '</span>'
                + (marker.is_demo ? ' <span class="badge-demo">DATA DEMO</span>' : '')
                + '<b>' + escapeHtml(marker.judul) + '</b>'
                + '<small><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>' + escapeHtml(lokasiSingkat(marker)) + '</small>'
                + '<small>' + escapeHtml(marker.kategori) + ' &middot; ' + escapeHtml(String(marker.dukungan)) + ' dukungan</small>'
                + '</div>' + (detail ? '<span class="go"><svg class="ar" viewBox="0 0 24 24" aria-hidden="true"><use href="#i-arrow"/></svg></span>' : '');
            return detail
                ? '<a class="card" href="' + escapeHtml(detail) + '">' + isi + '</a>'
                : '<div class="card">' + isi + '</div>';
        }

        var muatUrutan = 0;
        var muatAbort = null;
        function muat(params) {
            var urutan = ++muatUrutan;
            if (muatAbort) { muatAbort.abort(); }
            muatAbort = ('AbortController' in window) ? new AbortController() : null;
            if (loadingEl) { loadingEl.textContent = 'Memuat penanda…'; }
            if (countEl) { countEl.textContent = 'Memuat penanda…'; }
            fetchMarkers(opts.apiUrl, params, muatAbort ? muatAbort.signal : undefined).then(function (hasil) {
                if (urutan !== muatUrutan) { return; }
                var markers = hasil.markers;
                /* A43: hanya 60 pin pertama yang digambar — jumlah di
                   teks HARUS sama dengan jumlah pin di peta, bukan
                   jumlah total hasil filter. Bila hasil filter lebih
                   dari 60, sebutkan totalnya di belakang. */
                var digambar = markers.slice(0, 60);
                renderPins(opts.stageEl, digambar, opts.detailBase, opts.cardEl);
                if (grid) {
                    var tampil = markers.slice(0, 6);
                    grid.innerHTML = tampil.map(cardHtml).join('');
                    if (emptyEl) { emptyEl.hidden = tampil.length !== 0; }
                }
                if (countEl) {
                    /* Hunt 27 C-r08: sebut subset terpotong 500 + definisi penanda. */
                    countEl.textContent = markers.length === 0
                        ? 'Tidak ada penanda laporan yang cocok dengan filter ini di peta (hanya laporan berjangkar lokasi yang tampil; data peta dibatasi paling banyak' + (hasil.batasPenanda ? ' ' + hasil.batasPenanda : '') + ' penanda terbaru).'
                        : digambar.length + ' penanda laporan ditampilkan di peta.'
                            + (markers.length > digambar.length ? ' (dari ' + markers.length + ' penanda yang dimuat)' : '')
                            + (hasil.petaTerbatas ? ' Data peta dibatasi' + (hasil.batasPenanda ? ' ' + hasil.batasPenanda : '') + ' penanda laporan berjangkar terbaru — laporan yang lebih lama tidak ikut tampil di peta ini.' : '');
                }
                setMnone(opts.mnoneEls, markers.length === 0);
            }).catch(function (err) {
                if (urutan !== muatUrutan || (err && err.name === 'AbortError')) { return; }
                if (err && err.message === 'Sesi berakhir') { return; }
                if (countEl) { countEl.textContent = 'Gagal memuat penanda. Coba muat ulang halaman.'; }
                if (grid) { grid.innerHTML = ''; }
                if (emptyEl) { emptyEl.hidden = false; }
            }).finally(function () {
                if (urutan === muatUrutan && loadingEl) { loadingEl.textContent = ''; }
            });
        }

        /* A45: filter kecamatan / urgensi / status (select di
           map/index.blade.php) digabung dengan filter kategori dari
           chip — semuanya dikirim sebagai query string ke
           /api/peta/markers (MapController::terapkanFilterMarker).
           Nilai kosong = filter itu tidak diterapkan. */
        var kategoriParams = {};
        function gabungParams() {
            var params = {};
            Object.keys(kategoriParams).forEach(function (k) { params[k] = kategoriParams[k]; });
            var f = opts.filterEls || {};
            ['district_id', 'urgency', 'status'].forEach(function (k) {
                var el = f[k];
                if (el && el.value) { params[k] = el.value; }
            });
            return params;
        }
        function bindFilterSelects() {
            var f = opts.filterEls || {};
            Object.keys(f).forEach(function (k) {
                var el = f[k];
                if (el) {
                    el.addEventListener('change', function () { muat(gabungParams()); });
                }
            });
        }

        bindChips(opts.chipRows, function (params) {
            kategoriParams = params || {};
            muat(gabungParams());
        });
        bindFilterSelects();
        muat({});
    }

    return { initHome: initHome, initMapPage: initMapPage };
})();
