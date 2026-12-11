// Tombol Ganti Soal captcha: minta soal baru, tukar gambarnya.
(function () {
    'use strict';
    document.querySelectorAll('[data-captcha-ganti]').forEach(function (btn) {
        if (btn.dataset.siap) { return; }
        btn.dataset.siap = '1';
        btn.addEventListener('click', function () {
            var form = btn.closest('form');
            var token = form ? form.querySelector('input[name="_token"]') : null;
            fetch('/captcha/ganti/' + btn.dataset.captchaGanti, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token ? token.value : '', 'Accept': 'application/json' },
            }).then(function (r) { return r.json(); }).then(function (d) {
                var img = btn.closest('.captcha-field').querySelector('.captcha-img');
                if (img && d.gambar) { img.src = d.gambar; }
            }).catch(function () {});
        });
    });
})();
