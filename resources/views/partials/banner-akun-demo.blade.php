{{-- Hunt 23 S7: peringatan akun demo bersama (juri) di dalam
     aplikasi, bukan hanya README — laporan dari akun ini tampil di
     Riwayat Saya akun demo yang sama untuk pemegang berikutnya. --}}
@if ((auth('web')->user()?->is_demo ?? false) || (auth('admin')->user()?->is_demo ?? false))
    <p class="flash flash-demo" role="alert"><strong>Akun demo:</strong> jangan pakai nomor WhatsApp pribadi. Laporan berlabel DATA DEMO, dibersihkan sesudah penjurian.</p>
@endif
