{{-- Detail Cerita Lampung Care (2026-12-06): foto cerita di beranda
     hanya <img> polos tanpa tautan — kartu kini mengarah ke sini.
     Mengikuti bahasa visual halaman detail laporan (.pg, breadcrumb,
     .detail-photo, .btn): foto besar, judul, penulis + tanggal, isi
     lengkap per paragraf, tombol kembali. Hanya cerita terbit yang
     sampai ke sini (StoryController::show 404 untuk draf). --}}
@extends('layouts.app')

@section('title', $story->title . ' — Cerita Lampung Care — Lampung Care')

@section('content')
    <div class="v on pg" id="v-cerita-detail">
        @include('partials.back-button', ['fallback' => route('home'), 'label' => 'Kembali ke Beranda'])
        <p class="breadcrumb"><a href="{{ route('home') }}">Beranda</a> <span aria-hidden="true">/</span> {{ $story->title }}</p>
        <h2>{{ $story->title }}</h2>
        <p class="lead story-meta">
            @if ($story->author_name)
                <span>{{ $story->author_name }}</span> &middot;
            @endif
            <span>{{ $story->published_at?->translatedFormat('d F Y') }}</span>
            @if ($story->is_demo)
                <span class="badge-demo">DATA DEMO</span>
            @endif
        </p>

{{-- Hunt 29 C-r11: foto cerita hilang di penyimpanan tidak
             ditampilkan sebagai gambar rusak ber-alt mengklaim ada
             foto — cek berkas lewat Story::hasRealPhoto()
             (disk privat 'foto' + public lama); placeholder/kosong/
             spasi = tidak ada. --}}
        @php
            // Hunt 30 B-r09/C-r04: satu definisi — Story::hasRealPhoto()
            // fail-open saat storage tak terbaca, bukan fail-closed yang
            // menuduh berkas hilang/rusak karena gangguan storage.
            // Hunt 31 C-r06: keadaan ketiga — storage tak
            // terbaca ('tidak_diketahui') img DISEMBUNYIKAN,
            // bukan gambar rusak ber-alt mengklaim ada foto.
            $fotoCeritaAda = $story->keadaanFoto() === 'ada';
        @endphp
        @if ($fotoCeritaAda)
            <figure class="detail-photo">
                <img src="{{ $story->fotoUrl() }}" alt="Foto cerita {{ $story->title }}" fetchpriority="high" decoding="async" width="1200" height="675">
            </figure>
        @endif

        <article class="detail-block">
            <div class="story-text story-text--dropcap">
                @foreach (preg_split('/\R\R+/', trim($story->body)) as $paragraf)
                    <p>{{ $paragraf }}</p>
                @endforeach
            </div>
        </article>

        <p class="story-back-links">
            <a class="btn y" href="{{ route('home') }}">&larr; Kembali ke Beranda</a>
        </p>
    </div>
@endsection
