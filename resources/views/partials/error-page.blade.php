{{-- Kerangka halaman error (404/419/429/500): judul + pesan ramah Bahasa
     Indonesia + tombol kembali ke beranda dan tombol tambahan opsional.
     $heading, $message: teks tampil. $buttons: daftar tombol tambahan,
     tiap item ['route' => nama route, 'label' => teks, 'class' => class].
     Baris pertama tanpa indent (indent 4 spasi datang dari baris @include
     pemanggil); baris lain mengikuti indent aslinya.
     @foreach/@endforeach SENGAJA di kolom 0: indent baris direktif ikut
     tercetak SEBELUM isi loop, jadi bila direktif berindent maka indent
     tombol jadi ganda (16+16 spasi). Di kolom 0, tombol tercetak dengan
     indent 16 spasi persis seperti sebelum partial ini ada. --}}
<div class="container">
        <div class="page-head">
            <h1>{{ $heading }}</h1>
            <p>{{ $message }}</p>
        </div>
        <section class="section">
            <p>
                <a class="btn btn-primary" href="{{ route('home') }}">{{ $berandaLabel ?? ((auth('web')->check() || auth('admin')->check()) ? 'Kembali ke Beranda' : 'Kembali ke Beranda (wajib masuk)') }}</a>
@foreach ($buttons as $button)
                <a class="{{ $button['class'] }}" href="{{ route($button['route']) }}">{{ $button['label'] }}</a>
@endforeach
            </p>
        </section>
    </div>
