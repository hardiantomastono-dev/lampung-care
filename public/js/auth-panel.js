/* Halaman Masuk/Daftar/Kode warga (ZIP #106) — halaman tersendiri
   gaya Masuk Admin (.lc-lock). Isi file ini: validasi submit
   sendiri untuk form .lc-lock-form (form memakai novalidate,
   tooltip bawaan browser tidak muncul), tombol mata kata sandi
   (.toggle-pw + data-target), dan hitung mundur kedaluwarsa kode
   ([data-kode-kedaluwarsa]). Submit form-nya POST sungguhan.
   Pola validasi sama dengan admin-login-validate.js: field salah
   ditandai .is-invalid + pesan .field-error di bawah field +
   goyang kartu; pesan server (@error) tidak diduplikasi. */
(function () {
    'use strict';

    var eyeOpenSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
    var eyeOffSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>';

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

    /* ZIP #134 — kata sandi TIDAK PERNAH terisi otomatis / terlihat terang.
       Akar (foto user 11 Des 07:30): ZIP #133 mengganti autocomplete
       menjadi "off" di 22 kolom, tapi Chrome/Edge/Safari/Firefox SENGAJA
       mengabaikan autocomplete="off" pada kolom kredensial, jadi kata
       sandi tersimpan tetap terisi otomatis. Nilai yang terlihat terang
       = type input sempat jadi "text" (tombol mata) lalu dipulihkan
       begitu saja oleh bfcache saat kembali lewat riwayat — tanpa ada
       yang mengembalikannya ke "password". Perbaikan berlapis:
       1) markup: autocomplete="new-password" — satu-satunya nilai yang
          browser patuhi untuk TIDAK mengisi kredensial tersimpan;
       2) di sini: kunci tiap kolom kata sandi — type="password", nilai
          dikosongkan, readonly sampai fokus (browser tidak mengisi
          otomatis kolom readonly), tombol mata dikembalikan tertutup;
          diulang saat pageshow (bfcache) supaya kembali lewat riwayat
          pun tetap terkunci dan kosong.
       Penegasan user 11 Des 07:38: ketik MANUAL saja — tapi prompt
       "Simpan kata sandi?" Chrome tetap boleh muncul dan pengguna yang
       pencet. Itu tetap jalan: readonly lepas saat fokus (sebelum
       mengetik), nilai ketikan + submit normal membuat Chrome
       menawarkan simpan; tidak ada yang menekan prompt itu. */
    function kunciKolomKataSandi() {
        // Pilih juga [data-lc-kunci]: kolom yang sempat dibuka matanya
        // (type="text") TIDAK lagi cocok dengan input[type="password"]
        // — tanpa selektor ini, kembalinya lewat bfcache tidak terkunci.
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

    kunciKolomKataSandi();

    // Hunt 27 C-r07: hitung mundur batas berlaku kode — selisih jam
    // perangkat dikoreksi memakai waktu server saat halaman dibuat
    // (data-server-now); teksnya perkiraan batas waktu, bukan janji
    // kode masih bisa dipakai (kode terpakai/hangus tetap ditolak).
    document.querySelectorAll('[data-kode-kedaluwarsa]').forEach(function (el) {
        var target = parseInt(el.getAttribute('data-kode-kedaluwarsa'), 10) * 1000;
        if (!target) return;
        // Hunt 30 S1: penanda cabang daftar/kirim-ulang tamu dipasang
        // di semua cabang (anti-enumerasi), jadi redaksinya
        // kondisional — tidak mengklaim kode baru pasti terkirim,
        // dan kode lama yang masih berlaku disebut tetap bisa
        // dipakai (batasnya bisa lebih cepat dari hitungan ini).
        // Hunt 31 C-r04: sesudah cap lewat, JANGAN ajak mencoba
        // kode lama — kode lama apa pun kedaluwarsanya lebih dulu
        // dari cap ini; cukup "bila kode ditolak, minta kode baru".
        // Ini satu-satunya implementasi hitung mundur (salinan
        // app.js dihapus).
        var kondisional = el.getAttribute('data-kode-kondisional') === '1';
        var serverNow = parseInt(el.getAttribute('data-server-now'), 10) * 1000;
        var selisihJam = serverNow ? (serverNow - Date.now()) : 0;
        function tick() {
            // Hunt 29 C-r9: margin keamanan 2 detik HANYA untuk
            // angka tampil; keadaan "sudah lewat" ditentukan
            // target asli — kode yang masih berlaku ±2 detik
            // tidak dinyatakan lewat.
            var sisaAsliMs = target - (Date.now() + selisihJam);
            if (sisaAsliMs <= 0) {
                el.textContent = kondisional
                    ? 'Perkiraan batas waktu kode baru (bila terkirim) sudah lewat — bila kode ditolak, minta kode baru.'
                    : 'Perkiraan batas waktu kode sudah lewat — bila kode ditolak, minta kode baru.';
                return;
            }
            var sisa = Math.max(0, Math.round(sisaAsliMs / 1000) - 2);
            var m = Math.floor(sisa / 60), d = sisa % 60;
            var angka = m + ':' + (d < 10 ? '0' : '') + d;
            el.textContent = kondisional
                ? 'Bila kode baru terkirim, perkiraan sisa batas waktunya: ' + angka
                    + '. Bila pengiriman tertunda, kode lama yang masih berlaku tetap bisa dipakai dan batasnya bisa lebih cepat dari hitungan ini.'
                : 'Perkiraan sisa batas waktu kode: ' + angka
                    + ' (perkiraan; kode yang sudah dipakai atau hangus tetap tidak bisa dipakai).';
            setTimeout(tick, 1000);
        }
        tick();
    });

    function pesan(field) {
        var v = field.validity;
        if (v.valueMissing) return 'Wajib diisi.';
        if (v.tooShort) return 'Minimal ' + field.minLength + ' karakter.';
        if (v.tooLong) return 'Maksimal ' + field.maxLength + ' karakter.';
        if (v.patternMismatch || v.typeMismatch) return 'Format tidak sesuai.';
        return field.validationMessage || 'Tidak valid.';
    }

    function slot(field) {
        return field.closest('.lc-lock-field') || field.closest('.captcha-field') || field;
    }

    function pesanMilik(field) {
        var wrap = slot(field);
        var next = wrap.nextElementSibling;
        if (next && next.classList && next.classList.contains('field-error')) return next;
        return wrap.querySelector('.field-error');
    }

    function tandai(field) {
        var wrap = slot(field);
        wrap.classList.remove('is-invalid');
        void wrap.offsetWidth;
        wrap.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        var msg = pesanMilik(field);
        if (!msg) {
            msg = document.createElement('span');
            msg.className = 'field-error';
            msg.setAttribute('data-client-error', '1');
            wrap.parentNode.insertBefore(msg, wrap.nextSibling);
        }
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

    document.querySelectorAll('form.lc-lock-form').forEach(function (form) {
        var card = form.closest('.lc-lock-card');
        form.addEventListener('submit', function (event) {
            // Cegah kirim ganda: klik ganda bisa mengirim POST kedua
            // yang gagal captcha sekali pakai.
            if (form.dataset.dikirim === '1') {
                event.preventDefault();
                return;
            }
            var firstBad = null;
            form.querySelectorAll('input').forEach(function (field) {
                if (field.disabled || field.type === 'hidden') return;
                if (!field.checkValidity()) {
                    tandai(field);
                    if (!firstBad) firstBad = field;
                }
            });
            if (firstBad) {
                event.preventDefault();
                if (card) {
                    card.classList.remove('lc-shake');
                    void card.offsetWidth;
                    card.classList.add('lc-shake');
                }
                firstBad.focus();
                return;
            }
            form.dataset.dikirim = '1';
            form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                btn.disabled = true;
            });
        });

        form.querySelectorAll('input').forEach(function (field) {
            field.addEventListener('input', function () { bersihkan(field); });
            field.addEventListener('change', function () { bersihkan(field); });
        });
    });

    // Kembali lewat riwayat browser (bfcache): buka lagi kunci
    // kirim-ganda supaya form tetap bisa dikirim.
    window.addEventListener('pageshow', function () {
        // ZIP #134: kembalikan juga kunci kata sandi — bfcache
        // memulihkan type="text" + nilai apa adanya bila tombol mata
        // sempat dibuka sebelum pindah halaman.
        kunciKolomKataSandi();
        document.querySelectorAll('form.lc-lock-form').forEach(function (form) {
            delete form.dataset.dikirim;
            form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
                btn.disabled = false;
            });
        });
    });
})();
