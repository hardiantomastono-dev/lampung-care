(function () {
    'use strict';

    initTema();
    initMenuDesktop();
    initMenuMobile();
    initBackButton();
    initStyledValidation();
    initCegahKirimGanda();
    initFormLacak();
    initDropdownDesa();
    initIntroPublic();
    initStatCountUp();
    initTogglePw();
    initCopyButtons();
    initBersihkanNotifSaatKeluar();

    /* Tombol mata kata sandi (6 Des 2026, hunt bug #8): SATU handler
       generik untuk SEMUA tombol .toggle-pw di halaman publik
       (Masuk/Daftar + Lupa Kata Sandi) — pakai data-target untuk
       menemukan inputnya, tukar ikon mata ↔ mata-tercoret.
       auth-panel.js TIDAK lagi punya handler sendiri supaya klik
       tidak mengganti dua kali. */
    var eyeOpenSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    var eyeOffSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>';

    /* Tombol salin kode lacak (permintaan user 2026-12-06, "buat kode
       acak bisa disalin biar ga susah"): SATU handler generik untuk
       SEMUA tombol [data-copy] — salin isi data-copy ke clipboard
       (navigator.clipboard + fallback textarea untuk konteks
       non-HTTPS), lalu ubah label tombol jadi "Disalin!" 2 detik. */
    function initCopyButtons() {
        document.querySelectorAll('[data-copy]').forEach(function (btn) {
            // Label asli + timer per tombol (Hunt 28 B-r13/C-r04):
            // klik kedua saat label hasil tampil diabaikan supaya
            // label tidak macet di "Disalin!".
            var labelAsli = btn.textContent;
            var timerLabel = null;
            var labelHasilTampil = false;
            btn.setAttribute('aria-live', 'polite');
            btn.addEventListener('click', function () {
                var text = btn.dataset.copy || '';
                if (!text || labelHasilTampil) return;
                /* Hunt 27 C-r06: "Disalin!" HANYA bila penyalinan
                   benar-benar berhasil; kegagalan fallback diberi
                   label jujur supaya warga menyalin manual. */
                var tampilkanHasil = function (berhasil) {
                    labelHasilTampil = true;
                    btn.textContent = berhasil ? 'Disalin!' : 'Gagal menyalin — salin manual';
                    clearTimeout(timerLabel);
                    timerLabel = setTimeout(function () {
                        btn.textContent = labelAsli;
                        labelHasilTampil = false;
                    }, berhasil ? 2000 : 4000);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(
                        function () { tampilkanHasil(true); },
                        function () { fallbackCopy(text, tampilkanHasil); }
                    );
                } else {
                    fallbackCopy(text, tampilkanHasil);
                }
            });
        });
        function fallbackCopy(text, tampilkanHasil) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var berhasil = false;
            try { berhasil = document.execCommand('copy') === true; } catch (e) { berhasil = false; }
            document.body.removeChild(ta);
            tampilkanHasil(berhasil);
        }
    }

    /* Hunt 31 C-r04: hitung mundur kode HANYA di auth-panel.js
       (halaman kode berdiri sendiri memuat file itu, bukan
       app.js) — salinan di sini dihapus supaya redaksi
       kondisional/pasti tidak drift dan dua timer tidak berebut
       textContent bila halaman kode suatu saat memakai layout. */

    /* Hunt 28 A-r02/B-r04: keluar lewat layout publik/hamburger
       juga membuang baseline notifikasi admin (lc-notif-seen*)
       dari localStorage komputer bersama. */
    function initBersihkanNotifSaatKeluar() {
        document.querySelectorAll('form').forEach(function (form) {
            var aksi = form.getAttribute('action') || '';
            if (!/\/(keluar|logout)(\?|$)/.test(aksi) && !form.classList.contains('nav-logout')) return;
            form.addEventListener('submit', function () {
                try {
                    Object.keys(window.localStorage)
                        .filter(function (k) { return k.indexOf('lc-notif-seen') === 0; })
                        .forEach(function (k) { window.localStorage.removeItem(k); });
                } catch (e) { /* localStorage tidak tersedia */ }
            });
        });
    }

    function initTogglePw() {
        document.querySelectorAll('.toggle-pw').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.dataset.target);
                if (!input) return;
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', String(show));
                var pwLabel = (btn.getAttribute('aria-label') || 'kata sandi').replace(/^(Tampilkan|Sembunyikan)\s+/, '');
                btn.setAttribute('aria-label', (show ? 'Sembunyikan ' : 'Tampilkan ') + pwLabel);
                btn.innerHTML = show ? eyeOffSvg : eyeOpenSvg;
                input.focus();
            });
        });
    }

    /* ZIP #134 — kata sandi TIDAK PERNAH terisi otomatis / terlihat
       terang (foto user 11 Des 07:30, Masuk warga). Halaman publik
       (layout ini) saat ini tidak punya kolom kata sandi — guard ini
       pertahanan lapis kedua bila ada kolom kata sandi di halaman
       publik kelak; logika yang sama dengan auth-panel.js (halaman
       warga) dan admin.js (dasbor). Akar: ZIP #133 mengganti
       autocomplete menjadi "off", tapi browser SENGAJA mengabaikan
       autocomplete="off" pada kolom kredensial. Yang dipatuhi browser
       untuk TIDAK mengisi kredensial tersimpan: "new-password".
       Guard: type="password", nilai dikosongkan, readonly sampai
       fokus, tombol mata dikembalikan tertutup; diulang saat pageshow
       (bfcache). Penegasan user 11 Des 07:38: ketik MANUAL saja —
       prompt "Simpan kata sandi?" Chrome tetap boleh muncul dan
       pengguna yang pencet (readonly lepas saat fokus, submit normal). */
    function initKunciKataSandi() {
        function kunci() {
            // Pilih juga [data-lc-kunci]: kolom yang sempat dibuka
            // matanya (type="text") tidak lagi cocok dengan
            // input[type="password"].
            document.querySelectorAll('input[type="password"], input[data-lc-kunci="1"]').forEach(function (input) {
                input.type = 'password';
                input.value = '';
                input.setAttribute('autocomplete', 'new-password');
                if (!input.hasAttribute('data-lc-kunci')) {
                    input.setAttribute('data-lc-kunci', '1');
                    input.setAttribute('readonly', '');
                    input.addEventListener('focus', function () {
                        input.removeAttribute('readonly');
                    });
                } else if (document.activeElement !== input) {
                    input.setAttribute('readonly', '');
                }
            });
            document.querySelectorAll('.toggle-pw').forEach(function (btn) {
                btn.setAttribute('aria-pressed', 'false');
                var pwLabel = (btn.getAttribute('aria-label') || 'kata sandi').replace(/^(Tampilkan|Sembunyikan)\s+/, '');
                btn.setAttribute('aria-label', 'Tampilkan ' + pwLabel);
                btn.innerHTML = eyeOpenSvg;
            });
        }

        kunci();
        window.addEventListener('pageshow', kunci);
    }

    /* Tema gelap/terang (preview LC-EXTRA): saat load ikuti sistem,
       tombol .thbtn mengganti tema dengan sapuan lingkaran dari tengah
       tombol (overlay warna tema TUJUAN membesar menutupi layar, tema
       diganti tepat saat layar tertutup 320ms, overlay memudar 0.15s
       lalu dihapus; hormati prefers-reduced-motion + guard
       anti-klik-ganda). Adaptasi Laravel (multi-halaman; preview
       adalah SPA sehingga tidak butuh ini): pilihan disimpan di
       localStorage kunci 'lc-theme' supaya tetap berlaku pindah
       halaman; localStorage didahulukan atas prefers-color-scheme.
       Init HANYA bila ada .thbtn di halaman (layout admin tidak
       punya tombol tema, jadi tidak ikut berubah). */
    function initTema() {
        if (!document.querySelector('.thbtn')) {
            return;
        }

        var root = document.documentElement;
        var stored = null;

        try {
            stored = window.localStorage.getItem('lc-theme');
        } catch (e) {
            stored = null;
        }

        if (stored === 'dark') {
            root.setAttribute('data-theme', 'dark');
        } else if (stored === 'light') {
            root.removeAttribute('data-theme');
        }
        /* Default TERANG (keputusan user 6 Des 2026 — "hitam"):
           JANGAN ikuti prefers-color-scheme sistem; laptop user
           mode gelap sehingga situs selalu hitam padahal user mau
           terang. Gelap hanya bila user sendiri memilihnya lewat
           tombol .thbtn (tersimpan 'dark' di localStorage). */

        var sweeping = false;

        document.addEventListener('click', function (event) {
            var b = event.target && event.target.closest ? event.target.closest('.thbtn') : null;

            if (!b) {
                return;
            }

            var cur = root.getAttribute('data-theme') === 'dark';

            function applyTheme() {
                if (cur) {
                    root.removeAttribute('data-theme');
                } else {
                    root.setAttribute('data-theme', 'dark');
                }

                try {
                    window.localStorage.setItem('lc-theme', cur ? 'light' : 'dark');
                } catch (e) {
                    /* Penyimpanan tidak tersedia (mode privat dsb):
                       tema tetap berganti untuk halaman ini. */
                }
            }

            var reduce = false;

            try {
                reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
            } catch (e) {
                reduce = false;
            }

            if (reduce || sweeping || !document.body) {
                applyTheme();
                return;
            }

            try {
                var r = b.getBoundingClientRect();
                var cx = r.left + r.width / 2;
                var cy = r.top + r.height / 2;
                var vw = window.innerWidth || root.clientWidth || 0;
                var vh = window.innerHeight || root.clientHeight || 0;
                var dx = Math.max(cx, vw - cx);
                var dy = Math.max(cy, vh - cy);
                var rad = Math.ceil(Math.sqrt(dx * dx + dy * dy)) + 8;
                var ov = document.createElement('div');
                ov.setAttribute('aria-hidden', 'true');
                ov.style.cssText = 'position:fixed;left:' + cx + 'px;top:' + cy + 'px;width:' + (rad * 2) + 'px;height:' + (rad * 2) + 'px;margin-left:' + (-rad) + 'px;margin-top:' + (-rad) + 'px;border-radius:50%;background:' + (cur ? '#fbf5e4' : '#0f1512') + ';z-index:2147483000;pointer-events:none;transform:scale(0);will-change:transform,opacity';
                document.body.appendChild(ov);
                sweeping = true;
                var done = false;

                function finish() {
                    if (done) {
                        return;
                    }

                    done = true;
                    applyTheme();
                    ov.style.transition = 'opacity .15s ease';
                    ov.style.opacity = '0';
                    setTimeout(function () {
                        if (ov.parentNode) {
                            ov.parentNode.removeChild(ov);
                        }

                        sweeping = false;
                    }, 170);
                }

                requestAnimationFrame(function () {
                    requestAnimationFrame(function () {
                        ov.style.transition = 'transform .3s cubic-bezier(.6,.02,.25,1)';
                        ov.style.transform = 'scale(1)';
                        setTimeout(finish, 320);
                    });
                });
            } catch (e) {
                applyTheme();
            }
        }, false);
    }

    /* Tombol kembali (.js-back, partials/back-button): kembali ke
       halaman sebelumnya (history.back) bila ada riwayat, supaya
       pengguna kembali persis ke tempat dia berasal (mis. peta di
       Beranda, posisi scroll terjaga) — bukan lewat Beranda dulu.
       Kalau tidak ada riwayat (dibuka langsung), biarkan href
       (fallback ke halaman induk) yang jalan. */
    function initBackButton() {
        document.addEventListener('click', function (event) {
            var b = event.target && event.target.closest ? event.target.closest('.js-back') : null;

            if (!b) {
                return;
            }

            if (window.history.length > 1) {
                event.preventDefault();
                window.history.back();
            }
        });
    }

    /* Menu hamburger desktop (#dmenu-btn/#dmenu): pola sama seperti menu
       mobile — klik tombol toggle, klik di luar / Escape menutup.
       Tambahan dari preview (LC-HEADER2): klik tautan di dalam
       dropdown juga menutupnya (penting untuk tautan jangkar satu
       halaman seperti Nomor Darurat di beranda). */
    function initMenuDesktop() {
        var menuBtn = document.getElementById('dmenu-btn');
        var menu = document.getElementById('dmenu');

        if (!menuBtn || !menu) {
            return;
        }

        menuBtn.addEventListener('click', function (event) {
            event.stopPropagation();
            var terbuka = menu.hidden;
            menu.hidden = !terbuka;
            menuBtn.setAttribute('aria-expanded', terbuka ? 'true' : 'false');
            menuBtn.setAttribute('aria-label', terbuka ? 'Tutup menu' : 'Menu lainnya');
        });

        menu.addEventListener('click', function (event) {
            if (event.target.closest && event.target.closest('a')) {
                menu.hidden = true;
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', 'Menu lainnya');
            }
        });

        document.addEventListener('click', function (event) {
            if (!menu.hidden && !menu.contains(event.target)) {
                menu.hidden = true;
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', 'Menu lainnya');
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !menu.hidden) {
                menu.hidden = true;
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', 'Menu lainnya');
                menuBtn.focus();
            }
        });
    }

    /* Menu mobile (hamburger HP): tombol #mmenu-btn membuka/menutup
       dropdown #mmenu (item yang sama dengan nav). Tanpa JS, dropdown
       tetap tersembunyi (hidden); klik di luar / Escape menutupnya. */
    function initMenuMobile() {
        var menuBtn = document.getElementById('mmenu-btn');
        var menu = document.getElementById('mmenu');

        if (!menuBtn || !menu) {
            return;
        }

        menuBtn.addEventListener('click', function (event) {
            event.stopPropagation();
            var terbuka = menu.hidden;
            menu.hidden = !terbuka;
            menuBtn.setAttribute('aria-expanded', terbuka ? 'true' : 'false');
            menuBtn.setAttribute('aria-label', terbuka ? 'Tutup menu' : 'Buka menu');
        });

        document.addEventListener('click', function (event) {
            if (!menu.hidden && !menu.contains(event.target)) {
                menu.hidden = true;
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', 'Buka menu');
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !menu.hidden) {
                menu.hidden = true;
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', 'Buka menu');
                menuBtn.focus();
            }
        });
    }

    /* Form lacak: arahkan ke /lacak/{kode}. */
    function initFormLacak() {
        var trackForm = document.getElementById('track-form');
        var trackInput = document.getElementById('kode');

        if (!trackForm || !trackInput) {
            return;
        }

        trackForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var kode = trackInput.value.trim().toUpperCase();
            window.location.href = '/lacak/' + encodeURIComponent(kode);
        });
    }

    /* Validasi bergaya bersama (2026-12-06, AB): semua form publik
       class .fm pakai novalidate + pola yang sama seperti form auth —
       field tidak valid ditandai .is-invalid (border merah + ikon seru
       + goyang, CSS .fm .is-invalid di 02-laravel.css) + <span
       class="field-error"> di bawah field + fokus ke field pertama
       yang salah. Tooltip bawaan browser ("Harap isi bidang ini")
       tidak pernah muncul. Aturan validasi TIDAK dilonggarkan —
       required/pattern/minlength tetap diperiksa lewat checkValidity();
       server-side tetap berjalan. Form auth (loginForm/registerForm)
       tidak ikut — sudah punya validator sendiri (.input-box.invalid).
       Didaftarkan SEBELUM initFormLacak supaya submit yang tidak valid
       dihentikan (stopImmediatePropagation) sebelum redirect /lacak. */
    function initStyledValidation() {
        document.querySelectorAll('form.fm[novalidate]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!validateStyledForm(form)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            });

            form.querySelectorAll('input, select, textarea').forEach(function (field) {
                field.addEventListener('input', function () { clearStyledFieldError(field); });
                field.addEventListener('change', function () { clearStyledFieldError(field); });
            });
        });
    }

    // Elemen yang ditandai .is-invalid: field itu sendiri, KECUALI input
    // file foto — yang ditandai wrapper .lc-up (varian CSS-nya ada).
    function styledErrorTarget(field) {
        if (field.type === 'file') {
            var box = field.closest('.lc-up');
            if (box) return box;
        }
        return field;
    }

    function styledErrorMessage(field) {
        var v = field.validity;
        if (v.valueMissing) return 'Wajib diisi.';
        if (v.tooShort) return 'Minimal ' + field.minLength + ' karakter.';
        if (v.tooLong) return 'Maksimal ' + field.maxLength + ' karakter.';
        if (v.patternMismatch || v.typeMismatch) {
            // Pesan SPESIFIK per field (hunt putaran 8 #17) — SAMA
            // dengan pesan regex server supaya klien dan server tidak
            // berkata beda: WA memakai pesan kanonis ReportController /
            // AuthController@register; kode lacak memakai petunjuk
            // format (pesan server Riwayat sengaja generik supaya
            // tidak membocorkan apakah kode itu ada, jadi pesan klien
            // hanya menyebut formatnya, bukan kecocokannya).
            if (field.name === 'reporter_wa' || field.name === 'wa' || field.name === 'whatsapp') {
                return 'Nomor WhatsApp harus format Indonesia (08xxxxxxxxxx, 62xxxxxxxxxx, atau +62xxxxxxxxxx), hanya angka, 10–15 digit.';
            }
            if (field.name === 'kode') return 'Format kode lacak tidak sesuai — contoh: LC-AB12CD34.';
            if (field.name === 'captcha') return 'Jawaban harus berupa angka.';
            if (field.type === 'email') return 'Masukkan alamat email yang valid.';
            return 'Format tidak sesuai.';
        }
        return field.validationMessage || 'Tidak valid.';
    }

    function markStyledFieldError(field) {
        var target = styledErrorTarget(field);
        target.classList.remove('is-invalid');
        void target.offsetWidth; // restart animasi goyang tiap submit
        target.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        // Pakai .field-error yang sudah ada (mis. dari @error server),
        // atau buat satu di bawah field/wrapper.
        var label = field.closest('label');
        var msg = label ? label.querySelector('.field-error') : null;
        if (!msg) {
            msg = document.createElement('span');
            msg.className = 'field-error';
            target.parentNode.insertBefore(msg, target.nextSibling);
        }
        msg.textContent = styledErrorMessage(field);
    }

    function clearStyledFieldError(field) {
        if (field.checkValidity()) {
            var target = styledErrorTarget(field);
            target.classList.remove('is-invalid');
            field.removeAttribute('aria-invalid');
            var label = field.closest('label');
            var msg = label ? label.querySelector('.field-error') : null;
            if (msg) msg.remove();
        }
    }

    function validateStyledForm(form) {
        var firstBad = null;
        form.querySelectorAll('input, select, textarea').forEach(function (field) {
            if (field.disabled) return;
            if (!field.checkValidity()) {
                markStyledFieldError(field);
                if (!firstBad) firstBad = field;
            }
        });
        if (firstBad) firstBad.focus();
        return !firstBad;
    }

    /* Cegah kirim ganda (hunt putaran 8 #13): klik ganda / Enter ganda
       pada form Lapor bisa menyimpan laporan duplikat (POST pertama
       tersimpan, POST kedua gagal captcha sekali pakai, pengguna
       mengira gagal lalu mengirim lagi), dan pada tombol Dukung bisa
       menimpa flash sukses dengan flash error. Karena init ini
       dipanggil SETELAH initStyledValidation, listener-nya terdaftar
       sesudah listener validasi: bila validasi klien gagal, validasi
       memanggil stopImmediatePropagation sehingga tombol TIDAK jadi
       nonaktif dan pengguna tetap bisa memperbaiki lalu mengirim
       ulang. Form auth (loginForm/registerForm) ikut sejak R11-15
       (hunt putaran 11) — DIPERLUAS LEWAT SELECTOR, bukan class fm,
       supaya initStyledValidation tidak ikut mengambil alih validasi
       auth (punya validator sendiri di auth-panel.js). Validator auth
       terdaftar sesudah app.js dan hanya memanggil preventDefault()
       saat tidak valid, jadi penonaktifan tombol DITUNDA satu tick:
       bila submit ternyata dibatalkan validator lain, flag dihapus
       dan tombol tidak terkunci. Form login admin TIDAK dimuat di
       sini (halaman login admin standalone, tanpa app.js) — guard-nya
       ada di admin-login-validate.js. Tombol diaktifkan lagi saat
       kembali lewat riwayat browser (pageshow / bfcache). */
    function initCegahKirimGanda() {
        var forms = Array.prototype.slice.call(document.querySelectorAll('form.fm, form[action*="/dukung"], #loginForm, #registerForm'));

        forms.forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.dikirim === '1') {
                    event.preventDefault();
                    return;
                }

                form.dataset.dikirim = '1';
                // Tunda penonaktifan tombol: listener validasi lain
                // (mis. auth-panel.js) masih bisa membatalkan submit
                // sesudah listener ini jalan. Bila dibatalkan, flag
                // dihapus supaya form tetap bisa dikirim ulang.
                setTimeout(function () {
                    if (event.defaultPrevented) {
                        delete form.dataset.dikirim;
                        return;
                    }
                    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                        btn.disabled = true;
                    });
                }, 0);
            });
        });

        window.addEventListener('pageshow', function () {
            forms.forEach(function (form) {
                delete form.dataset.dikirim;
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                    btn.disabled = false;
                });
            });
        });
    }

    /* Dropdown berantai Kecamatan -> Desa (dipakai form laporan). */
    function initDropdownDesa() {
        var districtSelect = document.getElementById('district_id');
        var villageSelect = document.getElementById('village_id');
        // Hunt 32 C-r08: hint di bawah dropdown desa (aria-live di
        // Blade) mengikuti keadaan — tidak lagi statis menyuruh
        // "pilih kecamatan terlebih dahulu" sesudah kecamatan
        // dipilih/desa termuat/gagal, dan perubahan keadaan
        // memuat/termumat/gagal diumumkan ke pembaca layar.
        var villageHint = document.getElementById('village_hint');

        if (!districtSelect || !villageSelect) {
            return;
        }

        districtSelect.addEventListener('change', function () {
            loadVillages(districtSelect.value, null);
        });

        // Saat form kembali dengan error validasi, isi ulang desa sesuai
        // kecamatan terpilih.
        var initialDistrict = districtSelect.value;
        var initialVillage = villageSelect.getAttribute('data-selected');

        if (initialDistrict && villageSelect.options.length <= 1) {
            loadVillages(initialDistrict, initialVillage);
        }

        /* pesanPlaceholder: bila fetch desa gagal, placeholder
           menampilkan pesan error itu dan dropdown tetap AKTIF (tidak
           disabled) supaya pengguna bisa mencoba lagi dengan memilih
           ulang kecamatan — form tidak buntu tanpa penjelasan. Pesan
           yang sama dipakai bila kecamatan TIDAK PUNYA desa sama
           sekali (hunt putaran 8 #21): placeholder menjelaskan
           "Kecamatan ini belum punya data desa." dan dropdown tetap
           aktif, bukan di-disable permanen (field disabled tidak ikut
           ter-submit sehingga server selalu membalas "Desa wajib
           dipilih"). Tanpa kecamatan terpilih / tanpa URL endpoint,
           placeholder tetap "Pilih desa" dan dropdown disabled. */
        function setVillageOptions(villages, selectedId, pesanPlaceholder) {
            villageSelect.innerHTML = '';

            var placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = pesanPlaceholder || 'Pilih desa';
            villageSelect.appendChild(placeholder);

            villages.forEach(function (village) {
                var option = document.createElement('option');
                option.value = village.id;
                option.textContent = village.name;

                if (selectedId && String(village.id) === String(selectedId)) {
                    option.selected = true;
                }

                villageSelect.appendChild(option);
            });

            villageSelect.disabled = !pesanPlaceholder && villages.length === 0;
            villageSelect.removeAttribute('aria-busy');
            perbaruiHintDesa(villages, pesanPlaceholder);
        }

        // Hunt 32 C-r08: teks hint jujur per keadaan dropdown desa.
        // Keadaan dibaca dari placeholder yang sama dengan yang
        // tampil di dropdown, jadi hint dan placeholder tidak bisa
        // bertentangan; aria-live pada hint mengumumkan perubahan
        // memuat -> termuat/gagal ke pembaca layar.
        function perbaruiHintDesa(villages, pesanPlaceholder) {
            if (!villageHint) {
                return;
            }

            if (pesanPlaceholder === 'Memuat daftar desa…') {
                villageHint.textContent = 'Memuat daftar desa untuk kecamatan yang dipilih…';
            } else if (pesanPlaceholder === 'Kecamatan ini belum punya data desa.') {
                villageHint.textContent = 'Kecamatan ini belum punya data desa.';
            } else if (pesanPlaceholder === 'Gagal memuat daftar desa. Periksa koneksi lalu coba lagi.') {
                villageHint.textContent = 'Gagal memuat daftar desa. Periksa koneksi lalu pilih ulang kecamatan untuk mencoba lagi.';
            } else if (pesanPlaceholder === 'Sesi Anda sudah berakhir. Mengarahkan ke halaman Masuk…') {
                villageHint.textContent = 'Sesi Anda sudah berakhir. Mengarahkan ke halaman Masuk…';
            } else if (villages.length > 0) {
                villageHint.textContent = 'Daftar desa sudah termuat — pilih desa Anda.';
            } else if (!districtSelect.value) {
                villageHint.textContent = 'Pilih kecamatan terlebih dahulu untuk memuat daftar desa.';
            } else {
                // Kecamatan terpilih tetapi daftar tidak bisa dimuat
                // dari halaman ini (URL endpoint tidak tersedia).
                villageHint.textContent = 'Daftar desa belum bisa dimuat dari halaman ini — muat ulang halaman lalu coba lagi.';
            }
        }

        // Hunt 30 C-r10: nomor urut permintaan desa — respons
        // kecamatan lama yang lambat tidak menimpa daftar desa
        // kecamatan yang dipilih sesudahnya.
        var urutanDesa = 0;

        function loadVillages(districtId, selectedId) {
            var urutan = ++urutanDesa;
            if (!districtId) {
                setVillageOptions([], null);
                return;
            }

            // URL endpoint desa diteruskan dari Blade lewat atribut
            // data-desa-url pada form (route('api.villages')) — jangan
            // hardcode '/api/desa/' di sini.
            var formDesa = districtSelect.closest('form');
            var desaUrlTemplate = formDesa ? formDesa.getAttribute('data-desa-url') : null;

            if (!desaUrlTemplate) {
                setVillageOptions([], null);
                return;
            }

            // Hunt 31 C-r05: selama memuat, ganti opsi jadi satu
            // placeholder "Memuat daftar desa…" (disabled) —
            // desa kecamatan lama tidak boleh tetap tampil
            // terpilih berdampingan dengan kecamatan baru.
            setVillageOptions([], null, 'Memuat daftar desa…');
            villageSelect.disabled = true;
            villageSelect.setAttribute('aria-busy', 'true');

            fetch(desaUrlTemplate.replace(':id', encodeURIComponent(districtId)), {
                headers: { Accept: 'application/json' },
            })
                .then(function (response) {
                    if (urutan !== urutanDesa) { return null; } // respons basi
                    /* Hunt 21 M8: 401 = sesi kedaluwarsa — arahkan
                       ke Masuk dengan pesan sesi habis, bukan pesan
                       gagal muat yang menyesatkan. */
                    if (response.status === 401) {
                        return response.json().catch(function () { return {}; }).then(function (data) {
                            if (urutan !== urutanDesa) { throw new Error('Respons desa basi'); }
                            setVillageOptions([], null, 'Sesi Anda sudah berakhir. Mengarahkan ke halaman Masuk…');
                            window.location.href = data.login_url || '/masuk?sesi=habis';
                            throw new Error('Sesi berakhir');
                        });
                    }

                    if (!response.ok) {
                        throw new Error('Gagal memuat daftar desa.');
                    }

                    return response.json();
                })
                .then(function (villages) {
                    if (villages === null || urutan !== urutanDesa) { return; } // respons basi
                    if (String(districtSelect.value) !== String(districtId)) { return; }
                    var daftar = Array.isArray(villages) ? villages : [];
                    setVillageOptions(daftar, selectedId, daftar.length === 0 ? 'Kecamatan ini belum punya data desa.' : null);
                })
                .catch(function (err) {
                    if (err && (err.message === 'Sesi berakhir' || err.message === 'Respons desa basi')) { return; }
                    if (urutan !== urutanDesa) { return; } // respons basi
                    setVillageOptions([], null, 'Gagal memuat daftar desa. Periksa koneksi lalu coba lagi.');
                });
        }
    }
    /* -- Intro / layar loading publik: sekali per sesi, ±1,4 dtk, bisa
       dilewati. Di-port dari admin.js (intro dasbor) — kunci
       sessionStorage dibedakan ('lc-intro-public-seen') supaya intro
       publik tetap tampil walau intro admin sudah pernah dilihat, dan
       sebaliknya. prefers-reduced-motion SENGAJA TIDAK dihormati di sini
       (2026-12-06, keputusan ZIP #39 — sama seperti denyut pin peta):
       banyak HP (mis. Vivo) mengaktifkan "hapus animasi" di pengaturan
       aksesibilitas sehingga intro tidak pernah tampil; user eksplisit
       mau animasi intro SELALU tampil. Sekali-per-sesi (introSeen)
       tetap dipertahankan. -- */
    function initIntroPublic() {
        var intro = document.getElementById('lc-intro');
        if (!intro) {
            return;
        }
        var introSkip = document.getElementById('lc-intro-skip');
        var introSeen = false;
        try { introSeen = window.sessionStorage.getItem('lc-intro-public-seen') === '1'; } catch (e) { /* abaikan */ }

        function finishIntro() {
            intro.classList.add('done');
            try { window.sessionStorage.setItem('lc-intro-public-seen', '1'); } catch (e) { /* abaikan */ }
        }

        if (introSeen) {
            intro.classList.add('done');
            return;
        }
        intro.classList.add('play');
        window.setTimeout(finishIntro, 1400);
        if (introSkip) {
            introSkip.addEventListener('click', finishIntro);
        }
    }

    /* -- Count-up statistik beranda (preview: angka .st b naik dari 0 ke
       nilai akhir selama 1200ms, ease-out cubic, via requestAnimationFrame;
       sufiks "+" dipertahankan). Dijalankan saat seksi .stats masuk
       viewport (IntersectionObserver; fallback: langsung bila API tidak
       ada). prefers-reduced-motion: angka akhir tampil langsung tanpa
       animasi. Nilai akhir TIDAK diubah — dibaca dari teks yang dirender
       Blade (config/demo.php). -- */
    function initStatCountUp() {
        var nums = Array.prototype.slice.call(document.querySelectorAll('.stats .st b'));
        if (!nums.length) {
            return;
        }
        var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduceMotion) {
            return;
        }
        var targets = nums.map(function (b) {
            var text = b.textContent || '';
            return {
                el: b,
                n: parseInt(text, 10) || 0,
                suffix: text.replace(/^[0-9]+/, ''),
            };
        });
        targets.forEach(function (t) {
            t.el.textContent = '0' + t.suffix;
        });
        function animate(t) {
            var t0 = null;
            function frame(ts) {
                if (t0 === null) { t0 = ts; }
                var r = Math.min(1, (ts - t0) / 1200);
                t.el.textContent = Math.round(t.n * (1 - Math.pow(1 - r, 3))) + t.suffix;
                if (r < 1) { requestAnimationFrame(frame); }
            }
            requestAnimationFrame(frame);
        }
        function runAll() {
            targets.forEach(animate);
        }
        var stats = document.querySelector('.stats');
        if (!stats || !('IntersectionObserver' in window)) {
            runAll();
            return;
        }
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    runAll();
                    io.disconnect();
                }
            });
        }, { threshold: 0.3 });
        io.observe(stats);
    }

    // ZIP #134: kunci kolom kata sandi — dipanggil di akhir IIFE
    // supaya eyeOpenSvg (var di atas) sudah terisi saat guard jalan.
    initKunciKataSandi();
})();
