/* Lupa Kata Sandi — pesan inline CAPTCHA (hunt putaran 8 #28).
   Form halaman ini gaya .lc-lock (ZIP #128). Satu yang kurang:
   pesan .field-error captcha —
   input captcha TIDAK terbungkus <label> (partial captcha memakai
   <label for> terpisah), jadi captcha kosong hanya ditandai border
   merah tanpa pesan. Skrip ini hanya melengkapi pesan itu, di dalam
   .captcha-field; field lain tidak disentuh supaya tidak ada pesan
   ganda dengan app.js. */
(function () {
    'use strict';

    var captchaInput = document.getElementById('captchaAnswer');
    if (!captchaInput) return;
    var box = captchaInput.closest('.captcha-field');
    if (!box) return;

    function pesan(input) {
        var v = input.validity;
        if (v.valueMissing) return 'Wajib diisi.';
        if (v.patternMismatch || v.typeMismatch) return 'Format tidak sesuai.';
        return input.validationMessage || 'Tidak valid.';
    }

    function pastikanPesan() {
        // Pakai .field-error yang sudah ada (mis. dari @error server)
        // supaya tidak pernah ada dua pesan di bawah captcha.
        var msg = box.querySelector('.field-error');
        if (!msg) {
            msg = document.createElement('span');
            msg.className = 'field-error';
            msg.setAttribute('data-client-error', '1');
            box.appendChild(msg);
        }
        msg.textContent = pesan(captchaInput);
        return msg;
    }

    function bersihkanPesan() {
        var msg = box.querySelector('.field-error[data-client-error]');
        if (msg) msg.remove();
    }

    document.querySelectorAll('form.lc-lock-form').forEach(function (form) {
        form.addEventListener('submit', function () {
            // app.js sudah mencegah submit bila ada field tidak valid;
            // di sini hanya pastikan pesan captcha tampil bila captcha
            // yang kosong/salah format.
            if (!captchaInput.checkValidity()) pastikanPesan();
        });
    });

    captchaInput.addEventListener('input', function () {
        if (captchaInput.checkValidity()) bersihkanPesan();
    });
})();
