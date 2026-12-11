{{-- Riwayat Saya — Hunt 21 M7: laporan yang dikirim dari akun
     yang sedang masuk (user_id) tampil langsung tanpa kode + WA.
     Form verifikasi di bawahnya untuk laporan lama (era tamu /
     belum terikat akun): kode lacak + nomor WhatsApp yang dipakai
     saat melapor, verifikasi lewat POST; WA tidak pernah masuk
     URL. Satu kode = satu laporan. --}}
@extends('layouts.app')

@section('title', 'Riwayat Saya — Lampung Care')

@section('content')
    <div class="v on pg" id="v-riwayat">
        <h2>Riwayat Saya</h2>
        @include('partials.banner-akun-demo')
        <p class="lead">Laporan dari akun ini tampil di bawah. Laporan lama: masukkan kode lacak + nomor WhatsApp saat melapor.</p>

        @if (($laporanAkun ?? collect())->isNotEmpty())
            <section aria-label="Laporan dari akun Anda">
                <h3>Laporan dari Akun Anda</h3>
                <div class="rg">
                    @foreach ($laporanAkun as $laporan)
                        <article class="card">
                            <div class="in">
                                <span class="badge">{{ $statusLabels[$laporan->status] ?? $laporan->status }}</span>
                                @if ($laporan->isDemoEfektif())
                                    <span class="badge-demo">DATA DEMO</span>
                                @endif
                                <b><a href="{{ route('riwayat.show', ['kode' => $laporan->tracking_code]) }}">{{ $laporan->title }}</a></b>
                                <small>{{ $laporan->district?->name ?? '—' }}@if ($laporan->village), {{ $laporan->village->name }}@endif · {{ $laporan->created_at->translatedFormat('d M Y') }}</small>
                            </div>
                        </article>
                    @endforeach
                </div>
                {{-- Hunt 22 r02: Riwayat akun berpaginasi — tautan halaman 2 dst. --}}
                @if (method_exists($laporanAkun, 'links'))
                    {{ $laporanAkun->links() }}
                @endif
            </section>
            <h3>Laporan Lama (Belum Terikat Akun)</h3>
        @else
            <p class="empty">Belum ada laporan dari akun ini.</p>
            <h3>Laporan Lama (Belum Terikat Akun)</h3>
        @endif

        @if (session('error'))
            <p class="flash flash-rejected">{{ session('error') }}</p>
        @endif

        <form class="fm" method="POST" action="{{ route('riwayat.verify') }}" id="riwayat-form" novalidate>
            @csrf
            <label>
                Kode lacak
                <input type="text" id="kode" name="kode" value="{{ old('kode') }}" required minlength="11" maxlength="11" pattern="[Ll][Cc]-[A-Za-z0-9]{8}" placeholder="LC-XXXXXXXX" autocomplete="off" style="text-transform:uppercase" @error('kode') class="is-invalid" aria-invalid="true" @enderror>
                <span class="hint">Kode lacak Anda terima setelah mengirim laporan — contoh: LC-AB12CD34.</span>
                @error('kode')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>
            <label>
                Nomor WhatsApp
                <input type="tel" id="wa" name="wa" value="{{ old('wa') }}" inputmode="numeric" pattern="^\+?(08[0-9]{8,13}|62[0-9]{8,13})$" required placeholder="Contoh: 081234567890" @error('wa') class="is-invalid" aria-invalid="true" @enderror>
                <span class="hint">Format Indonesia: 08xxxxxxxxxx, 62xxxxxxxxxx, atau +62xxxxxxxxxx — contoh: 081234567890. Nomor WhatsApp yang sama dengan yang Anda isi saat melapor. Nomor hanya dipakai untuk memeriksa kepemilikan laporan — tidak ditampilkan ke publik.</span>
                @error('wa')
                    <span class="field-error">{{ $message }}</span>
                @enderror
            </label>
            {{-- CAPTCHA hitung-hitungan (A33). --}}
            @include('partials.captcha', ['captchaQuestion' => $captchaQuestion, 'captchaKey' => 'riwayat'])

            <div class="form-actions">
                <button class="btn y" type="submit">Lihat Riwayat Saya</button>
            </div>
        </form>

        <p class="hint form-followup">Belum punya kode lacak? Lacak laporan apa pun (tanpa nomor WhatsApp) lewat menu <a href="{{ route('track.index') }}">Lacak</a>.</p>
    </div>
@endsection
