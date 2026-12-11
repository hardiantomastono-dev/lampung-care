/* Pengaturan admin — pratinjau warna aksen + glass frost seketika.
   Dipindah dari <script> inline di
   resources/views/admin/settings.blade.php (bug A14: CSP tanpa
   'unsafe-inline' — skrip inline pindah ke file). */
(function () {
    'use strict';

    var form = document.getElementById('lc-accent-form');
    var input = document.getElementById('accent_color');
    var hexLabel = document.getElementById('lc-accent-hex');
    var savedNote = document.getElementById('lc-accent-saved');
    var savedTimer = null;
    if (!input || !form) return;

    // Varian terang = aksen dicampur 45% ke arah putih (sama seperti
    // Setting::accentColorBright() di server).
    function terang(hex) {
        var n = parseInt(hex.slice(1), 16);
        var c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map(function (v) {
            return Math.round(v + (255 - v) * 0.45);
        });
        return '#' + c.map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join('').toUpperCase();
    }
    // Cerminan rumus server (Setting::accentColorSurface/Deep/Light/On):
    // permukaan = aksen digelapkan 45% bila terlalu terang untuk teks
    // putih; gelap = permukaan 35% ke hitam; terang-hijau = permukaan
    // 30% ke putih; teks = putih/gelap menurut luminansi. Aksen bawaan
    // #1B4332 mengembalikan persis palet bawaan.
    function hexKeRgb(hex) {
        var n = parseInt(hex.slice(1), 16);
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }
    function rgbKeHex(c) {
        return '#' + c.map(function (v) { return ('0' + Math.round(v).toString(16)).slice(-2); }).join('').toUpperCase();
    }
    function luminansi(hex) {
        function lin(v) {
            var s = v / 255;
            return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
        }
        var c = hexKeRgb(hex);
        return 0.2126 * lin(c[0]) + 0.7152 * lin(c[1]) + 0.0722 * lin(c[2]);
    }
    function permukaanAksen(warna) {
        if (luminansi(warna) > 0.18) {
            return rgbKeHex(hexKeRgb(warna).map(function (v) { return v * 0.55; }));
        }
        return warna;
    }
    function gelapAksen(warna) {
        if (warna.toUpperCase() === '#1B4332') return '#0F2E22';
        return rgbKeHex(hexKeRgb(permukaanAksen(warna)).map(function (v) { return v * 0.65; }));
    }
    function terangHijau(warna) {
        if (warna.toUpperCase() === '#1B4332') return '#2D6A4F';
        return rgbKeHex(hexKeRgb(permukaanAksen(warna)).map(function (v) { return v + (255 - v) * 0.30; }));
    }
    function teksAksen(warna) {
        return luminansi(warna) > 0.18 ? '#16281F' : '#FFFFFF';
    }
    function pratinjauAksen(warna) {
        document.body.style.setProperty('--lc-gold', warna);
        document.body.style.setProperty('--lc-gold-bright', terang(warna));
        document.body.style.setProperty('--lc-gold-on', teksAksen(warna));
        document.body.style.setProperty('--lc-green', permukaanAksen(warna));
        document.body.style.setProperty('--lc-green-deep', gelapAksen(warna));
        document.body.style.setProperty('--lc-green-bright', terangHijau(warna));
    }
    function tandaiAktif(warna) {
        document.querySelectorAll('.lc-accent-swatch').forEach(function (btn) {
            var aktif = btn.dataset.color.toUpperCase() === warna.toUpperCase();
            btn.classList.toggle('is-active', aktif);
            // Hunt 32 C-r07: keadaan aktif bukan hanya outline
            // visual — pembaca layar membaca aria-pressed.
            btn.setAttribute('aria-pressed', aktif ? 'true' : 'false');
        });
    }
    function catatTersimpan() {
        if (!savedNote) return;
        savedNote.textContent = 'Tersimpan';
        clearTimeout(savedTimer);
        savedTimer = setTimeout(function () { savedNote.textContent = ''; }, 2500);
    }
    // Hunt 31 C-r03: pilihan warna bebas BELUM tersimpan sampai
    // tombol Simpan ditekan — catatan "Tersimpan" dari klik
    // swatch sebelumnya tidak boleh tetap tampil di sampingnya.
    function catatBelumDisimpan() {
        if (!savedNote) return;
        savedNote.textContent = 'Belum disimpan — tekan Simpan Warna Aksen untuk menyimpan warna bebas ini.';
        clearTimeout(savedTimer);
    }
    // Hunt 29 C-r3/B-r14: warna tersimpan terakhir yang TERKONFIRMASI
    // (awal: nilai dari server) + nomor urut klik supaya respons
    // basi dari klik sebelumnya tidak menimpa hasil klik terakhir.
    // Hunt 30 B-r10/C-r01: nomor urut + sesi halaman juga dikirim
    // ke server (request lama yang commit belakangan ditolak
    // 409; fetch lama sengaja TIDAK di-abort supaya respons
    // suksesnya tetap bisa dicatat), pilihan warna bebas
    // menaikkan nomor urut, dan respons basi yang SUKSES tetap
    // memperbarui warnaTersimpanTerakhir (tanpa menimpa pratinjau
    // pilihan yang lebih baru).
    var warnaTersimpanTerakhir = String(input.value || '').toUpperCase();
    // Hunt 32 C-r02: pilihan terakhir admin adalah warna bebas
    // (input) atau swatch? Konfirmasi basi yang tiba sesudah
    // pilihan warna bebas harus menilai ulang catatan terhadap
    // warna terkonfirmasi baru; sesudah klik swatch catatan
    // "Menyimpan…" milik fetch yang masih terbang.
    var pilihanTerakhirBebas = false;
    var urutanKlikAksen = 0;
    var urutanTerkonfirmasi = 0;
    var urutanGagalTerakhir = 0;
    var inputUrutan = document.getElementById('lc-accent-urutan');
    function naikkanUrutan() {
        urutanKlikAksen += 1;
        if (inputUrutan) { inputUrutan.value = String(urutanKlikAksen); }
        return urutanKlikAksen;
    }
    function pakaiWarnaTersimpan() {
        if (!warnaTersimpanTerakhir) return;
        input.value = warnaTersimpanTerakhir;
        if (hexLabel) hexLabel.textContent = warnaTersimpanTerakhir;
        tandaiAktif(warnaTersimpanTerakhir);
        pratinjauAksen(warnaTersimpanTerakhir);
    }
    function catatGagalSimpan() {
        // Kembalikan pratinjau + swatch aktif + hex ke warna
        // tersimpan terakhir — halaman tidak boleh terlihat seolah
        // warna yang gagal itulah yang tersimpan. Redaksinya
        // "tidak terkonfirmasi": respons bisa hilang sesudah
        // server sebenarnya menyimpan.
        pakaiWarnaTersimpan();
        if (!savedNote) return;
        savedNote.textContent = 'Tidak terkonfirmasi tersimpan — pratinjau dikembalikan ke warna tersimpan terakhir'
            + (warnaTersimpanTerakhir ? ' (' + warnaTersimpanTerakhir + ')' : '')
            + '. Muat ulang halaman untuk memastikan warna yang tersimpan, lalu coba lagi.';
        // Catatan gagal tidak dihapus otomatis.
        clearTimeout(savedTimer);
    }
    // Respons basi yang membuktikan warna TERSIMPAN di server
    // (sukses klik lama, atau 409 berisi warna aktif yang lebih
    // baru) tetap memperbarui warnaTersimpanTerakhir — pratinjau
    // pilihan terbaru tidak ditimpa. Bila kegagalan klik yang
    // lebih baru sudah mengembalikan pratinjau ke warna lama dan
    // belum ada pilihan sesudahnya, pengembalian itu diulang ke
    // warna yang sebenarnya tersimpan.
    function catatKonfirmasiBasi(urutan, warnaTersimpan, ditolakBasi) {
        // Hunt 31 B-r03: 409 berarti basis generasi halaman ini
        // sudah tertinggal simpan yang lebih baru (tab lain /
        // form lama). Admin kini MELIHAT warna aktif dari respons
        // ini, jadi sesi halaman diperbarui (tanpa basis lama):
        // klik berikutnya adalah pilihan sadar sesudah melihat
        // warna aktif, bukan fetch basi, dan tidak ditolak lagi.
        if (ditolakBasi) {
            var inputSesi = document.getElementById('lc-accent-sesi');
            if (inputSesi) {
                inputSesi.value = String(inputSesi.value || 'sesi')
                    .replace(/(-g\d+.*|-r[0-9a-z]+)$/, '')
                    + '-r' + Date.now().toString(36);
            }
        }
        if (urutan <= urutanTerkonfirmasi) { return; }
        urutanTerkonfirmasi = urutan;
        warnaTersimpanTerakhir = warnaTersimpan;
        // Hunt 31 C-r03: bila tidak ada pilihan yang lebih baru
        // dari respons ini, catatan + pratinjau diperbarui ke
        // warna terkonfirmasi — catatan gagal/"Tersimpan" lama
        // tidak boleh tetap tampil untuk warna yang lain. Bila
        // ada pilihan lebih baru (mis. warna bebas belum
        // disimpan), pratinjau + catatannya tidak ditimpa.
        if (urutan === urutanKlikAksen) {
            pakaiWarnaTersimpan();
            if (savedNote) {
                savedNote.textContent = ditolakBasi
                    ? 'Warna yang lebih baru sudah tersimpan (' + warnaTersimpan + ') — pratinjau dikembalikan ke warna itu. Klik lagi bila ingin menggantinya.'
                    : 'Tersimpan';
                clearTimeout(savedTimer);
                if (!ditolakBasi) {
                    savedTimer = setTimeout(function () { savedNote.textContent = ''; }, 2500);
                }
            }
            return;
        }
        // Hunt 32 C-r02: ada pilihan lebih baru berupa warna
        // bebas. Pratinjau tidak ditimpa, tetapi catatan HARUS
        // dinilai ulang terhadap warna terkonfirmasi baru:
        // warna bebas yang tadi sama dengan warna tersimpan
        // lama (catatan "Tersimpan") kini belum tersimpan bila
        // warna tersimpan sebenarnya sudah berubah oleh
        // respons basi ini — dan sebaliknya menjadi "Tersimpan"
        // bila ternyata persis warna yang terkonfirmasi.
        if (pilihanTerakhirBebas) {
            if (String(input.value || '').toUpperCase() === warnaTersimpan) {
                catatTersimpan();
            } else {
                catatBelumDisimpan();
            }
            return;
        }
        if (urutanGagalTerakhir > urutan && urutanKlikAksen === urutanGagalTerakhir) {
            catatGagalSimpan();
        }
    }
    document.querySelectorAll('.lc-accent-swatch').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var warna = btn.dataset.color.toUpperCase();
            pilihanTerakhirBebas = false;
            var urutan = naikkanUrutan();
            input.value = warna;
            hexLabel.textContent = warna;
            tandaiAktif(warna);
            // Pratinjau seketika: seluruh dashboard berubah tanpa
            // menunggu simpan / reload.
            pratinjauAksen(warna);
            // Catatan lama ("Tersimpan"/gagal) bukan untuk pilihan
            // ini — ganti sampai responsnya terkonfirmasi.
            if (savedNote) {
                savedNote.textContent = 'Menyimpan…';
                clearTimeout(savedTimer);
            }
            // Lalu simpan supaya bertahan sesudah reload (POST yang
            // sama seperti tombol Simpan; bila gagal, kirim form biasa).
            fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: new FormData(form),
            }).then(function (res) {
                // Verifikasi isi respons: redirect login/validasi yang
                // diikuti fetch menjadi 200 HTML bukan bukti tersimpan.
                // 409 = server menolak request basi ini dan menyebut
                // warna aktif yang lebih baru — itu konfirmasi warna
                // tersimpan, bukan kegagalan pilihan terbaru.
                return res.json().catch(function () { return null; }).then(function (data) {
                    return { status: res.status, ok: res.ok, data: data };
                });
            }).then(function (hasil) {
                var data = hasil.data;
                var warnaRespons = data ? String(data.accent_color || '').toUpperCase() : '';
                var warnaSah = /^#[0-9A-F]{6}$/.test(warnaRespons);
                if (hasil.status === 409 && data && data.ok === false && warnaSah) {
                    catatKonfirmasiBasi(urutan, warnaRespons, true);
                    return;
                }
                if (hasil.ok && data && data.ok === true && warnaRespons === warna) {
                    if (urutan !== urutanKlikAksen) {
                        catatKonfirmasiBasi(urutan, warna);
                        return;
                    }
                    urutanTerkonfirmasi = urutan;
                    warnaTersimpanTerakhir = warna;
                    catatTersimpan();
                    return;
                }
                if (urutan !== urutanKlikAksen) return; // respons basi
                urutanGagalTerakhir = urutan;
                catatGagalSimpan();
            }).catch(function () {
                if (urutan !== urutanKlikAksen) return; // respons basi
                urutanGagalTerakhir = urutan;
                catatGagalSimpan();
            });
        });
    });
    input.addEventListener('input', function () {
        // Pilihan warna bebas adalah pilihan TERBARU: naikkan
        // nomor urut
        // supaya respons swatch lama tidak menimpanya. Warna
        // bebas sendiri baru tersimpan lewat tombol Simpan.
        pilihanTerakhirBebas = true;
        naikkanUrutan();
        var warna = input.value.toUpperCase();
        hexLabel.textContent = warna;
        tandaiAktif(warna);
        pratinjauAksen(warna);
        // Hunt 31 C-r03: ganti catatan "Tersimpan" lama — warna
        // bebas ini belum tersimpan (kecuali persis warna yang
        // sudah terkonfirmasi tersimpan).
        if (warna === warnaTersimpanTerakhir) {
            catatTersimpan();
        } else {
            catatBelumDisimpan();
        }
    });

    // Glass frost: geser slider -> blur panel kaca berubah seketika.
    var frost = document.getElementById('glass_frost');
    var frostValue = document.getElementById('lc-frost-value');
    if (frost && frostValue) {
        frost.addEventListener('input', function () {
            var pct = parseInt(frost.value, 10) || 0;
            frostValue.textContent = pct + '%';
            document.body.style.setProperty('--lc-glass-blur', Math.round(18 * pct / 100) + 'px');
        });
    }
})();
