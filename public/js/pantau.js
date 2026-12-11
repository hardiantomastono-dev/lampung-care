/* Pantau Lampung: interaksi grafik batang (klik / Enter pada batang
   menampilkan detail bulan itu di bawah grafik, tanpa library apa pun).
   Dipindah dari <script> inline di pantau/index.blade.php. */
(function () {
    // Interaksi grafik: klik / Enter pada batang menampilkan detail
    // bulan itu di bawah grafik (tanpa library apa pun).
    var detail = document.getElementById('chart-detail');
    if (!detail) {
        return;
    }
    document.querySelectorAll('.chart-bar').forEach(function (bar) {
        function tampilkan() {
            document.querySelectorAll('.chart-bar').forEach(function (b) {
                b.classList.remove('chart-bar--active');
            });
            bar.classList.add('chart-bar--active');
            detail.textContent = 'Bulan ' + bar.getAttribute('data-label') + ': ' + bar.getAttribute('data-jumlah') + ' laporan masuk.';
        }
        bar.addEventListener('click', tampilkan);
        bar.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                tampilkan();
            }
        });
    });
})();
