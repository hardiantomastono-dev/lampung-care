{{-- Halaman sukses TERPISAH sesudah laporan terkirim (ZIP #95,
     permintaan user 8 Des 2026): ucapan berhasil + kode lacak besar
     + Salin Kode + QR + cara memantau, semua di TENGAH (blok 560px,
     konsisten layout ZIP #93). Halaman ini hanya terbuka dari session
     pengirim berumur pendek (ReportController::berhasil) — URL-nya
     tidak memuat kode lacak, jadi tidak bisa ditebak/dibagikan untuk
     melihat kode orang lain. Tombol Lacak Laporan menuju form Lacak
     (bukan /lacak/{kode}) supaya kode rahasia tidak ikut masuk
     riwayat browser/log lewat klik ini; QR tetap mengarah ke
     /lacak/{kode} seperti ZIP #77. --}}
@extends('layouts.app')

@section('title', 'Laporan Berhasil Terkirim — Lampung Care')

@section('content')
    <div class="v on pg" id="v-lapor-berhasil">
        <div class="lapor-berhasil">
            <span class="lapor-berhasil-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M4 12.5l5 5L20 6.5"/></svg>
            </span>
            <h1>Laporan Berhasil Terkirim</h1>
            @if ($isDemo ?? false)
            {{-- Hunt 24 C-S1: jujur sesuai perilaku server — laporan demo
                 tetap dianalisis + menunggu verifikasi admin dan tampil
                 di daftar admin; yang dikecualikan hanya statistik dan
                 badge/antrean pemeriksaan. Pembersihan sesudah penjurian
                 manual oleh pengelola, bukan otomatis. --}}
            <p class="lead">Terima kasih. Laporan contoh (DATA DEMO) Anda sudah diterima — laporan demo tetap dianalisis dan menunggu verifikasi admin seperti laporan biasa, tetapi berlabel DATA DEMO, tidak dihitung di statistik maupun badge antrean pemeriksaan admin, dan dibersihkan sesudah penjurian secara manual oleh pengelola. Simpan kode lacak berikut untuk memantau status laporan Anda.</p>
            @else
            <p class="lead">Terima kasih. Laporan Anda sudah diterima dan akan diperiksa admin. Simpan kode lacak berikut untuk memantau status laporan Anda.</p>
            @endif

            <p class="lapor-berhasil-label">Kode lacak Anda</p>
            <p class="lapor-berhasil-code"><span class="track-code">{{ $trackingCode }}</span></p>
            <p class="lapor-berhasil-copy">
                <button type="button" class="btn track-copy-btn" data-copy="{{ $trackingCode }}" aria-live="polite">Salin Kode</button>
            </p>

            @include('partials.track-qr', ['qrDataUri' => $trackingQr, 'code' => $trackingCode])

            <p class="hint">Cara memantau: laporan ini terikat akun Anda, jadi tampil langsung di <a href="{{ route('riwayat.index') }}">Riwayat Saya</a> akun Anda tanpa perlu memasukkan kode lacak + nomor WhatsApp. Kode lacak di atas tetap simpan — kode itu bisa dipakai membuka status lewat halaman <a href="{{ route('track.index') }}">Lacak</a>, dan Kode QR di atas, bila tampil, juga bisa dipindai untuk membuka halaman Lacak (wajib masuk; bila belum masuk di browser itu, masuk dulu lalu masukkan kode lacak di atas — kode harus diketik ulang).</p>
            <p class="hint"><strong>Penting:</strong> salin atau foto kode ini sekarang. Halaman ini hanya bisa dibuka dari browser ini selama {{ $menitBerlaku }} menit sesudah laporan terkirim — sesudah itu kode lacak tidak bisa ditampilkan lagi dari halaman ini.</p>

            <div class="lapor-berhasil-actions">
                <a class="btn y" href="{{ route('track.index') }}">Lacak Laporan</a>
                <a class="btn" href="{{ route('home') }}">Beranda</a>
            </div>
        </div>
    </div>
@endsection
