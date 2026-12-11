@extends('layouts.admin')

@section('title', ($story->exists ? 'Ubah Cerita' : 'Buat Cerita') . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p><a class="btn btn-secondary js-back" href="{{ route('admin.stories.index') }}">← Kembali ke Cerita</a></p>
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> <a href="{{ route('admin.stories.index') }}">Cerita Lampung Care</a> <span aria-hidden="true">/</span> {{ $story->exists ? 'Ubah' : 'Buat' }}</p>
            <h1>{{ $story->exists ? 'Ubah Cerita' : 'Buat Cerita Baru' }}</h1>
        </div>

        <section class="section">
            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form class="form-card" method="POST" action="{{ $story->exists ? route('admin.stories.update', ['story' => $story->id]) : route('admin.stories.store') }}" enctype="multipart/form-data">
                @csrf
                @if ($story->exists)
                    @method('PUT')
                    {{-- H19-r11: token versi isi — edit basi ditolak,
                         tidak menimpa edit admin lain diam-diam. --}}
                    <input type="hidden" name="versi_cerita" value="{{ \App\Http\Controllers\AdminController::versiCerita($story) }}">
                @endif

                <div class="form-field">
                    <label for="title">Judul cerita</label>
                    <input type="text" id="title" name="title" value="{{ old('title', $story->title) }}" required minlength="5" maxlength="200">
                </div>

                <div class="form-field">
                    <label for="author_name">Penulis (opsional)</label>
                    <input type="text" id="author_name" name="author_name" value="{{ old('author_name', $story->author_name) }}" maxlength="100" placeholder="Mis. Warga Way Bungur">
                </div>

                <div class="form-field">
                    <label for="body">Isi cerita</label>
                    <textarea id="body" name="body" rows="12" required minlength="50" maxlength="20000">{{ old('body', $story->body) }}</textarea>
                    <p class="hint">Pisahkan paragraf dengan satu baris kosong. Minimal 50 karakter.</p>
                </div>

                <div class="form-field">
                    <label for="photo">Foto cerita (opsional, JPG/PNG/WebP, maks 5 MB)</label>
                    {{-- Hunt 29 C-r11: pratinjau hanya bila berkas benar-benar
                         ada (Story::hasRealPhoto, disk privat + public
                         lama); tercatat tapi hilang = catatan jujur,
                         bukan gambar rusak. Placeholder/kosong/spasi
                         bukan foto hilang. --}}
                    @php
                        // Hunt 31 C-r06/B-r09: tiga keadaan foto cerita
                        // dari satu definisi Story::keadaanFoto()
                        // (normalisasi sama dengan migrasi/route).
                        $fotoCeritaTercatat = $story->photoPathTercatat();
                        $keadaanFotoCerita = $story->keadaanFoto();
                        // Hunt 32 A-r01: path tercatat di luar
                        // stories/ tidak ditampilkan/dituduh hilang.
                        $pathFotoCeritaAman = \App\Services\PhotoStorage::pathFotoAmanUntuk(is_string($story->photo_path) ? $story->photo_path : null, 'stories');
                    @endphp
                    @if ($keadaanFotoCerita === 'ada')
                        <img src="{{ $story->fotoUrl() }}" alt="Foto cerita saat ini" class="admin-photo-preview" loading="lazy" decoding="async" width="800" height="600">
                    @elseif ($fotoCeritaTercatat && ! $pathFotoCeritaAman)
                        <p class="hint" role="note">Path foto tercatat berada di luar folder foto cerita sehingga tidak ditampilkan — unggah foto pengganti di bawah bila perlu.</p>
                    @elseif ($keadaanFotoCerita === 'tidak_diketahui' && $fotoCeritaTercatat)
                        <p class="hint" role="note">Keadaan foto cerita sedang tidak dapat dipastikan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti berkas foto hilang. Muat ulang halaman ini sesudah gangguan berlalu sebelum mengunggah foto pengganti.</p>
                    @elseif ($fotoCeritaTercatat)
                        <p class="hint" role="note">Foto cerita tercatat tetapi berkas tidak ditemukan di penyimpanan — berkas foto cerita ini hilang/rusak, bukan cerita tanpa foto. Unggah foto pengganti di bawah bila perlu.</p>
                    @endif
                    <input type="file" id="photo" name="photo" accept=".jpg,.jpeg,.png,.webp">
                    <p class="hint">Foto dibersihkan seperti upload publik: di-encode ulang, metadata EXIF (termasuk GPS) dihapus.</p>
                </div>

                <div class="form-field form-field--check">
                    <input type="checkbox" id="published" name="published" value="1" @checked(old('published', $story->published_at !== null && $story->published_at->lte(now())))>
                    <label for="published">Terbitkan sekarang (bila tidak dicentang, cerita tersimpan sebagai draf)</label>
                    @if ($story->published_at !== null && $story->published_at->gt(now()))
                        <p class="hint">Tanggal terbit tersimpan di masa depan ({{ $story->published_at->translatedFormat('d M Y H:i') }}) — cerita ini BELUM terbit dan tidak tampil di halaman publik. Centang "Terbitkan sekarang" lalu simpan untuk menerbitkannya sekarang.</p>
                    @endif
                </div>

                <button class="btn btn-primary" type="submit">{{ $story->exists ? 'Simpan Perubahan' : 'Buat Cerita' }}</button>
                <a class="btn btn-secondary" href="{{ route('admin.stories.index') }}">Kembali</a>
            </form>
        </section>
    </div>
@endsection
