{{-- Nomor Darurat — halaman sendiri (Tugas 3). Sebelumnya panel ini
     tinggal di beranda (#darurat-nomor, muncul lewat CSS :target);
     dipindah ke sini supaya tidak ada duplikasi nomor darurat di dua
     tempat. 6 kartu nasional + 7 kartu lokal.
     S-05: nomor BPBD diperbarui ke nomor HP resmi (2 nomor) + kartu
     Satgas Damkar BPBD dan Call Center Kebencanaan Nasional (BNPB);
     RSUD KH Ahmad Hanafiah (RSUD Sukadana): telepon utama/IGD
     (0725) 625326 + narahubung 0822-7978-8250 + pengaduan
     0821-8461-4700 (dari screenshot resmi user 2026-12-07); PDAM
     (0725) 625399 terverifikasi resmi (sama dengan yang tampil). --}}
@extends('layouts.app')

@section('title', 'Nomor Darurat — Lampung Care')

@section('content')
    <div class="v on pg" id="v-darurat">
        {{-- Hunt 22 r18: tamu (kedua guard kosong, pola layout)
             melihat tanda wajib masuk di tombol Beranda/Lapor;
             pengguna yang sudah masuk tidak. --}}
        @php($tamuDarurat = ! auth('web')->check() && ! auth('admin')->check())
        @include('partials.back-button', ['fallback' => route('home'), 'label' => $tamuDarurat ? 'Kembali ke Beranda (wajib masuk)' : 'Kembali ke Beranda'])
        <section class="emg-panel emg-panel--page" aria-label="Nomor darurat">
            <h1>Nomor Darurat</h1>
            <p class="lead">Nomor-nomor penting dalam satu tempat. Ketuk kartu nomornya untuk menelepon langsung dari HP Anda — tanpa perlu mengetik nomornya lagi.</p>
            <div class="emg-grid">
                <a class="emg-card hot" href="tel:112" aria-label="Telepon Darurat Nasional di nomor 112">
                    <span class="emg-num">112</span>
                    <span class="emg-info"><b>Darurat Nasional</b><small>Untuk segala keadaan darurat — satu nomor untuk bantuan kepolisian, medis, dan penyelamatan.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:110" aria-label="Telepon Polisi di nomor 110">
                    <span class="emg-num">110</span>
                    <span class="emg-info"><b>Polisi</b><small>Kejahatan, kecelakaan, atau gangguan keamanan dan ketertiban.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:113" aria-label="Telepon Pemadam Kebakaran (Damkar) di nomor 113">
                    <span class="emg-num">113</span>
                    <span class="emg-info"><b>Pemadam Kebakaran (Damkar)</b><small>Kebakaran rumah, lahan, atau gedung, dan penyelamatan darurat.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:119" aria-label="Telepon Ambulans di nomor 119">
                    <span class="emg-num">119</span>
                    <span class="emg-info"><b>Ambulans</b><small>Keadaan darurat medis — kecelakaan berat, serangan jantung, atau kondisi gawat yang butuh ambulans.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:123" aria-label="Telepon PLN di nomor 123">
                    <span class="emg-num">123</span>
                    <span class="emg-info"><b>PLN</b><small>Listrik padam, kabel putus atau berbahaya, dan gangguan listrik lainnya.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:117" aria-label="Telepon Call Center Kebencanaan Nasional (BNPB) di nomor 117">
                    <span class="emg-num">117</span>
                    <span class="emg-info"><b>Call Center Kebencanaan Nasional (BNPB)</b><small>Kedaruratan bencana skala nasional — informasi dan bantuan kebencanaan.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
            </div>
            <h3 class="emg-sub">Nomor Lokal Lampung Timur</h3>
            <p class="lead">Nomor layanan daerah Lampung Timur. Ketuk kartunya untuk menelepon langsung.</p>
            <div class="emg-local">
                {{-- BPBD punya DUA nomor resmi — satu kartu <a> hanya bisa
                     menelepon satu nomor, jadi dibuat dua kartu dengan
                     label yang sama, masing-masing menelepon nomornya
                     sendiri (S-05). --}}
                <a class="emg-card" href="tel:081273712746" aria-label="Telepon BPBD Lampung Timur di nomor 0812-7371-2746">
                    <span class="emg-info"><b>BPBD Lampung Timur</b><span class="emg-tel">0812-7371-2746</span><small>Bencana alam — banjir, longsor, kebakaran hutan/lahan.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:082196616840" aria-label="Telepon BPBD Lampung Timur di nomor 0821-9661-6840">
                    <span class="emg-info"><b>BPBD Lampung Timur</b><span class="emg-tel">0821-9661-6840</span><small>Bencana alam — banjir, longsor, kebakaran hutan/lahan.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:0725625399" aria-label="Telepon PDAM Way Guruh Lampung Timur di nomor (0725) 625399">
                    <span class="emg-info"><b>PDAM Way Guruh Lampung Timur</b><span class="emg-tel">(0725) 625399</span><small>Air bersih bermasalah — air mati, keruh, kebocoran pipa.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:081367777112" aria-label="Telepon Satgas Damkar BPBD Lampung Timur di nomor 0813-6777-7112">
                    <span class="emg-info"><b>Satgas Damkar BPBD Lampung Timur</b><span class="emg-tel">0813-6777-7112</span><small>Kebakaran dan penyelamatan darurat.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:0725625326" aria-label="Telepon RSUD KH Ahmad Hanafiah di nomor (0725) 625326">
                    <span class="emg-info"><b>RSUD KH Ahmad Hanafiah (RSUD Sukadana)</b><span class="emg-tel">(0725) 625326</span><small>Telepon Utama / IGD (24 Jam) — Jl. Letnan Adnan Sanjaya No. 1, Sukadana.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:082279788250" aria-label="Telepon narahubung RSUD KH Ahmad Hanafiah di nomor 0822-7978-8250">
                    <span class="emg-info"><b>RSUD KH Ahmad Hanafiah (RSUD Sukadana)</b><span class="emg-tel">0822-7978-8250</span><small>Narahubung.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                <a class="emg-card" href="tel:082184614700" aria-label="Telepon layanan pengaduan RSUD KH Ahmad Hanafiah di nomor 0821-8461-4700">
                    <span class="emg-info"><b>RSUD KH Ahmad Hanafiah (RSUD Sukadana)</b><span class="emg-tel">0821-8461-4700</span><small>Layanan Pengaduan.</small></span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
            </div>
            @if (($nomorTambahan ?? collect())->isNotEmpty())
            <h3 class="emg-sub">Nomor Tambahan</h3>
            <p class="lead">Nomor lain yang ditambahkan pengelola Lampung Care.</p>
            <div class="emg-local">
                @foreach ($nomorTambahan as $tambahan)
                <a class="emg-card" href="tel:{{ $tambahan->nomorTel() }}" aria-label="Telepon {{ $tambahan->nama }} di nomor {{ $tambahan->nomor }}">
                    <span class="emg-info"><b>{{ $tambahan->nama }}</b><span class="emg-tel">{{ $tambahan->nomor }}</span>@if ($tambahan->keterangan)<small>{{ $tambahan->keterangan }}</small>@endif</span>
                    <span class="emg-call"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-phone"/></svg> Telepon</span>
                </a>
                @endforeach
            </div>
            @endif
            <p class="lead" style="margin-top:22px">Untuk masalah lingkungan yang tidak mendesak — jalan rusak, drainase, jembatan — silakan laporkan lewat menu Lapor agar tercatat dan bisa dilacak.</p>
            <p><a class="btn y" href="{{ route('reports.create') }}" @if ($tamuDarurat) aria-label="Lapor Masalah (wajib masuk)" @endif>Lapor Masalah @if ($tamuDarurat)<span class="nav-lock">wajib masuk</span>@endif</a> <a class="btn" href="{{ route('home') }}" @if ($tamuDarurat) aria-label="Kembali ke Beranda (wajib masuk)" @endif>Kembali ke Beranda @if ($tamuDarurat)<span class="nav-lock">wajib masuk</span>@endif</a></p>
        </section>
    </div>
@endsection
