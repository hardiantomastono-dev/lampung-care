// ZIP #131: kolom wajib kosong saat tombol diklik — kolom
// bergetar + ikon merah, bukan popup bawaan browser.
// Dipakai form Tambah Nomor Darurat + Buat Akun Staf.
(function () {
    document.querySelectorAll('#formNomorDarurat, form.lc-validasi-getar').forEach(function (form) {
        function wadah(input) {
            return input.closest('.form-field') || input.closest('label');
        }

        form.addEventListener('submit', function (e) {
            var kosongPertama = null;
            form.querySelectorAll('input[required], select[required]').forEach(function (input) {
                var w = wadah(input);
                if (!w) return;
                if (!input.value.trim()) {
                    w.classList.add('is-invalid');
                    w.classList.remove('lc-goyang');
                    void w.offsetWidth;
                    w.classList.add('lc-goyang');
                    if (!kosongPertama) kosongPertama = input;
                } else {
                    w.classList.remove('is-invalid');
                }
            });
            if (kosongPertama) {
                e.preventDefault();
                kosongPertama.focus();
            }
        });

        form.querySelectorAll('input[required], select[required]').forEach(function (input) {
            input.addEventListener('input', function () {
                var w = wadah(input);
                if (w && input.value.trim()) w.classList.remove('is-invalid');
            });
        });
    });
})();
