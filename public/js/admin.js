'use strict';

/* Dasbor Admin Lampung Care — tanpa library.
   Hanya presentasi: drawer sidebar (HP), fokus kotak cari (Ctrl/Cmd+K),
   tutup drawer dengan Escape, intro sinematik sekali per sesi,
   saklar kurangi-gerakan, tombol mata kata sandi di layar login. */

(function () {
    var body = document.body;
    var docEl = document.documentElement;
    docEl.classList.add('lc-js');

    var hamburger = document.getElementById('lc-hamburger');
    var sidebarClose = document.getElementById('lc-sidebar-close');
    var scrim = document.getElementById('lc-scrim');
    var sidebar = document.getElementById('lc-sidebar');
    var searchInput = document.getElementById('lc-search');
    var mobileSearchBtn = document.getElementById('lc-mobilebar-search');

    function openDrawer() {
        body.classList.add('lc-nav-open');
        if (hamburger) { hamburger.setAttribute('aria-expanded', 'true'); }
    }

    function closeDrawer() {
        body.classList.remove('lc-nav-open');
        if (hamburger) { hamburger.setAttribute('aria-expanded', 'false'); }
    }

    function toggleDrawer() {
        if (body.classList.contains('lc-nav-open')) {
            closeDrawer();
        } else {
            openDrawer();
        }
    }

    if (hamburger) {
        hamburger.addEventListener('click', toggleDrawer);
    }

    if (sidebarClose) {
        sidebarClose.addEventListener('click', closeDrawer);
    }

    if (scrim) {
        scrim.addEventListener('click', closeDrawer);
    }

    // Tutup drawer saat menu diklik (hanya relevan di HP).
    if (sidebar) {
        sidebar.addEventListener('click', function (event) {
            var target = event.target.closest('a, button');
            if (target && window.matchMedia('(max-width: 900px)').matches) {
                closeDrawer();
            }
        });
    }

    /* -- Posisi scroll sidebar dipertahankan antar-halaman
       (ZIP #101, laporan user 8 Des: klik Pengaturan membuat
       sidebar balik ke atas, harus scroll lagi). Posisi disimpan
       di sessionStorage setiap sidebar digeser (dan tepat sebelum
       menu diklik, untuk geseran terakhir), lalu dipulihkan saat
       halaman berikutnya dimuat. Belum ada posisi tersimpan =
       menu aktif digeser supaya terlihat. Hanya presentasi. -- */
    if (sidebar) {
        /* Hunt 21 r14: kunci per akun admin — posisi scroll akun
           sebelumnya tidak dipakai akun berikutnya di tab yang
           sama; kunci lama tanpa id dibuang. */
        var sidebarAdminId = sidebar.getAttribute('data-admin-id') || '';
        var sidebarScrollKey = 'lc-sidebar-scroll:' + sidebarAdminId;
        try { window.sessionStorage.removeItem('lc-sidebar-scroll'); } catch (e) { /* abaikan */ }
        var sidebarScrollSaved = null;
        try { sidebarScrollSaved = window.sessionStorage.getItem(sidebarScrollKey); } catch (e) { /* abaikan */ }

        if (sidebarScrollSaved !== null && !isNaN(parseInt(sidebarScrollSaved, 10))) {
            sidebar.scrollTop = parseInt(sidebarScrollSaved, 10);
        } else {
            var activeNav = sidebar.querySelector('.lc-nav-item.is-active');
            if (activeNav && activeNav.offsetTop + activeNav.offsetHeight > sidebar.clientHeight) {
                sidebar.scrollTop = activeNav.offsetTop - 80;
            }
        }

        var sidebarScrollQueued = false;
        function saveSidebarScroll() {
            try { window.sessionStorage.setItem(sidebarScrollKey, String(sidebar.scrollTop)); } catch (e) { /* abaikan */ }
        }
        sidebar.addEventListener('scroll', function () {
            if (sidebarScrollQueued) { return; }
            sidebarScrollQueued = true;
            window.requestAnimationFrame(function () {
                sidebarScrollQueued = false;
                saveSidebarScroll();
            });
        }, { passive: true });
        sidebar.addEventListener('click', function (event) {
            if (event.target.closest('a')) { saveSidebarScroll(); }
        });

        /* Hunt 21 r14: keluar = posisi scroll dibuang sekalian.
           Hunt 27 A-r05: baseline notifikasi (public_id antrean di
           localStorage 'lc-notif-seen*') juga dibuang saat keluar —
           tidak boleh tertinggal di profil browser bersama. */
        var logoutForm = sidebar.querySelector('form.lc-nav-logout');
        if (logoutForm) {
            logoutForm.addEventListener('submit', function () {
                try {
                    Object.keys(window.sessionStorage)
                        .filter(function (k) { return k.indexOf('lc-sidebar-scroll') === 0; })
                        .forEach(function (k) { window.sessionStorage.removeItem(k); });
                } catch (e) { /* abaikan */ }
                try {
                    Object.keys(window.localStorage)
                        .filter(function (k) { return k.indexOf('lc-notif-seen') === 0; })
                        .forEach(function (k) { window.localStorage.removeItem(k); });
                } catch (e) { /* abaikan */ }
            });
        }
    }

    // Ikon cari di bilah atas HP: fokus ke kotak cari.
    if (mobileSearchBtn && searchInput) {
        mobileSearchBtn.addEventListener('click', function () {
            searchInput.scrollIntoView({ block: 'nearest' });
            searchInput.focus();
        });
    }

    document.addEventListener('keydown', function (event) {
        // Ctrl/Cmd+K: fokus kotak cari.
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            if (searchInput) {
                event.preventDefault();
                searchInput.focus();
                searchInput.select();
            }
            return;
        }

        // Escape: tutup drawer.
        if (event.key === 'Escape') {
            closeDrawer();
        }
    });

    /* -- Kurangi gerakan (tersimpan lokal, hanya presentasi). -- */
    var reduceToggle = document.getElementById('lc-reduce-motion');
    var reduceSaved = document.getElementById('lc-reduce-saved');
    var reduceSavedTimer = null;
    var reduceStored = null;
    // Hunt 30 C-r05: kegagalan BACA tidak ditelan — pilihan
    // tersimpan mungkin ada tetapi tak terbaca, saklar mengikuti
    // sistem untuk sesi ini dan itu dinyatakan di catatan.
    var reduceBacaGagal = false;
    try { reduceStored = window.localStorage.getItem('lc-reduce-motion'); } catch (e) { reduceBacaGagal = true; }
    var reduceSystem = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduceStored === '1' || (reduceStored === null && reduceSystem)) {
        body.classList.add('lc-reduce-motion');
    }
    if (reduceToggle) {
        reduceToggle.checked = body.classList.contains('lc-reduce-motion');
        if (reduceBacaGagal && reduceSaved) {
            reduceSaved.textContent = 'Pilihan tersimpan tidak terbaca di browser ini — saklar mengikuti pengaturan sistem untuk sesi ini. Geser saklar untuk menyimpan pilihan.';
        }
        reduceToggle.addEventListener('change', function () {
            body.classList.toggle('lc-reduce-motion', reduceToggle.checked);
            var reduceTersimpan = true;
            try { window.localStorage.setItem('lc-reduce-motion', reduceToggle.checked ? '1' : '0'); } catch (e) { reduceTersimpan = false; }
            /* Umpan balik "Tersimpan" (2026-12-07): saklar tanpa
               tombol Simpan ini tersimpan otomatis, tapi tanpa umpan
               balik user mengira tidak terjadi apa-apa. Pola yang
               sama dengan catatTersimpan() di admin-settings.js. */
            if (reduceSaved) {
                reduceSaved.textContent = reduceTersimpan ? 'Tersimpan' : 'Gagal menyimpan di browser ini — pilihan ini hilang saat halaman dimuat ulang.';
                clearTimeout(reduceSavedTimer);
                // Hunt 29 C-r4: catatan GAGAL tidak ikut hilang dalam
                // 2,5 detik seperti "Tersimpan" — tetap tampil sampai
                // saklar digeser lagi dan berhasil tersimpan.
                if (reduceTersimpan) {
                    reduceSavedTimer = setTimeout(function () { reduceSaved.textContent = ''; }, 2500);
                }
            }
        });
    }

    /* -- Intro sinematik: sekali per sesi, ±1,4 dtk, bisa dilewati. -- */
    var intro = document.getElementById('lc-intro');
    var introSkip = document.getElementById('lc-intro-skip');
    var introSeen = false;
    try { introSeen = window.sessionStorage.getItem('lc-intro-seen') === '1'; } catch (e) { /* abaikan */ }

    function assemble() {
        body.classList.add('lc-assembled');
    }

    function finishIntro() {
        if (intro) { intro.classList.add('done'); }
        try { window.sessionStorage.setItem('lc-intro-seen', '1'); } catch (e) { /* abaikan */ }
        assemble();
    }

    if (intro) {
        if (introSeen || body.classList.contains('lc-reduce-motion') || reduceSystem) {
            intro.classList.add('done');
            assemble();
        } else {
            intro.classList.add('play');
            window.setTimeout(finishIntro, 1400);
            if (introSkip) {
                introSkip.addEventListener('click', finishIntro);
            }
        }
    } else {
        assemble();
    }

    // Putar ulang intro (dari Pengaturan → Tampilan).
    var replayBtn = document.getElementById('lc-replay-intro');
    if (replayBtn) {
        replayBtn.addEventListener('click', function () {
            try { window.sessionStorage.removeItem('lc-intro-seen'); } catch (e) { /* abaikan */ }
            window.location.reload();
        });
    }

    /* -- Panel detail (drawer): buka detail laporan tanpa pindah halaman.
       Isi diambil dari halaman detail yang sudah ada (fetch same-origin,
       sesi login yang sama); bila fetch gagal, navigasi biasa jalan. -- */
    var drawer = document.getElementById('lc-drawer');
    var drawerBackdrop = document.getElementById('lc-drawer-backdrop');
    var drawerBody = document.getElementById('lc-drawer-body');
    var drawerCode = document.getElementById('lc-drawer-code');
    var drawerBadges = document.getElementById('lc-drawer-badges');
    var drawerCloseBtn = document.getElementById('lc-drawer-close');
    var drawerOpenPage = document.getElementById('lc-drawer-open-page');
    var drawerOpener = null;
    // Hunt 30 C-r10: nomor urut permintaan drawer — respons
    // laporan lama yang tiba belakangan tidak menimpa isi drawer
    // laporan yang dibuka sesudahnya; menutup drawer juga
    // membatalkan permintaan yang masih terbang.
    var urutanDrawer = 0;

    function closeDetailDrawer() {
        urutanDrawer += 1;
        if (!drawer) { return; }
        drawer.classList.remove('open');
        drawer.setAttribute('aria-hidden', 'true');
        if (drawerBackdrop) {
            drawerBackdrop.classList.remove('open');
            drawerBackdrop.setAttribute('aria-hidden', 'true');
        }
        body.classList.remove('lc-drawer-open');
        if (drawerOpener && drawerOpener.focus) { drawerOpener.focus(); }
        drawerOpener = null;
    }

    function openDetailDrawer(url, opener) {
        if (!drawer) { window.location.href = url; return; }
        var urutan = ++urutanDrawer;
        drawerOpener = opener || null;
        drawerCode.textContent = 'Memuat…';
        drawerBadges.innerHTML = '';
        drawerBody.innerHTML = '<p class="lc-drawer-loading" role="status">Memuat detail laporan…</p>';
        if (drawerOpenPage) { drawerOpenPage.href = url; }
        drawer.classList.add('open');
        drawer.setAttribute('aria-hidden', 'false');
        if (drawerBackdrop) {
            drawerBackdrop.classList.add('open');
            drawerBackdrop.setAttribute('aria-hidden', 'false');
        }
        body.classList.add('lc-drawer-open');
        if (drawerCloseBtn) { drawerCloseBtn.focus(); }

        fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (resp) {
                if (urutan !== urutanDrawer) { return null; } // respons basi
                if (!resp.ok) { throw new Error('HTTP ' + resp.status); }
                return resp.text();
            })
            .then(function (html) {
                if (html === null || urutan !== urutanDrawer) { return; } // respons basi
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var detail = doc.querySelector('.lc-detail-grid');
                if (!detail) { throw new Error('detail tidak ditemukan'); }
                var top = doc.querySelector('.lc-detail-grid .lc-report-top');
                if (top) {
                    var codeEl = top.querySelector('.track-code');
                    if (codeEl) { drawerCode.textContent = codeEl.textContent.trim(); }
                    var badges = top.cloneNode(true);
                    var badgeCode = badges.querySelector('.track-code');
                    if (badgeCode) { badgeCode.remove(); }
                    drawerBadges.innerHTML = '';
                    while (badges.firstChild) { drawerBadges.appendChild(badges.firstChild); }
                }
                drawerBody.innerHTML = '';
                drawerBody.appendChild(document.importNode(detail, true));
            })
            .catch(function () {
                if (urutan !== urutanDrawer) { return; } // respons basi: jangan navigasi
                window.location.href = url;
            });
    }

    if (drawer) {
        document.addEventListener('click', function (event) {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return; }
            var link = event.target.closest ? event.target.closest('.lc-report-card a[href*="/admin/laporan/"]') : null;
            if (!link) { return; }
            if (drawer.contains(link)) { return; }
            event.preventDefault();
            openDetailDrawer(link.getAttribute('href'), link);
        });

        if (drawerBackdrop) {
            drawerBackdrop.addEventListener('click', closeDetailDrawer);
        }
        if (drawerCloseBtn) {
            drawerCloseBtn.addEventListener('click', closeDetailDrawer);
        }
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { closeDetailDrawer(); }
        });
    }

    /* -- Dropdown kustom filter Laporan Masuk (dasbor) + kirim otomatis.
       Menggantikan <select> native: highlight biru bawaan browser TIDAK
       bisa diubah andal dengan CSS, jadi opsi terpilih di sini berlatar
       GELAP (#1f3d2b, teks putih — lihat 13-admin.css). Memilih opsi
       langsung mengirim form (tombol Filter sudah dihapus); kotak cari
       terkirim saat Enter atau 800 mdtk sesudah berhenti mengetik.
       Keyboard: panah naik/turun pindah opsi, Enter/Space memilih,
       Escape menutup. Nilai tetap terkirim lewat <input type="hidden">. -- */
    (function initCustomDropdowns() {
        var dropdowns = Array.prototype.slice.call(document.querySelectorAll('[data-lc-dd]'));
        if (!dropdowns.length) { return; }

        function submitForm(form) {
            if (!form) { return; }
            if (typeof form.requestSubmit === 'function') { form.requestSubmit(); }
            else { form.submit(); }
        }

        dropdowns.forEach(function (dd) {
            var btn = dd.querySelector('.lc-dd-btn');
            var list = dd.querySelector('.lc-dd-list');
            var hidden = dd.querySelector('input[type="hidden"]');
            var label = dd.querySelector('.lc-dd-label');
            if (!btn || !list || !hidden) { return; }
            var options = Array.prototype.slice.call(list.querySelectorAll('[role="option"]'));
            var form = dd.closest('form');

            function selectedOption() {
                return list.querySelector('[aria-selected="true"]') || options[0];
            }

            function open(focusSelected) {
                dropdowns.forEach(function (other) {
                    if (other !== dd) { close(other); }
                });
                list.hidden = false;
                dd.setAttribute('data-open', 'true');
                btn.setAttribute('aria-expanded', 'true');
                if (focusSelected) { focusOption(selectedOption()); }
            }

            function close(other) {
                var target = other || dd;
                var targetList = target.querySelector('.lc-dd-list');
                var targetBtn = target.querySelector('.lc-dd-btn');
                if (targetList) { targetList.hidden = true; }
                target.removeAttribute('data-open');
                if (targetBtn) { targetBtn.setAttribute('aria-expanded', 'false'); }
            }

            function isOpen() { return !list.hidden; }

            function focusOption(opt) {
                if (!opt) { return; }
                options.forEach(function (o) { o.classList.remove('lc-dd-focus'); });
                opt.classList.add('lc-dd-focus');
                opt.focus();
            }

            function choose(opt) {
                if (!opt) { return; }
                options.forEach(function (o) { o.setAttribute('aria-selected', o === opt ? 'true' : 'false'); });
                hidden.value = opt.getAttribute('data-value') || '';
                if (label) { label.textContent = opt.textContent.trim(); }
                close();
                btn.focus();
                /* Kirim otomatis HANYA bila form bertanda data-autosubmit
                   (filter dasbor/laporan). Form manual seperti filter
                   Riwayat Audit (ZIP #65) TIDAK dikirim di sini —
                   memilih opsi hanya mengisi hidden input, pengiriman
                   tetap lewat tombol Terapkan Filter supaya pengguna
                   bisa menggabungkan Aksi + Admin + Tanggal dulu. */
                if (form && form.hasAttribute('data-autosubmit')) { submitForm(form); }
            }

            btn.addEventListener('click', function () {
                if (isOpen()) { close(); } else { open(false); }
            });

            btn.addEventListener('keydown', function (event) {
                if (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    open(true);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    open(true);
                }
            });

            options.forEach(function (opt) {
                opt.addEventListener('click', function () { choose(opt); });
                opt.addEventListener('focus', function () {
                    options.forEach(function (o) { o.classList.remove('lc-dd-focus'); });
                    opt.classList.add('lc-dd-focus');
                });
                opt.addEventListener('blur', function () { opt.classList.remove('lc-dd-focus'); });
            });

            list.addEventListener('keydown', function (event) {
                var idx = options.indexOf(document.activeElement);
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    focusOption(options[Math.min(options.length - 1, idx + 1)]);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    focusOption(options[Math.max(0, idx - 1)]);
                } else if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    choose(document.activeElement);
                } else if (event.key === 'Escape') {
                    event.preventDefault();
                    close();
                    btn.focus();
                } else if (event.key === 'Tab') {
                    close();
                }
            });
        });

        document.addEventListener('click', function (event) {
            dropdowns.forEach(function (dd) {
                if (!dd.contains(event.target)) { close(dd); }
            });
            function close(dd) {
                var list = dd.querySelector('.lc-dd-list');
                var btn = dd.querySelector('.lc-dd-btn');
                if (list) { list.hidden = true; }
                dd.removeAttribute('data-open');
                if (btn) { btn.setAttribute('aria-expanded', 'false'); }
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                dropdowns.forEach(function (dd) {
                    var list = dd.querySelector('.lc-dd-list');
                    var btn = dd.querySelector('.lc-dd-btn');
                    if (list && !list.hidden) {
                        list.hidden = true;
                        dd.removeAttribute('data-open');
                        if (btn) { btn.setAttribute('aria-expanded', 'false'); }
                    }
                });
            }
        });

        /* Kotak cari di form [data-autosubmit]: Enter mengirim, mengetik
           mengirim otomatis 800 mdtk sesudah berhenti (debounce). */
        Array.prototype.forEach.call(document.querySelectorAll('form[data-autosubmit]'), function (form) {
            var search = form.querySelector('input[type="search"]');
            if (!search) { return; }
            var timer = null;
            var lastSent = search.value;
            search.addEventListener('input', function () {
                if (timer) { window.clearTimeout(timer); }
                timer = window.setTimeout(function () {
                    if (search.value !== lastSent) {
                        lastSent = search.value;
                        submitForm(form);
                    }
                }, 800);
            });
            search.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    if (timer) { window.clearTimeout(timer); }
                    lastSent = search.value;
                    submitForm(form);
                }
            });
        });
    })();

    /* -- Konfirmasi hapus (data-confirm): pengganti onclick="return
          confirm(...)" yang diblokir CSP (bug A14 — inline handler
          tidak diizinkan tanpa 'unsafe-inline'). Tombol submit dengan
          data-confirm meminta persetujuan dulu; bila dibatalkan,
          submit dicegah. Dipakai tombol Hapus di daftar cerita admin. -- */
    /* ZIP #88: delegasi klik di document (bukan binding per tombol
       saat muat) — tombol data-confirm di dalam drawer detail
       (diimpor fetch sesudah halaman muat, mis. "Hapus Laporan
       Permanen") sebelumnya TIDAK punya handler sama sekali,
       sehingga konfirmasinya tidak pernah muncul. */
    document.addEventListener('click', function (event) {
        var btn = event.target.closest ? event.target.closest('[data-confirm]') : null;
        if (!btn) { return; }
        if (!window.confirm(btn.getAttribute('data-confirm') || 'Lanjutkan?')) {
            event.preventDefault();
        }
    });

    /* -- Cegah kirim ganda aksi admin (H11-05, H12-r12): sesudah form
          aksi admin terkirim, nonaktifkan tombol submit-nya supaya
          klik kedua tidak mengirim request duplikat. Didaftar di
          event submit (BUKAN click), jadi tidak merusak data-confirm:
          bila konfirmasi dibatalkan, submit tidak jalan dan tombol
          tetap aktif; bila validasi browser gagal, submit juga tidak
          jalan. Halaman dimuat ulang sesudah redirect server, jadi
          tombol aktif lagi untuk aksi berikutnya. Mencakup form aksi
          (/admin/laporan/{id}/... dan /admin/cerita/...), form login
          admin (#lcLockForm — admin.js dimuat di halaman login; lapis
          kedua sesudah guard yang sama di admin-login-validate.js),
          dan form pengaturan (/admin/pengaturan/...) — form filter
          GET tidak tersentuh. -- */
    /* ZIP #88: delegasi submit di document (pola sama seperti
       data-confirm di atas) supaya form aksi di dalam drawer detail
       yang diimpor fetch ikut terlindungi dari kirim ganda. */
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches || !form.matches('#lcLockForm, form[action*="/admin/laporan/"], form[action*="/admin/cerita/"], form[action*="/admin/pengaturan/"]')) {
            return;
        }
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
            btn.disabled = true;
        });
    });

    /* -- Tombol mata di layar login (tampilkan/sembunyikan kata sandi).
       Ikon ikut berganti jadi mata-tercoret saat kata sandi terlihat
       (hunt bug #10, 6 Des 2026). -- */
    var eyeOpenSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    var eyeOffSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>';

    var eyeBtn = document.getElementById('lc-lock-eye');
    var passwordInput = document.getElementById('password');
    if (eyeBtn && passwordInput) {
        eyeBtn.addEventListener('click', function () {
            var show = passwordInput.type === 'password';
            passwordInput.type = show ? 'text' : 'password';
            eyeBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
            eyeBtn.setAttribute('aria-label', show ? 'Sembunyikan kata sandi admin' : 'Tampilkan kata sandi admin');
            eyeBtn.innerHTML = show ? eyeOffSvg : eyeOpenSvg;
            passwordInput.focus();
        });
    }

    /* -- Tombol mata generik (.toggle-pw + data-target): Pengaturan +
       hapus permanen (tab Tersembunyi dan panel detail). Delegasi
       klik supaya tombol di drawer detail — yang HTML-nya dimuat
       belakangan lewat fetch — tetap berfungsi (ZIP #93). -- */
    document.addEventListener('click', function (event) {
        var btn = event.target.closest ? event.target.closest('.toggle-pw') : null;
        if (!btn) return;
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

    /* ZIP #134 — kata sandi TIDAK PERNAH terisi otomatis / terlihat terang
       (foto user 11 Des 07:30, Masuk warga). Akar: ZIP #133 mengganti
       autocomplete menjadi "off" di 22 kolom, tapi Chrome/Edge/Safari/
       Firefox SENGAJA mengabaikan autocomplete="off" pada kolom
       kredensial, jadi kata sandi tersimpan tetap terisi otomatis.
       Nilai yang terlihat terang = type input sempat jadi "text"
       (tombol mata) lalu dipulihkan begitu saja oleh bfcache saat
       kembali lewat riwayat. Perbaikan berlapis (sama seperti
       auth-panel.js di halaman warga): markup autocomplete=
       "new-password" (satu-satunya nilai yang browser patuhi untuk
       TIDAK mengisi kredensial tersimpan) + di sini kunci tiap kolom
       kata sandi — type="password", nilai dikosongkan, readonly
       sampai fokus (browser tidak mengisi otomatis kolom readonly),
       tombol mata dikembalikan tertutup; diulang saat pageshow
       (bfcache). Penegasan user 11 Des 07:38: ketik MANUAL saja —
       tapi prompt "Simpan kata sandi?" Chrome tetap boleh muncul dan
       pengguna yang pencet. Itu tetap jalan: readonly lepas saat
       fokus (sebelum mengetik), nilai ketikan + submit normal membuat
       Chrome menawarkan simpan. */
    function kunciSatuKolomKataSandi(input) {
        if (!input || input.tagName !== 'INPUT') return;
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
    }

    function kunciKolomKataSandi() {
        // Pilih juga [data-lc-kunci]: kolom yang sempat dibuka matanya
        // (type="text") TIDAK lagi cocok dengan input[type="password"]
        // — tanpa selektor ini, kembalinya lewat bfcache tidak terkunci.
        document.querySelectorAll('input[type="password"], input[data-lc-kunci="1"]').forEach(kunciSatuKolomKataSandi);
        document.querySelectorAll('.toggle-pw').forEach(function (btn) {
            btn.setAttribute('aria-pressed', 'false');
            var pwLabel = (btn.getAttribute('aria-label') || 'kata sandi').replace(/^(Tampilkan|Sembunyikan)\s+/, '');
            btn.setAttribute('aria-label', 'Tampilkan ' + pwLabel);
            btn.innerHTML = eyeOpenSvg;
        });
        if (eyeBtn && passwordInput) {
            eyeBtn.setAttribute('aria-pressed', 'false');
            eyeBtn.setAttribute('aria-label', 'Tampilkan kata sandi admin');
            eyeBtn.innerHTML = eyeOpenSvg;
        }
    }

    kunciKolomKataSandi();

    // Kembali lewat riwayat browser (bfcache): kunci lagi — bfcache
    // memulihkan type="text" + nilai apa adanya bila tombol mata
    // sempat dibuka sebelum pindah halaman.
    window.addEventListener('pageshow', kunciKolomKataSandi);

    // Panel detail (drawer) dimuat belakangan lewat fetch: kunci kolom
    // kata sandi yang BARU ditambahkan — HANYA yang baru (jangan
    // panggil kunciKolomKataSandi() di sini: itu mengosongkan SEMUA
    // kolom, termasuk yang sedang diketik admin).
    if (window.MutationObserver && document.body) {
        new MutationObserver(function (catatan) {
            catatan.forEach(function (c) {
                c.addedNodes.forEach(function (node) {
                    if (!node.querySelectorAll) return;
                    if (node.tagName === 'INPUT' && node.type === 'password') kunciSatuKolomKataSandi(node);
                    node.querySelectorAll('input[type="password"]').forEach(kunciSatuKolomKataSandi);
                });
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    /* -- Tombol X pengosong kolom teks Pengaturan (ZIP #93):
       .clear-input + data-clear-target, tanpa handler inline
       (CSP). X hanya tampil saat kolom ada isinya. -- */
    function syncClearButton(input) {
        if (!input || !input.id) return;
        var btn = document.querySelector('[data-clear-target="' + input.id + '"]');
        if (btn) btn.hidden = input.value === '';
    }
    document.querySelectorAll('.clear-input').forEach(function (btn) {
        syncClearButton(document.getElementById(btn.dataset.clearTarget));
    });
    document.addEventListener('input', function (event) {
        if (event.target && event.target.id) syncClearButton(event.target);
    });
    document.addEventListener('click', function (event) {
        var btn = event.target.closest ? event.target.closest('.clear-input') : null;
        if (!btn) return;
        var input = document.getElementById(btn.dataset.clearTarget);
        if (!input) return;
        input.value = '';
        syncClearButton(input);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.focus();
    });
})();

/* -- ZIP #68 (Item 1): notifikasi laporan baru (polling 30 detik, tanpa
      websocket / layanan berbayar). ZIP #96: hitungan + daftar
      'terbaru' dari endpoint memakai definisi ANTREAN menunggu
      tindakan admin (baru_masuk + diperiksa_ai + menunggu_admin)
      — laporan yang sudah diproses Agen AI ke menunggu_admin
      sebelum polling berikutnya tetap terdeteksi sebagai id baru,
      jadi toast/bunyi tidak lagi hilang ditelan proses AI.
      H16-r29: pemicu toast/bunyi
      BUKAN lagi angka (baseline = data-count badge saat muat) —
      angka bersih saling meniadakan antar-tab: tab A memproses
      laporan (hitungan turun) lalu laporan baru masuk, dan tab B
      dengan baseline basi tidak berbunyi karena hitungan bersihnya
      tidak naik. Kini yang dibandingkan adalah DAFTAR 'terbaru'
      (maks. 3 public_id terbaru dari endpoint polling): laporan
      BARU = public_id yang belum pernah terlihat tab ini.
      Memproses laporan hanya menghapus id dari daftar — id baru
      tetap terdeteksi, di tab mana pun, berapa pun laporan yang
      diproses bersamaan. Daftar id yang sudah terlihat disimpan
      di localStorage per akun bersama stempelnya ('lc-notif-seen:<id admin>', Hunt 27 A-r05):
      tab yang baru dibuka mengadopsi daftar tab lain bila
      stempelnya segar (< 10 menit — tab hidup menulis ulang
      tiap polling), supaya tidak toast untuk laporan yang masuk
      sebelum tab ini dibuka; bila stempel basi/tidak ada, polling
      pertama tab ini diam-diam (initsialisasi, tanpa toast).
      Jumlah di toast = jumlah id baru (atau kenaikan hitungan bila
      lebih besar — 'terbaru' hanya membawa 3 teratas, jadi bila 4+
      laporan masuk sekaligus, hitungan yang jujur). Badge + chip
      tetap diperbarui dari angka tiap polling. Bila endpoint tidak
      membawa 'terbaru' (respons lama), fallback ke perbandingan
      angka seperti sebelumnya. -- */
(function () {
    var toast = document.getElementById('lc-notif-toast');
    if (!toast) { return; }

    var badge = document.getElementById('lc-nav-badge');
    var chip = document.getElementById('lc-baru-chip');
    var toastText = document.getElementById('lc-notif-toast-text');
    var closeBtn = document.getElementById('lc-notif-toast-close');
    var pollUrl = toast.getAttribute('data-poll-url');
    var linkEl = toast.querySelector('.lc-notif-toast-link');
    /* H20-M10: href toast = daftar antrean (?antrean=1, persis
       badge) — chip memakai URL yang sama lewat listUrl. */
    var listUrl = linkEl ? linkEl.getAttribute('href') : '/admin/laporan?antrean=1';

    if (!pollUrl) { return; }

    var lastCount = badge ? parseInt(badge.getAttribute('data-count') || '0', 10) || 0 : 0;

    /* -- H16-r29: id laporan antrean yang sudah terlihat tab ini
         (dari daftar 'terbaru' tiap polling). Disimpan di
         localStorage bersama stempel tulisnya supaya antar-tab
         berbagi baseline yang sama; stempel segar (< 10 menit)
         berarti ada tab hidup yang memeliharanya. -- */
    /* Hunt 27 A-r05: kunci PER AKUN admin ('lc-notif-seen:<id>') —
       baseline akun lain tidak menekan toast akun ini. Kunci lama
       tanpa id dan kunci akun lain dibuang saat halaman dimuat
       (sesi cookie satu profil browser = satu akun), dan semua
       kunci dibuang saat logout (handler form keluar di atas),
       jadi public_id antrean tidak tertinggal di browser bersama. */
    var sidebarEl = document.getElementById('lc-sidebar');
    var notifAdminId = toast.getAttribute('data-admin-id')
        || (sidebarEl ? sidebarEl.getAttribute('data-admin-id') : '')
        || '';
    var SEEN_KEY = 'lc-notif-seen:' + notifAdminId;
    try {
        Object.keys(window.localStorage)
            .filter(function (k) { return k.indexOf('lc-notif-seen') === 0 && k !== SEEN_KEY; })
            .forEach(function (k) { window.localStorage.removeItem(k); });
    } catch (e) { /* abaikan */ }
    var SEEN_SEGAR_MS = 10 * 60 * 1000;
    var SEEN_MAKS = 1000;
    var seenIds = {};
    var punyaBaseline = false;
    var pollPertama = true;
    /* Hunt 26 B-r2: antrean_ids server maks. 1.000 id terbaru +
       penanda 'antrean_ids_terpotong'. Selama terpotong, himpunan
       terlihat tidak lengkap — laporan lama yang masuk jendela
       1.000 saat antrean menyusut bukan pendatang. Deteksi
       pendatang (toast + bunyi) ditekan selama respons ini ATAU
       respons sebelumnya terpotong; badge + chip tetap diperbarui.
       Flag ikut tersimpan bersama seen supaya tab baru yang
       mengadopsi baseline tab lain ikut menekannya. */
    var antreanTerpotongSebelumnya = false;

    function bacaSeenTersimpan() {
        try {
            var mentah = window.localStorage.getItem(SEEN_KEY);
            if (!mentah) { return null; }
            var data = JSON.parse(mentah);
            if (!data || !Array.isArray(data.ids) || typeof data.at !== 'number') { return null; }
            if (Date.now() - data.at > SEEN_SEGAR_MS) { return null; }
            if (data.at - Date.now() > 60000) { return null; } // stempel masa depan
            antreanTerpotongSebelumnya = data.terpotong === true;
            return data.ids;
        } catch (e) { return null; }
    }

    function simpanSeen() {
        try {
            var ids = Object.keys(seenIds).slice(0, SEEN_MAKS);
            window.localStorage.setItem(SEEN_KEY, JSON.stringify({ ids: ids, at: Date.now(), terpotong: antreanTerpotongSebelumnya }));
        } catch (e) { /* abaikan */ }
    }

    (function initSeen() {
        var tersimpan = bacaSeenTersimpan();
        if (!tersimpan) { return; }
        tersimpan.forEach(function (id) { seenIds[id] = true; });
        punyaBaseline = true;
    })();

    /* -- ZIP #79: suara notifikasi (WebAudio API — AudioContext +
         oscillator, tanpa file audio / CDN / dependensi baru). Bunyi
         HANYA bila ada laporan BARU (id belum pernah terlihat —
         tempat yang sama dengan showToast() di bawah), bukan tiap
         polling, bukan bila turun/sama. Logika "hanya bila baru" ini
         TIDAK bisa dites di phpunit (tidak ada browser di sini),
         seperti halnya JS polling ZIP #68; yang dikunci tes adalah
         sisi server + markup tombol toggle-nya. -- */
    var soundToggle = document.getElementById('lc-notif-sound-toggle');
    var soundLabel = document.getElementById('lc-notif-sound-label');
    var soundStored = null;
    // Hunt 29 C-r4: kegagalan localStorage tidak ditelan — label
    // tidak boleh mengklaim Nyala/Bisu tersimpan bila pilihan
    // hilang saat muat ulang (pola saklar kurangi-gerakan).
    // Hunt 30 C-r05: gagal BACA awal dibedakan dari gagal SIMPAN
    // — belum ada pilihan yang dibuat, jadi label tidak boleh
    // mengklaim "gagal menyimpan"; pilihan tersimpan (mungkin
    // Bisu) hanya tidak terbaca dan sesi ini memakai Nyala.
    var soundSimpanGagal = false;
    var soundBacaGagal = false;
    try { soundStored = window.localStorage.getItem('lc-notif-sound'); } catch (e) { soundBacaGagal = true; }
    var soundOn = soundStored !== '0';

    function syncSoundToggle() {
        if (!soundToggle) { return; }
        soundToggle.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
        /* H20-M7: label jujur — bunyi pertama sebelum interaksi
           pengguna bisa dilewati kebijakan autoplay browser. */
        var catatanGagal = soundSimpanGagal
            ? ' — gagal menyimpan di browser ini, pilihan ini hilang saat halaman dimuat ulang'
            : (soundBacaGagal
                ? ' — pilihan tersimpan tidak terbaca di browser ini, memakai Nyala untuk sesi ini'
                : '');
        soundToggle.setAttribute('aria-label', 'Suara notifikasi: ' + (soundOn ? 'Nyala (bunyi sesudah interaksi pertama di halaman)' : 'Bisu') + catatanGagal);
        if (soundLabel) { soundLabel.textContent = 'Suara notifikasi: ' + (soundOn ? 'Nyala (bunyi sesudah interaksi pertama)' : 'Bisu') + catatanGagal; }
    }
    syncSoundToggle();
    if (soundToggle) {
        soundToggle.addEventListener('click', function () {
            soundOn = !soundOn;
            try {
                window.localStorage.setItem('lc-notif-sound', soundOn ? '1' : '0');
                soundSimpanGagal = false;
                soundBacaGagal = false;
            } catch (e) { soundSimpanGagal = true; soundBacaGagal = false; }
            syncSoundToggle();
        });
    }

    /* Autoplay browser: AudioContext hanya boleh berbunyi sesudah
       interaksi pengguna. Dibuat/dilanjutkan pada interaksi pertama
       (listener sekali pakai); bila count naik SEBELUM interaksi
       pertama, toast tetap tampil tapi suara dilewati untuk kenaikan
       itu — bunyi TIDAK diantrekan. Sesudah interaksi pertama,
       kenaikan berikutnya berbunyi normal. */
    var audioCtx = null;
    function siapkanAudio() {
        try {
            if (!audioCtx) { audioCtx = new (window.AudioContext || window.webkitAudioContext)(); }
            if (audioCtx.state === 'suspended') { audioCtx.resume(); }
        } catch (e) { /* abaikan: tanpa AudioContext, tanpa bunyi */ }
    }
    document.addEventListener('pointerdown', siapkanAudio, { once: true });
    document.addEventListener('keydown', siapkanAudio, { once: true });

    /* Ding dua-nada singkat: 880 Hz lalu 1174 Hz, masing-masing
       ~0,15 detik. */
    function bunyikanNotifikasi() {
        if (!soundOn || !audioCtx || audioCtx.state !== 'running') { return; }
        try {
            var sekarang = audioCtx.currentTime;
            [880, 1174].forEach(function (frekuensi, i) {
                var osc = audioCtx.createOscillator();
                var gain = audioCtx.createGain();
                osc.type = 'sine';
                osc.frequency.value = frekuensi;
                var mulai = sekarang + i * 0.16;
                gain.gain.setValueAtTime(0.0001, mulai);
                gain.gain.exponentialRampToValueAtTime(0.25, mulai + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, mulai + 0.15);
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(mulai);
                osc.stop(mulai + 0.16);
            });
        } catch (e) { /* abaikan */ }
    }

    function setBadge(count) {
        if (!badge) { return; }
        badge.setAttribute('data-count', String(count));
        if (count > 0) {
            badge.setAttribute('aria-label', count + ' laporan menunggu pemeriksaan');
        } else {
            badge.removeAttribute('aria-label');
        }
        badge.textContent = String(count);
        badge.hidden = count <= 0;
    }

    function setChip(count) {
        if (!chip) { return; }
        if (count > 0) {
            chip.innerHTML = '<p><strong>' + count + ' laporan menunggu pemeriksaan</strong> — <a href="' + listUrl + '">Lihat antrean</a></p>';
        } else {
            chip.innerHTML = '<p>Tidak ada laporan yang menunggu pemeriksaan.</p>';
        }
    }

    /* Hunt 27 C-r01/B-r5/A-r06: toast menyebut PENDATANG + TOTAL
       antrean (selaras badge/chip), bukan pendatang dengan kalimat
       total. Id pendatang yang memicu toast diingat supaya polling
       berikutnya bisa memperbarui angka turun / menyembunyikan
       toast begitu pendatang itu keluar antrean — toast tidak basi.
       Jalur fallback angka (tanpa daftar id) mengingat jumlahnya. */
    var toastPendatangIds = null;
    var toastPendatangJumlah = 0;
    var toastKeadaanGagal = false;
    var toastGagalJenis = null;
    var toastGagalDitutupJenis = null;
    var bolehAntrean = toast.getAttribute('data-boleh-antrean') !== '0';
    var sesiBerganti = false;
    var loginUrl = toast.getAttribute('data-login-url') || '/admin/login';

    function tulisToastAntrean(baru, total, perkiraan) {
        if (!toastText) { return; }
        /* H20-M7: label netral — yang masuk antrean bisa laporan
           lama yang dikembalikan/ditampilkan lagi, bukan selalu
           laporan yang baru masuk.
           Hunt 29 C-r2/B-r13: saat daftar id terpotong, jumlah
           pendatang hanya perkiraan terakhir terdeteksi (sebagian
           bisa sudah keluar antrean) — tidak diklaim pasti. */
        toastText.textContent = perkiraan
            ? 'Terakhir terdeteksi sekitar ' + baru + ' laporan masuk antrean pemeriksaan — total '
                + total + ' laporan menunggu pemeriksaan (antrean sangat panjang, jadi jumlah pendatang ini perkiraan).'
            : 'Ada ' + baru + ' laporan masuk antrean pemeriksaan — total '
                + total + ' laporan menunggu pemeriksaan.';
        if (linkEl) {
            linkEl.textContent = 'Lihat';
            linkEl.setAttribute('href', listUrl);
        }
        toastKeadaanGagal = false;
        toast.hidden = false;
    }

    function showToast(baru, total, pendatangIds) {
        toastPendatangIds = Array.isArray(pendatangIds) ? pendatangIds.slice() : null;
        toastPendatangJumlah = baru;
        tulisToastAntrean(baru, total);
    }

    function hideToast() {
        toast.hidden = true;
        toastPendatangIds = null;
        toastPendatangJumlah = 0;
        toastKeadaanGagal = false;
        toastGagalJenis = null;
    }

    /* Polling berikutnya tanpa pendatang baru: sesuaikan toast yang
       sedang tampil dengan antrean sekarang (turun/hilang), jangan
       biarkan angka lama. */
    function segarkanToast(count, idsAntrean, terpotong) {
        if (toast.hidden || toastKeadaanGagal) { return; }
        if (count === 0) { hideToast(); return; }
        if (terpotong) {
            // Daftar id terpotong 1.000: pendatang bisa terdorong
            // keluar jendela atau sudah diproses admin lain — jangan
            // sembunyikan toast berdasar id, tetapi jumlah tampil
            // dibatasi min(jumlah, total) dan ditulis sebagai
            // perkiraan terakhir terdeteksi, bukan kepastian.
            // Hunt 30 C-r06: cap HANYA nilai tampil — jumlah
            // terdeteksi tidak ditimpa permanen, jadi total yang
            // turun sesaat lalu naik lagi tidak mengunci angka
            // "terakhir terdeteksi" di sisa cap.
            if (toastPendatangJumlah > 0) {
                tulisToastAntrean(Math.min(toastPendatangJumlah, count), count, true);
            }
            return;
        }
        if (toastPendatangIds !== null && Array.isArray(idsAntrean)) {
            var masih = toastPendatangIds.filter(function (id) { return idsAntrean.indexOf(id) !== -1; });
            if (masih.length === 0) { hideToast(); return; }
            toastPendatangIds = masih;
            toastPendatangJumlah = masih.length;
            tulisToastAntrean(masih.length, count);
        } else if (toastPendatangJumlah > 0) {
            // Sama seperti cabang terpotong (Hunt 30 C-r06): cap
            // hanya angka tampil, jumlah terdeteksi utuh.
            tulisToastAntrean(Math.min(toastPendatangJumlah, count), count);
        }
    }

    /* Hunt 27 A-r06: polling gagal / sesi kedaluwarsa TIDAK diam —
       badge/chip/toast lama tidak boleh tampil seolah masih segar.
       Angka lama dibekukan sebagai "terakhir diketahui" di teks
       toast; sesi berakhir diberi tautan masuk ulang. */
    function tampilkanKeadaanGagal(jenis) {
        if (!toastText || !bolehAntrean) { return; }
        if (typeof jenis === 'boolean') { jenis = jenis ? 'sesi' : 'gagal'; }
        // Toast gagal yang sudah ditutup tidak membuka lagi tiap
        // polling untuk keadaan yang sama (Hunt 28 B-r03).
        if (toastGagalDitutupJenis === jenis) { toastKeadaanGagal = true; toastGagalJenis = jenis; return; }
        toastKeadaanGagal = true;
        toastGagalJenis = jenis;
        toastPendatangIds = null;
        toastPendatangJumlah = 0;
        if (jenis === 'akses') {
            toastText.textContent = 'Akses antrean Anda berubah (peran/akun mungkin diubah) — angka antrean di halaman ini mungkin sudah tidak berlaku. Muat ulang halaman; bila tetap tidak bisa, hubungi Admin Utama.';
            if (linkEl) {
                linkEl.textContent = 'Muat ulang';
                linkEl.setAttribute('href', window.location.href);
            }
        } else if (jenis === 'sesi') {
            toastText.textContent = 'Sesi Anda berakhir — angka antrean di halaman ini mungkin sudah tidak berlaku. Masuk ulang untuk melanjutkan.';
            if (linkEl) {
                linkEl.textContent = 'Masuk ulang';
                linkEl.setAttribute('href', loginUrl);
            }
        } else {
            toastText.textContent = 'Gagal memeriksa antrean laporan — angka antrean di halaman ini adalah data terakhir yang berhasil dimuat dan mungkin sudah berubah. Pemeriksaan dicoba lagi otomatis.';
            if (linkEl) {
                linkEl.textContent = 'Lihat';
                linkEl.setAttribute('href', listUrl);
            }
        }
        toast.hidden = false;
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            if (toastKeadaanGagal) { toastGagalDitutupJenis = toastGagalJenis; }
            hideToast();
        });
    }
    if (linkEl) { linkEl.addEventListener('click', hideToast); }

    /* Hunt 27 B-r6: penjaga tumpang tindih — hanya satu fetch
       polling dalam penerbangan; tick yang datang saat fetch
       sebelumnya belum selesai dilewati. Nomor urut juga menjaga
       respons yang tiba terbalik (mis. dari tab/fetch yang lolos)
       tidak memundurkan seenIds/badge dan membunyikan ulang
       laporan yang sama. */
    var pollBerjalan = false;
    var pollUrutanKirim = 0;
    var pollUrutanDiterapkan = 0;

    function poll() {
        if (document.hidden || pollBerjalan || !bolehAntrean || sesiBerganti) { return; }
        pollBerjalan = true;
        var urutan = ++pollUrutanKirim;
        var kontrolAbort = ('AbortController' in window) ? new AbortController() : null;
        var timerAbort = kontrolAbort ? setTimeout(function () { kontrolAbort.abort(); }, 15000) : null;
        fetch(pollUrl, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: kontrolAbort ? kontrolAbort.signal : undefined
        })
            .then(function (response) {
                if (urutan <= pollUrutanDiterapkan) { return null; }
                /* Hunt 27 A-r06: non-OK tidak lagi diam. 401/403/419 =
                   sesi berakhir/dicabut/CSRF kedaluwarsa; status lain =
                   gagal memeriksa. Keduanya ditampilkan jujur. */
                if (!response.ok) {
                    pollUrutanDiterapkan = urutan;
                    tampilkanKeadaanGagal(response.status === 403 ? 'akses'
                        : ((response.status === 401 || response.status === 419) ? 'sesi' : 'gagal'));
                    return null;
                }
                return response.json();
            })
            .then(function (data) {
                if (urutan <= pollUrutanDiterapkan) { return; }
                if (!data || typeof data.antrean !== 'number') {
                    // Respons 200 bentuk tak dikenal = keadaan gagal,
                    // bukan diam dengan badge basi.
                    if (data !== null) {
                        pollUrutanDiterapkan = urutan;
                        tampilkanKeadaanGagal('gagal');
                    }
                    return;
                }
                pollUrutanDiterapkan = urutan;
                toastGagalDitutupJenis = null;
                if (data.admin_id != null && String(data.admin_id) !== String(notifAdminId)) {
                    // Tab basi: sesi berganti akun — berhenti menulis
                    // baseline akun lama.
                    sesiBerganti = true;
                    tampilkanKeadaanGagal('akses');
                    return;
                }
                if (data.boleh_antrean === false) {
                    // Hunt 29 C-r1/B-r13: peran antrean dicabut di
                    // tengah sesi — badge dinolkan (tersembunyi) dan
                    // chip disembunyikan, lalu pesan akses berubah
                    // ditampilkan SEKALI (pola 403) sebelum polling
                    // berhenti; angka lama tidak dibiarkan tampil
                    // seolah masih berlaku. Pesan ditampilkan sebelum
                    // bolehAntrean dimatikan (penjaga di
                    // tampilkanKeadaanGagal).
                    setBadge(0);
                    if (chip) { chip.hidden = true; }
                    lastCount = 0;
                    tampilkanKeadaanGagal('akses');
                    bolehAntrean = false;
                    return;
                }
                var count = data.antrean;
                var terbaru = Array.isArray(data.terbaru) ? data.terbaru : null;
                var terpotong = data.antrean_ids_terpotong === true;
                var tekanDeteksi = terpotong || antreanTerpotongSebelumnya;

                if (terbaru !== null) {
                    /* -- H16-r29 + H20-M7: bandingkan DAFTAR antrean
                         PENUH ('antrean_ids' dari server), bukan
                         hanya 3 teratas. Pendatang = id antrean
                         sekarang yang tidak ada di himpunan polling
                         sebelumnya. Laporan lama ke-4 yang naik ke
                         3 teratas BUKAN pendatang (sudah ada di
                         himpunan penuh) — tidak bunyi palsu. Id yang
                         keluar antrean DILUPAKAN (himpunan diganti
                         isi antrean sekarang), jadi laporan yang
                         dikembalikan/ditampilkan lagi terdeteksi
                         pendatang dan berbunyi lagi. Polling
                         pertama tab tanpa baseline tersimpan =
                         inisialisasi diam-diam. Respons lama tanpa
                         'antrean_ids' jatuh ke daftar 'terbaru'. -- */
                    var idsAntrean = Array.isArray(data.antrean_ids)
                        ? data.antrean_ids.filter(function (id) { return typeof id === 'string' && id !== ''; })
                        : terbaru.map(function (item) { return item && item.public_id; })
                            .filter(function (id) { return typeof id === 'string' && id !== ''; });
                    var pendatang = idsAntrean.filter(function (id) { return !seenIds[id]; });

                    setBadge(count);
                    setChip(count);
                    if (pendatang.length > 0 && !tekanDeteksi && (punyaBaseline || !pollPertama)) {
                        showToast(pendatang.length, count, pendatang);
                        bunyikanNotifikasi();
                    } else if (count === 0) {
                        hideToast();
                    } else if (toastKeadaanGagal) {
                        /* Polling pulih sesudah gagal: keadaan gagal
                           tidak lagi benar — sembunyikan, jangan
                           mengklaim angka lama. */
                        hideToast();
                    } else {
                        segarkanToast(count, idsAntrean, terpotong);
                    }

                    /* Himpunan terlihat = isi antrean SEKARANG
                       (id yang keluar antrean dilupakan) — tetap
                       diperbarui walau deteksi ditekan. */
                    seenIds = {};
                    idsAntrean.slice(0, SEEN_MAKS).forEach(function (id) { seenIds[id] = true; });
                    antreanTerpotongSebelumnya = terpotong;
                    simpanSeen();
                    punyaBaseline = true;
                    pollPertama = false;
                    lastCount = count;
                    return;
                }

                /* Fallback (respons tanpa 'terbaru'): perbandingan
                   angka seperti sebelum H16-r29. */
                if (count > lastCount) {
                    var baru = count - lastCount;
                    lastCount = count;
                    setBadge(count);
                    setChip(count);
                    if (!tekanDeteksi) {
                        showToast(baru, count, null);
                        bunyikanNotifikasi();
                    } else if (toastKeadaanGagal) {
                        hideToast();
                    } else {
                        segarkanToast(count, null, terpotong);
                    }
                } else {
                    var berubah = count !== lastCount;
                    lastCount = count;
                    setBadge(count);
                    setChip(count);
                    if (count === 0) {
                        hideToast();
                    } else if (toastKeadaanGagal) {
                        hideToast();
                    } else if (berubah) {
                        segarkanToast(count, null, terpotong);
                    }
                }
                antreanTerpotongSebelumnya = terpotong;
                pollPertama = false;
                punyaBaseline = true;
            })
            .catch(function () {
                /* Hunt 27 A-r06: gagal fetch (jaringan/server mati)
                   ditampilkan jujur, bukan diam dengan angka lama. */
                if (urutan > pollUrutanDiterapkan) {
                    pollUrutanDiterapkan = urutan;
                    tampilkanKeadaanGagal('gagal');
                }
            })
            .finally(function () {
                if (timerAbort) { clearTimeout(timerAbort); }
                pollBerjalan = false;
            });
    }

    window.setInterval(poll, 30000);

    /* -- ZIP #124: real-time Node.js (SSE) di ATAS polling.
       Polling 30 detik di atas TIDAK diubah dan tetap jalan sebagai
       cadangan. Bila Node hidup, kabar perubahan (laporan baru /
       status berubah / langkah agen) memicu poll() SEKETIKA, jadi
       badge/chip/toast berubah tanpa menunggu 30 detik dan tanpa
       refresh. Bila Node mati / tiket gagal / fitur mati, tidak ada
       yang berubah: polling saja seperti sebelumnya.
       Tiket diminta ke Laravel (sesi admin + peran divalidasi di
       sana); token rahasia Node tidak pernah sampai ke browser. -- */
    var tiketUrl = toast.getAttribute('data-realtime-tiket-url');
    if (tiketUrl && bolehAntrean && 'EventSource' in window) {
        var sumberRealtime = null;
        var timerPollRealtime = null;
        var percobaanRealtime = 0;

        function jadwalkanSambungUlang() {
            // Makin lama gagal, makin jarang mencoba (15 dtk -> maks
            // 2 menit); polling tetap menutup celahnya.
            percobaanRealtime += 1;
            var jeda = Math.min(15000 * percobaanRealtime, 120000);
            window.setTimeout(sambungRealtime, jeda);
        }

        function sambungRealtime() {
            if (sesiBerganti || !bolehAntrean) { return; }
            fetch(tiketUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                if (!data || data.aktif !== true || typeof data.url !== 'string') {
                    // Fitur mati di server: berhenti mencoba, polling saja.
                    return;
                }
                sumberRealtime = new EventSource(data.url);
                sumberRealtime.onopen = function () { percobaanRealtime = 0; };
                sumberRealtime.onmessage = function () {
                    // Gabungkan kabar beruntun (mis. langkah agen
                    // berurutan) jadi satu poll.
                    if (timerPollRealtime) { window.clearTimeout(timerPollRealtime); }
                    timerPollRealtime = window.setTimeout(poll, 300);
                };
                sumberRealtime.onerror = function () {
                    // Node mati / tiket kedaluwarsa: tutup, ambil tiket
                    // baru nanti. Polling 30 detik tetap jalan.
                    if (sumberRealtime) { sumberRealtime.close(); sumberRealtime = null; }
                    jadwalkanSambungUlang();
                };
            }).catch(function () {
                jadwalkanSambungUlang();
            });
        }

        sambungRealtime();
    }
})();
