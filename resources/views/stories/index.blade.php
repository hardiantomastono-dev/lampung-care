{{-- Daftar Cerita Sukses (S-04): SEMUA cerita yang sudah diterbitkan,
     terbaru dulu, 12 per halaman. Kartu memakai markup + kelas yang
     SAMA dengan seksi "Cerita Sukses" beranda (.suk-grid/.suk/.suk-ph/
     .suk-in/.suk-res) supaya tampilannya konsisten; foto opsional
     (tanpa foto, kartu memakai satu kolom penuh .suk--nophoto seperti
     di beranda). Hanya cerita terbit yang sampai ke sini
     (StoryController::index memakai scope published()); draf dan
     jadwal masa depan tidak pernah tampil. --}}
@extends('layouts.app')

@section('title', 'Cerita Lampung Care — Lampung Care')

@section('content')
    <div class="v on pg" id="v-cerita">
        @include('partials.back-button', ['fallback' => route('home'), 'label' => 'Kembali ke Beranda'])
        <p class="breadcrumb"><a href="{{ route('home') }}">Beranda</a> <span aria-hidden="true">/</span> Cerita Lampung Care</p>
        <h1>Cerita Lampung Care</h1>
        <p class="lead">Kisah dan catatan yang ditulis atau dikurasi tim Lampung Care tentang infrastruktur di sekitar warga.</p>

        @if ($stories->isEmpty())
            <p class="empty-state">Belum ada cerita yang diterbitkan.</p>
        @else
            <div class="suk-grid">
                @foreach ($stories as $story)
                    @php
                        $paragrafCerita = preg_split('/\R\R+/', trim($story->body));
                        $ringkasanCerita = $paragrafCerita[0] ?? '';
                        // Hunt 29 C-r11: sembunyikan img bila berkas foto
                        // cerita tidak ada (disk privat + public
                        // lama) — bukan gambar rusak.
                        // Hunt 30 B-r09/C-r04: satu definisi — Story::hasRealPhoto()
                        // fail-open saat storage tak terbaca, bukan fail-closed yang
                        // menuduh berkas hilang/rusak karena gangguan storage.
                        // Hunt 31 C-r06: keadaan ketiga — storage tak
                            // terbaca ('tidak_diketahui') img DISEMBUNYIKAN,
                            // bukan gambar rusak ber-alt mengklaim ada foto.
                            $fotoCeritaAda = $story->keadaanFoto() === 'ada';
                    @endphp
                    <article class="suk{{ $fotoCeritaAda ? '' : ' suk--nophoto' }}">
                        @if ($fotoCeritaAda)
                            <div class="suk-ph">
                                <a href="{{ route('stories.show', $story) }}"><img src="{{ $story->fotoUrl() }}" alt="Foto cerita {{ $story->title }}" loading="lazy" decoding="async" width="800" height="450"></a>
                            </div>
                        @endif
                        <div class="suk-in">
                            <b><a href="{{ route('stories.show', $story) }}">{{ $story->title }}</a></b>
                            @if ($story->is_demo)
                                <span class="badge-demo">DATA DEMO</span>
                            @endif
                            <small>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>
                                {{ $story->author_name ?: 'Lampung Care' }} &middot; {{ $story->published_at?->translatedFormat('d M Y') }}
                            </small>
                            <div class="suk-res">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM8 12l3 3 5-6"/></svg>
                                <span>{{ \Illuminate\Support\Str::limit($ringkasanCerita, 200) }}</span>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>

            {{ $stories->links() }}
        @endif
    </div>
@endsection
