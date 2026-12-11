{{-- PENANDA ZIP #126 — BERANDA: hero, statistik (hitungan asli database),
     peta + laporan terbaru, Generasi Muda. Teks beranda diubah DI SINI;
     angka statistik dihitung HomeController, bukan ketikan. Foto hero:
     public/images/hero-laptop-user.jpg. Peta lengkap: PANDUAN-LENGKAP.md. --}}
{{-- Beranda — dibangun ulang dari preview (v-beranda):
     hero + bar statistik + peta/laporan terbaru + Generasi Muda.
     Angka statistik adalah HITUNGAN ASLI dari database
     (HomeController::statistikNyata(), keputusan user 2026-12-08
     15:20 "dibuat bertambah, karna itu fitur") — bertambah saat
     laporan masuk; laporan demo dikecualikan. Kartu laporan dari
     database.
     Pin peta dari API (JS). --}}
@extends('layouts.app')

@section('title', 'Lampung Care — Suara Masyarakat, Langkah Nyata untuk Perubahan')
@section('meta_description', 'Laporkan jalan rusak, lampu jalan mati, drainase tersumbat, dan permasalahan lingkungan di Lampung Timur lewat Lampung Care, lalu lacak tindak lanjutnya secara terbuka.')
@section('preload')
    <link rel="preload" href="{{ asset('images/hero-laptop-user.jpg') }}" as="image" fetchpriority="high">
@endsection

@section('content')
    @php
        // Fallback bila view dipakai tanpa $stats dari controller:
        // nol semua (jujur) — JANGAN fallback ke angka demo
        // config/demo.php; beranda memakai hitungan asli sejak
        // keputusan user 2026-12-08 15:20.
        $stats = $stats ?? [
            'total' => ['nilai' => 0, 'tren' => null],
            'teridentifikasi' => ['nilai' => 0, 'tren' => null],
            'wilayah' => ['nilai' => 0, 'tren' => null],
            'ditindaklanjuti' => ['nilai' => 0, 'tren' => null],
        ];
        $statusLabels = $statusLabels ?? \App\Models\Report::publicStatusLabels();
        $latestReports = $latestReports ?? collect();
        // Cerita Sukses (preview .sukses): cerita yang sudah diterbitkan,
        // dikirim HomeController sebagai $ceritaSukses. Bila 0, tampil
        // empty state jujur (tanpa cerita karangan).
        $ceritaSukses = $ceritaSukses ?? collect();
    @endphp

    <div class="v on" id="v-beranda">
        <header class="hero">
            <div class="img" role="img" aria-label="Menara Siger, Lampung"></div>
            <div class="tag">Lampung Lebih Baik</div>
            <div class="tx">
                <span class="pill">Peduli Lingkungan, Suarakan Perubahan.</span>
                <h1>SUARA MASYARAKAT, LANGKAH NYATA <em>UNTUK PERUBAHAN.</em></h1>
                <p>Setiap permasalahan di lingkungan kita layak mendapatkan perhatian. Melalui LAMPUNG CARE, mari bersama menyuarakan perubahan demi Lampung yang lebih baik.</p>
                <div class="cta">
                    <a class="btn y" href="{{ route('reports.create') }}">
                        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><use href="#i-mega"/></svg>
                        Lapor Masalah
                        <svg class="ar" viewBox="0 0 24 24" aria-hidden="true"><use href="#i-arrow"/></svg>
                    </a>
                    <a class="btn" href="{{ route('reports.index') }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>
                        Jelajahi Permasalahan
                    </a>
                </div>
            </div>
        </header>

        {{-- Strip darurat (preview .emg-strip): menaut ke halaman Nomor
             Darurat sendiri (/darurat, Tugas 3). Panel nomor sudah
             pindah ke sana — beranda hanya menyisakan strip ini. --}}
        <a class="emg-strip" href="{{ route('darurat.index') }}" aria-label="Buka nomor darurat">
            <span class="emg-ic"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg></span>
            <span class="emg-tx">
                <b>Keadaan darurat?</b>
                <small>Nomor penting — Polisi 110, Damkar 113, Ambulans 119, PLN 123, Darurat 112. Ketuk untuk membuka, lalu ketuk nomornya untuk menelepon langsung.</small>
            </span>
            <span class="emg-go">Lihat Nomor <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-arrow"/></svg></span>
        </a>

        {{-- H17-r13 (keputusan user 2026-12-08 15:20): keempat kartu
             statistik menampilkan HITUNGAN ASLI dari database — tanpa
             pil tren persen mingguan dari data laporan. --}}
        <section class="stats" aria-label="Statistik laporan">
            <div class="st">
                @if ($statsIsDemo ?? false)<span class="badge-demo stats-demo">DATA DEMO</span>@endif
                <span class="ic"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-doc"/></svg></span>
                <div><b>{{ $stats['total']['nilai'] }}</b><small>Total Laporan</small></div>
                @if (!empty($stats['total']['tren']))<i title="Dibanding 7 hari sebelumnya">{{ str_starts_with($stats['total']['tren'], '-') ? '↓' : '↑' }} {{ $stats['total']['tren'] }}</i>@endif
            </div>
            <div class="st">
                @if ($statsIsDemo ?? false)<span class="badge-demo stats-demo">DATA DEMO</span>@endif
                <span class="ic y"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-warn"/></svg></span>
                <div><b>{{ $stats['teridentifikasi']['nilai'] }}</b><small>Permasalahan Aktif</small></div>
                @if (!empty($stats['teridentifikasi']['tren']))<i title="Dibanding 7 hari sebelumnya">{{ str_starts_with($stats['teridentifikasi']['tren'], '-') ? '↓' : '↑' }} {{ $stats['teridentifikasi']['tren'] }}</i>@endif
            </div>
            <div class="st">
                @if ($statsIsDemo ?? false)<span class="badge-demo stats-demo">DATA DEMO</span>@endif
                <span class="ic"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg></span>
                <div><b>{{ $stats['wilayah']['nilai'] }}</b><small>Wilayah Terdampak</small></div>
                @if (!empty($stats['wilayah']['tren']))<i title="Dibanding 7 hari sebelumnya">{{ str_starts_with($stats['wilayah']['tren'], '-') ? '↓' : '↑' }} {{ $stats['wilayah']['tren'] }}</i>@endif
            </div>
            <div class="st">
                @if ($statsIsDemo ?? false)<span class="badge-demo stats-demo">DATA DEMO</span>@endif
                <span class="ic y"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-check"/></svg></span>
                <div><b>{{ $stats['ditindaklanjuti']['nilai'] }}</b><small>Disetujui/Diteruskan</small></div>
                @if (!empty($stats['ditindaklanjuti']['tren']))<i title="Dibanding 7 hari sebelumnya">{{ str_starts_with($stats['ditindaklanjuti']['tren'], '-') ? '↓' : '↑' }} {{ $stats['ditindaklanjuti']['tren'] }}</i>@endif
            </div>
        </section>

        <main class="main">
            {{-- Peta desktop (preview .map.dm): strip satelit + pin ketuk -> kartu laporan di bawah peta. --}}
            <section class="map dm" id="peta">
                <h3>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>
                    Peta Infrastruktur Lampung Timur
                </h3>
                <p class="msub">Fokus wilayah Kabupaten Lampung Timur — ibu kota Sukadana, 24 kecamatan. Garis putus-putus menandai wilayah Lampung Timur (perkiraan); ketuk penanda untuk melihat laporan di tiap wilayah.</p>
                <div class="mf" id="home-chips-dm" role="group" aria-label="Filter kategori peta"><button type="button" class="on" data-f="all">Semua</button>@foreach (($categories ?? collect()) as $kategoriChip)<button type="button" data-f="kat-{{ $kategoriChip->id }}" data-category-name="{{ $kategoriChip->name }}">{{ $kategoriChip->name }}</button>@endforeach</div>
                <p class="mnone" id="home-mnone-dm" hidden>Tidak ada penanda laporan pada kategori ini di peta (hanya laporan berjangkar lokasi yang tampil; data peta dibatasi paling banyak {{ \App\Http\Controllers\MapController::BATAS_PENANDA_PETA }} penanda terbaru).</p>
                <p class="hint" id="home-map-count-dm" hidden></p>
                <div class="mp" id="home-mp">
                    <div class="stage" id="home-stage-dm"></div>
                    <div class="zc">
                        <button class="zi" type="button" aria-label="Perbesar">+</button>
                        <button class="zo" type="button" aria-label="Perkecil">&minus;</button>
                    </div>
                </div>
                @include('partials.map-legend', ['variant' => 'inline'])
                {{-- H16-r30: marker dibatasi 500 terbaru (MapController::markers) —
                     tampilkan penandanya bila batas itu menyentuh; $petaTerbatas
                     diisi controller, guard supaya view lama tetap jalan. --}}
                @if (! empty($petaTerbatas ?? null))
                    <p class="hint">Menampilkan laporan terbaru (dibatasi).</p>
                @endif
                {{-- Kartu laporan di bawah peta (ala preview .pc): terisi
                     saat pin diketuk, tersembunyi sampai ada pin diketuk. --}}
                <div class="map-card" id="home-map-card-dm" hidden></div>
            </section>

            {{-- Peta HP (preview .map.mw.mm): satelit + pin ketuk + zoom. --}}
            <section class="map mw mm">
                <h3>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>
                    Peta Infrastruktur Lampung Timur
                </h3>
                <p class="msub">Fokus wilayah Kabupaten Lampung Timur — ibu kota Sukadana, 24 kecamatan. Garis putus-putus menandai wilayah Lampung Timur (perkiraan); ketuk penanda untuk melihat laporan di tiap wilayah.</p>
                <div class="mf" id="home-chips-mw" role="group" aria-label="Filter kategori peta"><button type="button" class="on" data-f="all">Semua</button>@foreach (($categories ?? collect()) as $kategoriChip)<button type="button" data-f="kat-{{ $kategoriChip->id }}" data-category-name="{{ $kategoriChip->name }}">{{ $kategoriChip->name }}</button>@endforeach</div>
                <p class="mnone" id="home-mnone-mw" hidden>Tidak ada penanda laporan pada kategori ini di peta (hanya laporan berjangkar lokasi yang tampil; data peta dibatasi paling banyak {{ \App\Http\Controllers\MapController::BATAS_PENANDA_PETA }} penanda terbaru).</p>
                <p class="hint" id="home-map-count-mw" hidden></p>
                <div class="mv" id="home-mv">
                    <style nonce="{{ $cspNonce ?? '' }}">.lc-bg-satelit{background-image:url({{ asset('images/peta-satelit.jpg') }})}</style>
                    <div class="stage lc-bg-satelit" id="home-stage"></div>
                    <div class="zc">
                        <button class="zi" type="button" aria-label="Perbesar">+</button>
                        <button class="zo" type="button" aria-label="Perkecil">&minus;</button>
                    </div>
                </div>
                @include('partials.map-legend', ['variant' => 'inline'])
                {{-- H16-r30: lihat catatan di seksi peta desktop di atas. --}}
                @if (! empty($petaTerbatas ?? null))
                    <p class="hint">Menampilkan laporan terbaru (dibatasi).</p>
                @endif
                {{-- Kartu laporan di bawah peta (ala preview .pc): terisi
                     saat pin diketuk, tersembunyi sampai ada pin diketuk. --}}
                <div class="map-card" id="home-map-card-mw" hidden></div>
            </section>

            <section class="rep">
                {{-- Hunt 21 M9: judul menyebut isi sebenarnya —
                     hanya laporan yang sudah disetujui/diteruskan
                     dan fotonya tampil, urut murni terbaru, maks. 3. --}}
                <h3>
                    Laporan Terverifikasi Terbaru
                    <a href="{{ route('reports.index') }}">
                        Lihat Semua
                        <svg class="ar" viewBox="0 0 24 24" aria-hidden="true"><use href="#i-arrow"/></svg>
                    </a>
                </h3>
                <p class="hint">Laporan yang sudah disetujui untuk diteruskan dan fotonya tampil, diurutkan dari yang terbaru.</p>
                @if ($latestReports->isNotEmpty())
                <div class="srch">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                    {{-- Hunt 21 r07: pencarian kata utuh, semedan
                         dengan pencarian server /permasalahan, dan
                         hanya menyaring kartu yang tampil di sini. --}}
                    <input type="search" id="repSearch" maxlength="80" placeholder="Saring laporan di bawah (kata utuh): judul, jenis masalah, atau desa…" aria-label="Saring laporan terverifikasi terbaru">
                </div>
                <p class="nores" id="repNone" hidden>Tidak ada laporan di atas yang cocok dengan kata itu. <a id="repNoneLink" href="{{ route('reports.index') }}">Lihat semua hasil di Daftar Permasalahan</a></p>
                @endif
                @if ($latestReports->isEmpty())
                    <p class="empty">Belum ada laporan terverifikasi berfoto saat ini.</p>
                @else
                    <div class="rg">
                        @foreach ($latestReports as $report)
                            @include('partials.report-card', ['report' => $report, 'statusLabels' => $statusLabels])
                        @endforeach
                    </div>
                @endif
            </section>
        </main>

        {{-- Pengumuman (ZIP #76): HANYA dirender bila ada pengumuman
             aktif — bila tidak ada, beranda tetap seperti biasa tanpa
             bagian kosong. Isi di-escape (nl2br(e())): pengumuman
             ditulis admin tepercaya, tapi HTML mentah dari input
             TIDAK PERNAH dirender. --}}
        @if ($pengumumanAktif->isNotEmpty())
        <section class="pengumuman">
            <h3 class="sec">Pengumuman</h3>
            <p class="lead2">Informasi terbaru dari Lampung Care.</p>
            <div class="pengumuman-list">
                @foreach ($pengumumanAktif as $pengumuman)
                    <article class="pengumuman-item">
                        <b>{{ $pengumuman->title }}</b>
                        <small>{{ $pengumuman->created_at->translatedFormat('d M Y') }}</small>
                        <p>{!! nl2br(e($pengumuman->body)) !!}</p>
                    </article>
                @endforeach
            </div>
        </section>
        @endif

        <section class="sukses">
            <h3 class="sec">Cerita Lampung Care</h3>
            <p class="lead2">Kisah dan catatan yang ditulis atau dikurasi tim Lampung Care tentang infrastruktur di sekitar warga.</p>
            @if ($ceritaSukses->isEmpty())
                <p class="empty-state">Belum ada cerita yang diterbitkan.</p>
            @else
                <div class="suk-grid{{ $ceritaSukses->count() === 1 ? ' suk-grid--single' : '' }}">
                    @foreach ($ceritaSukses as $story)
                        @php
                            $paragrafCerita = preg_split('/\R\R+/', trim($story->body));
                            $ringkasanCerita = $paragrafCerita[0] ?? '';
                            // Hunt 29 C-r11: sembunyikan img bila berkas
                            // foto cerita tidak ada (disk privat +
                            // public lama).
                            // Hunt 30 B-r09/C-r04: satu definisi — Story::hasRealPhoto()
                            // fail-open saat storage tak terbaca, bukan fail-closed yang
                            // menuduh berkas hilang/rusak karena gangguan storage.
                            // Hunt 31 C-r06: keadaan ketiga — storage tak
                            // terbaca ('tidak_diketahui') img DISEMBUNYIKAN,
                            // bukan gambar rusak ber-alt mengklaim ada foto.
                            $fotoCeritaAda = $story->keadaanFoto() === 'ada';
                        @endphp
                        {{-- Foto cerita opsional (hunt putaran 8 #7): kolom
                             .suk-ph HANYA dirender bila ada foto — tanpa foto,
                             kartu memakai satu kolom penuh (.suk--nophoto),
                             bukan kotak kosong besar. --}}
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
            @endif
        </section>

        <section class="gen">
            <svg class="gi" viewBox="0 0 64 56" aria-hidden="true">
                <g fill="#f4b41a"><path d="M32 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1zM12 12l2 4 4 .6-3 3 .8 4-4-2-4 2 .8-4-3-3 4-.6zM52 12l2 4 4 .6-3 3 .8 4-4-2-4 2 .8-4-3-3 4-.6z"/></g>
                <g fill="#1f3d2b"><circle cx="32" cy="34" r="6"/><circle cx="14" cy="38" r="5"/><circle cx="50" cy="38" r="5"/><path d="M20 54c0-9 6-13 12-13s12 4 12 13zM3 54c0-7 5-10 11-10 3 0 5 1 6 2-3 2-5 5-5 8zM61 54c0-7-5-10-11-10-3 0-5 1-6 2 3 2 5 5 5 8z"/></g>
            </svg>
            <div>
                <h2>Generasi Muda<br>Bukan Sekadar Penonton Perubahan.</h2>
                <p>Mari bersama LAMPUNG CARE, wujudkan Lampung yang lebih baik melalui teknologi dan kepedulian kita!</p>
                <a class="dk" href="{{ route('about.index') }}">
                    Pelajari Lebih Lanjut
                    <svg class="ar" viewBox="0 0 24 24" aria-hidden="true"><use href="#i-arrow"/></svg>
                </a>
            </div>
            <div class="steps">
                <div>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="7" cy="14" r="4"/><circle cx="17" cy="14" r="4"/><path d="M10 12h4M7 10V6h3M17 10V6h-3"/></svg>
                    Amati<br>Permasalahan
                </div>
                <div>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                    Dokumentasikan<br>Kondisi
                </div>
                <div>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10v4l12 5V5zM18 9a4 4 0 0 1 0 6"/></svg>
                    Suarakan<br>Solusi
                </div>
            </div>
            <div class="kids" role="img" aria-label="Pelajar Lampung"></div>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/preview-map.js') }}?v={{ filemtime(public_path('js/preview-map.js')) }}" defer></script>
    <script src="{{ asset('js/home-search.js') }}?v={{ filemtime(public_path('js/home-search.js')) }}" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.addEventListener('DOMContentLoaded', function () {
            if (window.LampungCareMap) {
                window.LampungCareMap.initHome({
                    apiUrl: @json(route('api.map.markers')),
                    detailBase: @json(url('/permasalahan')),
                    chipRows: [document.getElementById('home-chips-dm'), document.getElementById('home-chips-mw')],
                    mnoneEls: [document.getElementById('home-mnone-dm'), document.getElementById('home-mnone-mw')],
                    countEls: [document.getElementById('home-map-count-dm'), document.getElementById('home-map-count-mw')],
                    mpEl: document.getElementById('home-mp'),
                    stageDmEl: document.getElementById('home-stage-dm'),
                    stageEl: document.getElementById('home-stage'),
                    mvEl: document.getElementById('home-mv'),
                    cardDmEl: document.getElementById('home-map-card-dm'),
                    cardMwEl: document.getElementById('home-map-card-mw')
                });
            }
        });
    </script>
@endpush
