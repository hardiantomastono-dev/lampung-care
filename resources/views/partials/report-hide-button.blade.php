{{-- Tombol X tahap 1 (ZIP #88, X dua tahap seperti tempat sampah):
     menyembunyikan laporan SEMUA status dari daftar admin ke tab
     Tersembunyi. Di tab Tersembunyi, X tahap 2 menghapus permanen
     (wajib kata sandi, lihat admin/reports/index.blade.php).
     Hanya tampil bila belum tersembunyi (R11-19: di tab Tersembunyi
     X sembunyikan tidak tampil — di sana X berarti hapus permanen).
     Dipakai kartu laporan admin: dashboard, /admin/laporan, Laporan
     Hari Ini. POST + @csrf; konfirmasi dulu supaya tidak kepencet.
     Laporan tidak dihapus — tetap tersimpan dan tampilan
     publiknya tidak berubah (H19-M8: yang sudah disetujui tetap
     tampil; yang ditolak/belum disetujui tetap seperti
     sebelumnya — bukan "tampil penuh" untuk semua status). --}}
{{-- ZIP #94: sembunyikan = kemampuan laporan.kelola
     (admin/moderator); petugas/pengamat tidak melihat tombol X. --}}
@if (! $report->is_hidden && auth('admin')->user()?->boleh('laporan.kelola'))
    <form method="POST" action="{{ route('admin.reports.hide', ['report' => $report->id]) }}" class="lc-report-hide">
        @csrf
        {{-- H10-06: JANGAN pakai inline handler di form ini —
             inline handler diblokir CSP. Pola data-confirm ditangani
             admin.js (delegasi klik, ZIP #88 — ikut jalan di drawer). --}}
        {{-- H20-M12: hapus permanen hanya disebut ke peran yang
             memang berhak menghapus permanen. --}}
        <button type="submit" class="lc-report-hide-btn" data-confirm="Sembunyikan laporan ini dari daftar admin? Laporan masuk tab Tersembunyi dan tetap tersimpan — tampilan publiknya tidak berubah (yang sudah disetujui tetap tampil; yang ditolak/belum disetujui tetap seperti sebelumnya). Ini BUKAN hapus permanen.@if (auth('admin')->user()?->boleh('laporan.hapus')) Hapus permanen ada di tab Tersembunyi dan halaman detail laporan.@endif" aria-label="Sembunyikan laporan ini dari daftar admin — tampilan publiknya tidak berubah" title="Sembunyikan dari daftar admin — tampilan publiknya tidak berubah">&times;</button>
    </form>
@endif
