{{-- Detail laporan — TIDAK ADA di preview; dibangun dalam bahasa visual
     preview (.pg, kartu putih, pil .badge, tombol .btn.y). Tanpa data
     pelapor (nama/WA/alamat) di mana pun. Mini-peta = foto satelit statis
     + pin hasil proyeksi lat/lng (tanpa Leaflet/CDN). --}}
@extends('layouts.app')

@section('title', ($report->kontenPublikDisembunyikan() ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI : $report->title) . ' — Lampung Care')

@section('content')
    @php
        $namaKecamatan = $report->district?->name ?? '—';
        // Nama kecamatan berasal dari tabel districts (seed
        // wilayah-lampung-timur.json): tidak ada kecamatan bernama
        // 'Metro' — yang ada 'Metro Kibang' — jadi tidak ada cabang
        // khusus; nama tampil apa adanya + ', Lampung Timur'.
        $lokasiDetail = $namaKecamatan . ', Lampung Timur';
        $labelStatus = $statusLabels[$report->status] ?? $report->status;
        $detailUrl = route('reports.show', ['public_id' => $report->public_id]);
        // H10-10(a): judul laporan yang BELUM disetujui admin ikut
        // DISEMBUNYIKAN dari publik — diganti teks pengganti yang sama
        // dengan deskripsi (keputusan user). Berlaku juga untuk
        // <title> halaman (di atas), <h2>, teks bagikan WA, dan alt
        // foto di bawah.
        $judulTampil = $report->kontenPublikDisembunyikan()
            ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI
            : $report->title;
        // H10-R13: kartu menampilkan "Dinas tujuan", detail tidak —
        // samakan: detail juga menampilkannya (nilai sama dengan
        // kartu: nama instansi atau 'Menunggu penentuan admin').
        // H20-M11: sesudah diteruskan/selesai tampilkan dinas EFEKTIF
    // (sama seperti surat/CSV/admin); sebelumnya label netral —
    // dinas belum diputuskan admin.
    $namaInstansi = in_array($report->status, ['diteruskan', 'selesai'], true)
        ? ($report->dinasEfektif()?->name ?? 'Menunggu penentuan admin')
        : 'Ditentukan sesudah verifikasi';
        // Teks bagikan WA — format kanonis, SAMA dengan kartu laporan
        // (partials/report-card.blade.php): teks + URL detail laporan.
        $teksBagikan = 'Laporan Lampung Care: ' . $judulTampil . ' — ' . $lokasiDetail . '. Status: ' . $labelStatus . '. ' . $detailUrl;
        $urlBagikan = 'https://wa.me/?text=' . rawurlencode($teksBagikan);
    @endphp

    <div class="v on pg" id="v-detail">
        @include('partials.back-button', ['fallback' => route('reports.index'), 'label' => 'Kembali ke Permasalahan'])
        <p class="breadcrumb"><a href="{{ route('reports.index') }}">Permasalahan</a> <span aria-hidden="true">/</span> Detail Laporan</p>
        <h1>{{ $judulTampil }}</h1>
        <p class="lead">{{ $report->category?->name ?? '—' }} &middot; {{ $lokasiDetail }}@if ($report->village), {{ $report->village->name }}@endif &middot; Dilaporkan {{ $report->created_at->translatedFormat('d F Y') }}</p>
        <p><small class="inst">Dinas tujuan: {{ $namaInstansi }}</small></p>
        <p class="detail-badges">
            @include('partials.status-badge', ['status' => $report->status, 'labels' => $statusLabels])
            <span class="chip--urgency chip--urgency-{{ $report->urgencyOrDefault() }}">Urgensi: {{ $report->urgencyLabel() }}</span>
            @if ($report->is_darurat)
                <span class="badge-darurat">Darurat</span>
            @endif
            @if ($report->isDemoEfektif())
                <span class="badge-demo">DATA DEMO</span>
            @endif
        </p>

        <div class="detail-grid">
            <div class="detail-main">
                {{-- Hunt 30 C-r03: figcaption hanya bila gambar benar-benar
                     dirender — fotoUrl() null (public_id kosong) tidak
                     boleh mengklaim ada foto.
                     Hunt 32 C-r03: tiga keadaan — hanya 'ada' yang
                     dirender; 'tidak_diketahui' (gangguan storage)
                     diberi catatan jujur, bukan img rusak ber-alt.
                     Konten tersembunyi: tidak ada catatan apa pun
                     (keberadaan foto ikut tersembunyi). --}}
                @if (! $report->kontenPublikDisembunyikan() && $report->keadaanFoto() === 'ada' && $report->fotoUrl())
                    <figure class="detail-photo">
                        <img src="{{ $report->fotoUrl() }}" alt="Foto kondisi lapangan: {{ $judulTampil }}" fetchpriority="high" decoding="async" width="1200" height="900">
                        <figcaption>Foto kondisi lapangan @if ($report->isDemoEfektif())— ini laporan contoh (DATA DEMO)@endif</figcaption>
                    </figure>
                @elseif (! $report->kontenPublikDisembunyikan() && $report->keadaanFoto() === 'tidak_diketahui' && $report->photoPathTercatat())
                    <p class="hint" role="note">Foto laporan sedang tidak dapat ditampilkan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti foto tidak ada.</p>
                @endif

                {{-- Teks pengganti tampil MAKSIMAL 1x per halaman: bila
                     konten disembunyikan, <h1> di atas sudah memakai
                     teks "Menunggu verifikasi admin.", jadi seksi
                     Deskripsi Laporan tidak dirender (2026-12-07). --}}
                @if (! $report->kontenPublikDisembunyikan())
                    <article class="detail-block">
                        <h2>Deskripsi Laporan</h2>
                        <p>{{ $report->description }}</p>
                    </article>
                @endif

                {{-- Opsi 1 (2026-12-07): kronologi / dampak / aspirasi
                     adalah teks bebas kiriman warga juga — risikonya
                     sama dengan deskripsi (fitnah / data pribadi),
                     jadi ikut DISEMBUNYIKAN sampai laporan disetujui
                     (diteruskan). --}}
                @if (! $report->kontenPublikDisembunyikan() && $report->kronologi)
                    <article class="detail-block">
                        <h2>Kronologi Permasalahan</h2>
                        <p>{!! nl2br(e($report->kronologi)) !!}</p>
                    </article>
                @endif

                @if (! $report->kontenPublikDisembunyikan() && $report->dampak)
                    <article class="detail-block" id="mengapa-penting">
                        <h2>Mengapa Permasalahan Ini Penting?</h2>
                        <p>{!! nl2br(e($report->dampak)) !!}</p>
                    </article>
                @endif

                @if (! $report->kontenPublikDisembunyikan() && $report->aspirasi)
                    <article class="detail-block">
                        <h2>Aspirasi Masyarakat</h2>
                        <p>{!! nl2br(e($report->aspirasi)) !!}</p>
                    </article>
                @endif

                {{-- H12-r26: mini-peta memakai JANGKAR RESMI
                     (MapController::anchorCoordinates — titik tengah
                     desa/kecamatan), BUKAN lat/lng mentah laporan:
                     baris legacy/seeder dengan lat/lng meleset tampil
                     benar di peta beranda tapi meleset di detail bila
                     memakai nilai mentah. Tanpa jangkar yang valid,
                     blok peta tidak tampil (lebih baik tanpa pin
                     daripada pin meleset — sama seperti marker peta).
                     --}}
                @php
                    $jangkar = \App\Http\Controllers\MapController::anchorCoordinates($report);
                @endphp
                @if ($jangkar !== null)
                    @php
                        [$latJangkar, $lngJangkar] = $jangkar;
                        // Proyeksi lat/lng -> % yang sama dengan JS peta
                        // (dikalibrasi untuk peta-satelit.jpg).
                        $px = min(96, max(4, ((($lngJangkar - 105.05) / 1.1 * 100 - 49) * 1.25 + 49)));
                        $py = min(94, max(6, ((-4.55 - $latJangkar) / 1.13 * 100)));
                        $warnaPin = $report->mapMarkerColor();
                        // Warna pin = SATU sumber kebenaran
                        // (Report::mapMarkerColor(), berbasis STATUS
                        // kecuali kategori Pendidikan yang selalu
                        // biru: Selesai hijau, Pendidikan biru,
                        // diteruskan kuning, selain itu — baru masuk
                        // / diperiksa AI / menunggu admin — merah).
                        // SVG pin memakai currentColor, jadi warna
                        // di-set lewat style color inline; kelas warna
                        // status lama (r/y/g/b) tidak dipakai lagi.
                        // Ikon mengikuti warna yang sama.
                        $pinIcon = $warnaPin === '#16a34a' ? 'check' : ($warnaPin === '#2563eb' ? 'cap' : ($warnaPin === '#eab308' ? 'warn' : 'bang'));
                    @endphp
                    <article class="detail-block">
                        <h2>Lokasi pada Peta</h2>
                        <style nonce="{{ $cspNonce ?? '' }}">.lc-bg-satelit{background-image:url({{ asset('images/peta-satelit.jpg') }})}.lc-pin-pos{color:{{ $warnaPin }};left:{{ number_format($px, 1) }}%;top:{{ number_format($py, 1) }}%}</style>
                        <div class="map-mini lc-bg-satelit" role="img" aria-label="Peta lokasi laporan di {{ $lokasiDetail }}">
                            <span class="hs lc-pin-pos"><svg viewBox="0 0 44 54" aria-hidden="true"><path d="M22 1.5C11.2 1.5 2.5 10 2.5 20.3 2.5 32.8 22 52.5 22 52.5S41.5 32.8 41.5 20.3C41.5 10 32.8 1.5 22 1.5Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="22" cy="20" r="11" fill="#fff" stroke="none"/>@if ($pinIcon === 'check')<path d="M16.2 20.6l4 4L28 16.8" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>@elseif ($pinIcon === 'cap')<path d="M22 15.3 32 19.9 22 24.5 12 19.9Z" fill="currentColor" stroke="none"/><path d="M17.2 22.2v4.2c0 1.5 9.6 1.5 9.6 0v-4.2" fill="none" stroke="currentColor" stroke-width="2.1"/><path d="M32 19.9v4.6" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" fill="none"/>@elseif ($pinIcon === 'warn')<path d="M22 13.4 29.8 26.6H14.2Z" fill="currentColor" stroke="none"/><path d="M22 18.8v3.4" stroke="#fff" stroke-width="2.1" stroke-linecap="round" fill="none"/><circle cx="22" cy="24.2" r="1.1" fill="#fff" stroke="none"/>@else<path d="M22 14.8v6.4" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" fill="none"/><circle cx="22" cy="25.6" r="1.9" fill="currentColor" stroke="none"/>@endif</svg></span>
                        </div>
                        <p class="hint" style="margin-top:8px">Lokasi penanda adalah perkiraan (pusat desa/kecamatan), bukan titik GPS persis lokasi laporan.</p>
                    </article>
                @endif
            </div>

            <aside class="detail-side">
                <section class="support-box" aria-label="Dukung aspirasi">
                    {{-- H10-R13: kartu menyembunyikan jumlah dukungan
                         bila 0, detail selalu menampilkan "0 dukungan"
                         — samakan: sembunyikan bila 0 di keduanya. --}}
                    @if ($supportsCount > 0)
                        <p class="support-count"><strong>{{ $supportsCount }}</strong> dukungan</p>
                    @endif
                    <p class="support-text">Dukung laporan ini supaya makin terlihat oleh warga lain.</p>
                    @if (session('support_success'))
                        <p class="flash flash-ok">{{ session('support_success') }}</p>
                    @endif
                    @if (session('support_error'))
                        <p class="flash flash-rejected">{{ session('support_error') }}</p>
                    @endif
                    @php
                        $akunMasukId = (auth('web')->user() ?? auth('admin')->user())?->id;
                        $laporanSendiri = $akunMasukId !== null && $report->user_id !== null && (int) $report->user_id === (int) $akunMasukId;
                    @endphp
                    @if ($alreadySupported)
                        <button class="btn" type="button" disabled>Sudah Didukung</button>
                        <p class="hint">Anda sudah mendukung laporan ini.</p>
                    @elseif ($report->isDemoEfektif())
                        {{-- Hunt 23 S6: samakan tampilan dengan server
                             (SupportController menolak laporan demo). --}}
                        <button class="btn" type="button" disabled>Dukung Aspirasi</button>
                        <p class="hint">Laporan contoh tidak dapat didukung.</p>
                    @elseif ($laporanSendiri)
                        <button class="btn" type="button" disabled>Dukung Aspirasi</button>
                        <p class="hint">Ini laporan Anda sendiri — Anda tidak dapat mendukung laporan Anda sendiri.</p>
                    @elseif ($report->kontenPublikDisembunyikan())
                        {{-- R11-17: dukungan diblokir sampai laporan
                             disetujui admin — tombol tampil nonaktif
                             dengan penjelasan (bukan hilang begitu
                             saja), supaya warga paham kenapa belum
                             bisa mendukung. --}}
                        <button class="btn" type="button" disabled>Dukung Aspirasi</button>
                        <p class="hint">Dukungan dibuka setelah laporan disetujui untuk diteruskan.</p>
                    @elseif (in_array($report->status, [\App\Models\Report::STATUS_SELESAI, \App\Models\Report::STATUS_TOLAK], true))
                        <p class="hint">Dukungan untuk laporan ini sudah ditutup.</p>
                    @else
                        <form method="POST" action="{{ route('reports.support', ['public_id' => $report->public_id]) }}">
                            @csrf
                            <button class="btn y" type="submit">Dukung Aspirasi</button>
                        </form>
                        <p class="hint">Satu dukungan per akun untuk laporan ini; maks. {{ \App\Services\SupportService::DUKUNGAN_HARIAN_PER_AKUN }} kali per akun dalam 24 jam.</p>
                    @endif
                </section>

                <section class="detail-block" aria-label="Bagikan laporan">
                    <h2>Bagikan Laporan</h2>
                    <div class="wa-row">
                        <a class="wabtn" target="_blank" rel="noopener noreferrer" href="{{ $urlBagikan }}">Bagikan ke WhatsApp</a>
                    </div>
                </section>

                <section class="detail-block" aria-label="Tahapan laporan">
                    <h2>Status Perkembangan</h2>
                    <ol class="track-stages">
                        @foreach ($stages as $index => $stage)
                            <li class="track-stage track-stage--{{ $stage['state'] }}">
                                <span class="track-stage-num" aria-hidden="true">{{ $index + 1 }}</span>
                                <span class="track-stage-label">{{ $stage['label'] }}</span>
                                <span class="track-stage-state">
                                    @if ($stage['state'] === 'done')
                                        Selesai
                                    @elseif ($stage['state'] === 'active')
                                        Sedang berjalan
                                    @elseif ($stage['state'] === 'rejected')
                                        Ditolak
                                    @else
                                        Menunggu
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ol>
                    @if ($report->status === \App\Models\Report::STATUS_TOLAK)
                        <p class="flash flash-rejected">Laporan ini ditolak setelah diperiksa.</p>
                    @endif
                    <p class="hint">Lampung Care adalah inisiatif siswa, bukan website resmi pemerintah.</p>
                </section>

                @if ($mostSupported->isNotEmpty())
                    <section class="detail-block" aria-label="Laporan lain yang banyak didukung">
                        <h2>Juga Banyak Didukung</h2>
                        <ul class="mini-list">
                            @foreach ($mostSupported as $lain)
                                <li>
                                    {{-- H10-10(a): laporan lain di daftar
                                         ini yang judulnya masih
                                         disembunyikan ikut diganti teks
                                         pengganti — judulnya tidak boleh
                                         bocor lewat detail laporan lain. --}}
                                    {{-- Hunt 31 C-S1: laporan lain ber-public_id
                                         kosong dirender sebagai teks tanpa
                                         tautan — route() dengan public_id
                                         kosong melempar dan mematikan
                                         seluruh halaman detail ini (500). --}}
                                    @if ($lain->publicIdTerisi())
                                        <a href="{{ route('reports.show', ['public_id' => $lain->public_id]) }}">{{ $lain->kontenPublikDisembunyikan() ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI : $lain->title }}</a>
                                    @else
                                        <span class="mini-title">{{ $lain->kontenPublikDisembunyikan() ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI : $lain->title }}</span>
                                    @endif
                                    <span>{{ $lain->supports_count }} dukungan &middot; {{ $lain->district?->name ?? '—' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            </aside>
        </div>
        <p style="margin-top:24px">@include('partials.back-button', ['fallback' => route('reports.index'), 'label' => 'Kembali ke Permasalahan'])</p>
    </div>
@endsection
