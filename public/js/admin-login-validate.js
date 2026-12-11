/* Login Admin — validasi klien saat submit (hunt putaran 8 #28).
   Sebelumnya form hanya mengandalkan validasi server: field kosong
   (termasuk captcha kosong) baru ditolak sesudah reload. Sekarang,
   mengikuti pola validasi Masuk/Daftar (auth-panel.js) + form .fm
   (app.js initStyledValidation): submit dicegah, tiap field yang
   salah ditandai di tempat (.is-invalid + pesan .field-error di
   bawah field + goyang kartu .lc-shake), fokus ke field pertama
   yang salah. Pesan server (@error) tidak pernah diduplikasi —
   bila sudah ada .field-error di slot field itu, dipakai yang itu.
   Form memakai novalidate (di view) supaya tooltip bawaan browser
   tidak muncul duluan. */
(function () {
    'use strict';

    var form = document.getElementById('lcLockForm');
    if (!form) return;
    var card = form.closest('.lc-lock-card');

    function pesan(field) {
        var v = field.validity;
        if (v.valueMissing) return 'Wajib diisi.';
        if (v.tooShort) return 'Minimal ' + field.minLength + ' karakter.';
        if (v.tooLong) return 'Maksimal ' + field.maxLength + ' karakter.';
        if (v.patternMismatch || v.typeMismatch) return 'Format tidak sesuai.';
        return field.validationMessage || 'Tidak valid.';
    }

    // Slot pesan: pembungkus field (.lc-lock-field / .captcha-field);
    // pesan disisipkan sesudah pembungkus supaya tampil di bawah field.
    function slot(field) {
        return field.closest('.lc-lock-field') || field.closest('.captcha-field') || field;
    }

    // Pesan milik field ini SAJA: sesudah pembungkusnya, atau di
    // dalam pembungkus (captcha: @error server ada di dalam
    // .captcha-field). querySelector pada form TIDAK dipakai — bisa
    // mengambil pesan field lain.
    function pesanMilik(field) {
        var wrap = slot(field);
        var next = wrap.nextElementSibling;
        if (next && next.classList && next.classList.contains('field-error')) return next;
        return wrap.querySelector('.field-error');
    }

    function tandai(field) {
        var wrap = slot(field);
        wrap.classList.remove('is-invalid');
        void wrap.offsetWidth; // restart goyang bila aturan CSS memakainya
        wrap.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        var msg = pesanMilik(field);
        if (!msg) {
            msg = document.createElement('span');
            msg.className = 'field-error';
            msg.setAttribute('data-client-error', '1');
            wrap.parentNode.insertBefore(msg, wrap.nextSibling);
        }
        // Bila pesannya dari server (@error), biarkan teks server —
        // lebih spesifik; hanya pesan buatan klien yang diisi di sini.
        if (msg.hasAttribute('data-client-error')) msg.textContent = pesan(field);
    }

    function bersihkan(field) {
        if (!field.checkValidity()) return;
        var wrap = slot(field);
        wrap.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        var next = wrap.nextElementSibling;
        if (next && next.classList && next.classList.contains('field-error') && next.hasAttribute('data-client-error')) next.remove();
        var dalam = wrap.querySelector('.field-error[data-client-error]');
        if (dalam) dalam.remove();
    }

    form.addEventListener('submit', function (event) {
        // R11-15 (hunt putaran 11): cegah kirim ganda — klik ganda bisa
        // mengirim POST kedua yang gagal captcha sekali pakai. Guard
        // ini di sini (bukan app.js initCegahKirimGanda) karena halaman
        // login admin standalone dan TIDAK memuat app.js. Dicek dulu
        // SEBELUM validasi: submit kedua langsung dibatalkan.
        if (form.dataset.dikirim === '1') {
            event.preventDefault();
            return;
        }
        var firstBad = null;
        form.querySelectorAll('input').forEach(function (field) {
            if (field.disabled) return;
            if (!field.checkValidity()) {
                tandai(field);
                if (!firstBad) firstBad = field;
            }
        });
        if (firstBad) {
            event.preventDefault();
            if (card) {
                card.classList.remove('lc-shake');
                void card.offsetWidth; // restart animasi goyang
                card.classList.add('lc-shake');
            }
            firstBad.focus();
            return;
        }
        // Valid: kunci supaya submit kedua (klik/Enter ganda) tertahan.
        form.dataset.dikirim = '1';
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
            btn.disabled = true;
        });
    });

    // Bila pengguna kembali lewat riwayat browser (bfcache), buka
    // lagi kuncinya supaya form tetap bisa dikirim.
    window.addEventListener('pageshow', function () {
        delete form.dataset.dikirim;
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
            btn.disabled = false;
        });
    });

    form.querySelectorAll('input').forEach(function (field) {
        field.addEventListener('input', function () { bersihkan(field); });
        field.addEventListener('change', function () { bersihkan(field); });
    });
})();
