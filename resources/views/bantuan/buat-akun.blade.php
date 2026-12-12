{{-- Bantuan khusus buat akun (ZIP #138, permintaan user):
     panduan singkat hanya untuk Daftar — langkah daftar,
     kode verifikasi email, captcha, dan kode tidak masuk.
     Gaya sama dengan Bantuan umum: halaman sendiri tanpa
     header/menu website, tombol kembali ke Daftar. --}}
@extends('layouts.app')

@section('title', 'Bantuan Buat Akun — Lampung Care')

{{-- ZIP #129: halaman tersendiri tanpa header/menu website. --}}
@section('tanpa-header', '1')

@section('content')
    <div class="v on pg" id="v-bantuan-buat-akun">
        @include('partials.back-button', ['fallback' => route('auth.register'), 'label' => 'Kembali ke Daftar'])
        <section class="faqsec" id="cara-buat-akun">
            <h2 class="sec">Cara Buat Akun</h2>
            <p class="lead2">Buat akun sekali, lalu masuk dengan kode yang dikirim ke email setiap kali masuk.</p>
            <div class="faq-card">
                <ol class="howlist">
                    <li>Buka halaman <b>Daftar</b>, isi <b>nama lengkap</b>, <b>email</b>, dan <b>nomor WhatsApp</b> (08, 62, atau +62).</li>
                    <li>Buat <b>kata sandi minimal 12 karakter</b>: huruf besar, huruf kecil, angka, dan simbol — lalu ketik ulang kata sandi yang sama.</li>
                    <li>Jawab <b>hitungan di gambar</b> (tambah atau kurang). Bila gambar sulit dibaca, tekan <b>Ganti Soal</b>. Lalu tekan <b>Daftar</b>.</li>
                    <li>Buka email Anda: masukkan <b>kode 6 digit</b> di halaman <b>Verifikasi Email</b>. Kode berlaku <b>10 menit</b> dan hangus sesudah <b>5 kali salah</b>.</li>
                    <li>Sesudah terverifikasi, buka <b>Masuk</b>: isi email, kata sandi, dan hitungan di gambar, lalu masukkan <b>kode masuk</b> yang dikirim ke email Anda.</li>
                </ol>
            </div>
            <div class="faq-grid">
                <div class="faq-card">
                    <h4>Kode tidak masuk?</h4>
                    <p class="faq-p">Cek folder <b>Spam</b> atau <b>Promosi</b> di email Anda. Periksa ejaan email — bila salah ketik saat daftar, <b>daftar ulang dengan email yang benar</b>. Bila masih belum sampai, tunggu 1 menit lalu tekan <b>Kirim Ulang Kode Verifikasi</b> di halaman Verifikasi Email.</p>
                </div>
                <div class="faq-card">
                    <h4>Akun belum terverifikasi?</h4>
                    <p class="faq-p">Anda <b>belum bisa masuk</b> sebelum email terverifikasi. Minta kode baru di halaman <b>Verifikasi Email</b>, lalu masukkan kode yang terbaru.</p>
                </div>
            </div>
            <p class="faq-p">Sudah punya akun? <a href="{{ route('auth.login') }}"><b>Masuk</b></a> — atau baca <a href="{{ route('bantuan.index') }}"><b>Bantuan umum</b></a> untuk cara melapor dan melacak laporan.</p>
        </section>
    </div>
@endsection
