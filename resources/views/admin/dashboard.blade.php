{{-- PENANDA ZIP #126 — DASHBOARD ADMIN: kartu angka, peta, antrean laporan,
     peringatan pola, kotak Agen AI. Teks dashboard diubah DI SINI; data &
     izin peran disiapkan AdminController::dashboard. Kerangka/sidebar:
     layouts/admin.blade.php. Peta lengkap: PANDUAN-LENGKAP.md. --}}
@extends('layouts.admin')

@section('title', 'Dashboard Admin — Lampung Care')
@section('page-title')
    Dashboard <em>Lampung Timur</em>
@endsection

@section('head-actions')
    <button class="lc-replay-btn" type="button" id="lc-replay-intro">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5"/></svg>
        Replay intro
    </button>
@endsection

@section('content')
    {{-- Hero hijau hutan + 5 angka kunci di dalamnya (seperti preview). --}}
    <section class="adm-hero lc-rise" style="--d:0ms">
        {{-- H19-r13 (ZIP #92): pil hero memakai hitungan asli database (AdminController::statistikNyata()). --}}
        <span class="adm-hero-pill"><span class="adm-live-dot" aria-hidden="true"></span> Memantau {{ $stats['total_titik'] }} titik laporan di peta @if (($stats['total_titik_demo'] ?? 0) > 0) + {{ $stats['total_titik_demo'] }} titik contoh (DATA DEMO) @endif @if ($petaTerbatas ?? false) (terbaru, dibatasi) @endif · {{ $stats['mendesak'] }} mendesak @if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! auth('admin')->user()?->isSuperAdmin()) (cakupan Anda: diteruskan/selesai) @endif</span>
        <h2 class="adm-hero-title">Yang perlu <em>perhatian</em> hari ini</h2>
        <p class="adm-hero-sub">@if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! auth('admin')->user()?->isSuperAdmin()) Cakupan Anda hanya laporan diteruskan dan selesai — laporan itu muncul sebagai pin di peta dan item di daftar Anda. @else Laporan warga muncul sebagai pin di peta dan item di daftar (kecuali yang disembunyikan; laporan ditolak tampil sebagai pin abu-abu). @endif Dinas tujuannya terisi otomatis sesuai bidang, kecuali kategori tanpa dinas otomatis — staf pemeriksa tinggal memeriksa, lalu meneruskan sesuai perannya.</p>
        <div class="adm-hero-actions">
            {{-- ZIP #94: peta penuh bukan cakupan Petugas Lapangan. --}}
            @if (auth('admin')->user()?->boleh('pemantauan.lihat'))
            <a class="btn btn-white" href="{{ route('admin.map.index') }}">Lihat Peta
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7M8 7h9v9"/></svg>
            </a>
            @endif
            @if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! auth('admin')->user()?->isSuperAdmin())
            <a class="btn btn-outline" href="{{ route('admin.reports.index') }}">Buka Laporan Cakupan Saya</a>
            @else
            <a class="btn btn-outline" href="{{ route('admin.reports.index', ['antrean' => 1]) }}">Buka Laporan Masuk</a>
            @endif
        </div>

        {{-- Lima angka kunci: HITUNGAN ASLI database (H19-r13, keputusan user 8 Des 18:03). --}}
        {{-- H20-M4: Petugas hanya agregat cakupannya — kartu Baru
             Hari Ini + Menunggu Pemeriksaan disembunyikan. --}}
        @php
            $petugasLapangan = auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS
                && ! auth('admin')->user()?->isSuperAdmin();
        @endphp
        <div class="adm-stats" aria-label="Angka kunci">
            @if (! $petugasLapangan)
            <div class="adm-stat">
                @if ($statsIsDemo ?? false)<span class="badge-demo adm-stat-demo">DATA DEMO</span>@endif
                <span class="adm-stat-label">Laporan Baru Hari Ini</span>
                <span class="adm-stat-num">{{ $stats['baru_hari_ini'] }}</span>
                <span class="adm-stat-sub">laporan yang masuk hari ini</span>
            </div>
            @endif
            <div class="adm-stat adm-stat--red">
                @if ($statsIsDemo ?? false)<span class="badge-demo adm-stat-demo">DATA DEMO</span>@endif
                <span class="adm-stat-label">Mendesak</span>
                <span class="adm-stat-num">{{ $stats['mendesak'] }}</span>
                <span class="adm-stat-sub">urgensi tertinggi — pin merah berdenyut di peta bila punya jangkar lokasi valid (pin laporan terbaru, dibatasi)</span>
            </div>
            @if (! $petugasLapangan)
            <div class="adm-stat">
                @if ($statsIsDemo ?? false)<span class="badge-demo adm-stat-demo">DATA DEMO</span>@endif
                <span class="adm-stat-label">Menunggu Pemeriksaan</span>
                <span class="adm-stat-num">{{ $stats['menunggu'] }}</span>
                <span class="adm-stat-sub">antrean menunggu tindakan admin — sama seperti badge menu Laporan</span>
            </div>
            @endif
            <div class="adm-stat">
                @if ($statsIsDemo ?? false)<span class="badge-demo adm-stat-demo">DATA DEMO</span>@endif
                <span class="adm-stat-label">Diteruskan</span>
                <span class="adm-stat-num">{{ $stats['diteruskan'] }}</span>
                <span class="adm-stat-sub">disetujui admin — siap diteruskan ke dinas tujuan</span>
            </div>
            <div class="adm-stat">
                @if ($statsIsDemo ?? false)<span class="badge-demo adm-stat-demo">DATA DEMO</span>@endif
                <span class="adm-stat-label">Selesai</span>
                <span class="adm-stat-num">{{ $stats['selesai'] }}</span>
                <span class="adm-stat-sub">ditandai selesai oleh admin/petugas</span>
            </div>
        </div>
        {{-- Hunt 24 C-r01: yang dikecualikan hanya kartu statistik
             (pil hero di atas justru menyebut titik contoh terpisah);
             Petugas hanya melihat 3 kartu + cakupan diteruskan/selesai. --}}
        <p class="adm-hero-sub">@if ($statsIsDemo ?? false){{ $petugasLapangan ? 'Tiga angka kartu' : 'Lima angka kartu' }} di atas menghitung laporan contoh berlabel DATA DEMO, sama seperti website, tidak termasuk laporan yang disembunyikan.@else{{ $petugasLapangan ? 'Tiga angka kartu' : 'Lima angka kartu' }} di atas tidak termasuk laporan yang disembunyikan dan laporan contoh (DATA DEMO).@endif @if ($petugasLapangan) Untuk Petugas Lapangan, angka ini hanya menghitung laporan diteruskan/selesai dalam cakupan Anda. @endif</p>
    </section>

    {{-- ZIP #68 (Item 1): strip data ASLI
         — selalu dirender supaya JS polling bisa memperbaruinya.
         ZIP #79: tombol bisu/nyala suara notifikasi di samping chip
         (BUKAN di dalam chip — isi chip diganti JS tiap polling —
         dan bukan di dalam toast). Keadaan awal Nyala (default
         localStorage 'lc-notif-sound' = '1'); JS menyelaraskan
         label/aria-pressed dengan nilai tersimpan saat muat. --}}
    {{-- ZIP #96: chip mengikuti definisi antrean badge menu Laporan
         (baru_masuk + diperiksa_ai + menunggu_admin) — tautan ke
         daftar laporan tanpa filter status supaya ketiga status
         antrean terlihat. Peran tanpa kemampuan 'laporan.antrean'
         (Petugas Lapangan) tidak melihat chip + tombol suara ini. --}}
    @if (auth('admin')->user()?->boleh('laporan.antrean'))
    <div class="lc-baru-row">
    <section class="lc-baru-chip lc-rise" id="lc-baru-chip" aria-label="Laporan menunggu pemeriksaan">
        @if (($badgeBaru ?? 0) > 0)
            <p><strong>{{ $badgeBaru }} laporan menunggu pemeriksaan</strong> — <a href="{{ route('admin.reports.index', ['antrean' => 1]) }}">Lihat antrean</a></p>
        @else
            <p>Tidak ada laporan yang menunggu pemeriksaan.</p>
        @endif
    </section>
        <button class="lc-notif-sound-toggle" type="button" id="lc-notif-sound-toggle" aria-pressed="true" aria-label="Suara notifikasi: Nyala (bunyi sesudah interaksi pertama di halaman)">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
            <span id="lc-notif-sound-label">Suara notifikasi: Nyala (bunyi sesudah interaksi pertama)</span>
        </button>
    </div>
    @endif

    {{-- S-08: penanda nyata — laporan kategori tanpa
         dinas otomatis ("Lainnya") yang sudah menunggu_admin tapi
         belum punya dinas tujuan. Admin harus memilih dinas manual
         sebelum laporan-laporan ini bisa diteruskan. --}}
    {{-- H20-M4: hanya Admin/Moderator (yang bisa memilih dinas). --}}
    @if (($badgeLainnya ?? 0) > 0 && auth('admin')->user()?->boleh('laporan.kelola'))
        <section class="lc-panel lc-rise" style="--d:40ms; border-left:4px solid #b45309; background:#fffbeb; margin-bottom:16px" aria-label="Lainnya menunggu instansi">
            <p style="margin:0; color:#78350f">
                <strong>{{ $badgeLainnya }} laporan &ldquo;Lainnya&rdquo; menunggu instansi</strong>
                — kategori ini tidak punya dinas otomatis, jadi dinas tujuan harus dipilih manual sebelum diteruskan.
                <a href="{{ route('admin.reports.index', ['status' => 'menunggu_admin']) }}" style="color:#92400e; font-weight:700">Lihat laporan menunggu</a>
            </p>
        </section>
    @endif

    {{-- ZIP #123: peringatan pola — kategori+wilayah yang sama
         muncul berulang dalam rentang pendek. Hanya peran kelola
         laporan menerima datanya (controller); panel ini murni
         peringatan dan tidak mengubah status laporan apa pun.
         Laporan contoh (DATA DEMO), ditolak, dan tersembunyi
         tidak dihitung (definisi di PeringatanPola). --}}
    @if (! empty($peringatanPola['pola'] ?? []))
        <section class="lc-panel lc-rise lc-panel--menumpuk" aria-label="Peringatan pola laporan">
            <div class="lc-panel-head">
                <div>
                    <h2>Peringatan Pola Laporan</h2>
                    <p class="lc-panel-note">Kategori dan wilayah yang sama muncul berulang — minimal {{ $peringatanPola['ambang'] }} laporan dalam {{ $peringatanPola['hari'] }} hari terakhir. Laporan contoh (DATA DEMO), laporan ditolak, dan laporan tersembunyi tidak dihitung. Peringatan ini tidak mengubah status laporan apa pun; keputusan tetap di tangan admin.</p>
                </div>
            </div>
            <ul class="lc-report-list">
                @foreach ($peringatanPola['pola'] as $pola)
                    <li class="lc-report-card">
                        <p class="lc-report-meta">
                            <strong>{{ $pola['jumlah'] }} laporan kategori {{ $pola['kategori'] }}</strong>
                            di @if ($pola['desa'])Desa {{ $pola['desa'] }}, @endif Kecamatan {{ $pola['kecamatan'] }}
                            dalam {{ $peringatanPola['hari'] }} hari terakhir
                            (terbaru {{ $pola['terakhir']->translatedFormat('d M Y') }}).
                            Mungkin ada masalah yang sama berulang di wilayah ini — silakan periksa.
                        </p>
                        <p class="lc-report-meta">
                            <a href="{{ route('admin.reports.index', array_filter(['category_id' => $pola['category_id'], 'district_id' => $pola['district_id'], 'village_id' => $pola['village_id']])) }}">Lihat laporan terkait</a>
                        </p>
                    </li>
                @endforeach
            </ul>
            @if ($peringatanPola['ada_lainnya'])
                <p class="lc-panel-note">Masih ada pola lain yang melewati ambang; yang ditampilkan di sini {{ count($peringatanPola['pola']) }} terbanyak.</p>
            @endif
        </section>
    @endif

    {{-- ZIP #74 (SLA): pengingat laporan menumpuk — kartu prioritas
         Jumlah + tautan ke daftar
         laporan yang sudah difilter menumpuk (?menumpuk=1), dan 5
         laporan menumpuk TERTUA dengan umur harinya. Hanya tampil
         bila ada yang menumpuk; definisi menumpuk SATU sumber di
         Report::scopeMenumpuk() (biasa 7 hari, darurat 3 hari). --}}
    @if (($badgeMenumpuk ?? 0) > 0)
        <section class="lc-panel lc-rise lc-panel--menumpuk" aria-label="Laporan menumpuk">
            <div class="lc-panel-head">
                <div>
                    <h2>Laporan Menumpuk ({{ $badgeMenumpuk }})</h2>
                    <p class="lc-panel-note">Laporan yang menunggu terlalu lama — biasa 7 hari atau lebih, darurat 3 hari atau lebih sejak dikirim; tidak termasuk laporan contoh (DATA DEMO); laporan yang disembunyikan tetap dihitung agar tidak terlupakan</p>
                </div>
                <a class="btn" href="{{ route('admin.reports.index', ['menumpuk' => 1]) }}">Lihat Daftar Prioritas</a>
            </div>
            <ul class="lc-report-list">
                @foreach ($laporanMenumpuk as $report)
                    <li class="lc-report-card">
                        <div class="lc-report-top">
                            <span class="track-code">{{ $report->tracking_code }}</span>
                            <span class="lc-kind-badge lc-kind-badge--laporan">Laporan</span>
                            <span class="lc-report-time">Menunggu {{ $report->umurHari() }} hari</span>
                        </div>
                        <h3 class="lc-report-title">
                            <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">{{ $report->title }}</a>
                        </h3>
                        <p class="lc-report-meta">
                            {{ $report->district?->name ?? '—' }}@if ($report->village), {{ $report->village->name }}@endif
                        </p>
                        @include('partials.report-chips', ['report' => $report, 'statusLabels' => $statusLabels])
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- ZIP #75: grafik tren laporan — angka NYATA dari database
         Batang murni server-side
         (tanpa JS / chart library / CDN). Tinggi/lebar batang dari
         data lewat atribut SVG (rect height/width) — BUKAN inline
         style: nilai dinamis (0–100%) tidak bisa di-hash untuk
         CSP style-src-attr (R11-02), dan menambah 202 hash ke
         header akan menggembungkan header; atribut presentasi SVG
         tidak diatur CSP. Periode: 12 minggu kalender terakhir,
         Senin–Minggu, minggu berjalan ikut dihitung. Laporan
         tersembunyi tidak ikut. Section selalu tampil, juga bila
         periode kosong (semua nol). --}}
    <section class="lc-panel lc-rise lc-panel--tren" aria-label="Tren laporan">
        <div class="lc-panel-head">
            <div>
                <h2>Tren Laporan</h2>
                <p class="lc-panel-note">Laporan masuk 12 minggu terakhir ({{ $tren['mulai']->translatedFormat('d M Y') }} – {{ $tren['akhir']->translatedFormat('d M Y') }}) · total {{ $tren['total'] }} laporan (tidak termasuk laporan yang disembunyikan dan laporan contoh DATA DEMO) @if ($petugasLapangan ?? false) — untuk Petugas Lapangan, tren ini hanya menghitung laporan diteruskan/selesai dalam cakupan Anda @endif</p>
            </div>
        </div>
        @php $trenMaks = max(array_column($tren['mingguan'], 'jumlah')); @endphp
        <div class="lc-tren-bars" role="img" aria-label="Grafik batang mingguan: total {{ $tren['total'] }} laporan dalam 12 minggu terakhir">
            @foreach ($tren['mingguan'] as $minggu)
                @php $trenTinggi = $trenMaks > 0 ? (int) round($minggu['jumlah'] / $trenMaks * 120) : 0; @endphp
                <div class="lc-tren-col{{ $loop->last ? ' lc-tren-col--berjalan' : '' }}">
                    <span class="lc-tren-angka">{{ $minggu['jumlah'] }}</span>
                    <svg class="lc-tren-svg" viewBox="0 0 36 120" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="{{ 120 - $trenTinggi }}" width="36" height="{{ $trenTinggi }}" rx="4" class="lc-tren-rect" /></svg>
                    <span class="lc-tren-label">{{ $minggu['label'] }}</span>
                </div>
            @endforeach
        </div>
        <p class="lc-tren-ket">Batang emas = minggu berjalan ({{ $tren['mingguan'][11]['label'] }} – {{ $tren['akhir']->translatedFormat('d M') }})</p>
        <h3 class="lc-tren-sub">Per kategori (12 minggu terakhir)</h3>
        @if (empty($tren['perKategori']))
            {{-- Hunt 26 C-r03: pesan kosong tren menyebut definisinya. --}}
            <p class="empty-state">Belum ada laporan yang tampil dalam 12 minggu terakhir (laporan contoh (DATA DEMO) dan yang disembunyikan tidak termasuk tren ini{{ $petugasLapangan ? '; cakupan Anda hanya laporan diteruskan/selesai' : '' }}).</p>
        @else
            @php $trenKatMaks = max(array_column($tren['perKategori'], 'jumlah')); @endphp
            <ul class="lc-tren-kategori">
                @foreach ($tren['perKategori'] as $kat)
                    <li class="lc-tren-kat">
                        <span class="lc-tren-kat-nama">{{ $kat['nama'] }}</span>
                        <svg class="lc-tren-kat-svg" viewBox="0 0 100 14" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="0" width="{{ (int) round($kat['jumlah'] / $trenKatMaks * 100) }}" height="14" rx="7" class="lc-tren-kat-rect" /></svg>
                        <span class="lc-tren-kat-angka">{{ $kat['jumlah'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- Peta mini + daftar laporan terbaru. --}}
    <div class="lc-grid-map-list">
        <section class="lc-panel lc-rise" style="--d:80ms" aria-label="Peta laporan">
            <div class="lc-panel-head">
                <div>
                    <h2>Peta Laporan — Lampung Timur</h2>
                    {{-- Hunt 26 C-r01: catatan pin mengikuti cakupan Petugas. --}}
                    <p class="lc-panel-note">{{ $petugasLapangan ? 'Pin merah berdenyut = laporan diteruskan yang mendesak dalam cakupan Anda' : 'Pin merah berdenyut = laporan baru atau mendesak' }}</p>
                </div>
            </div>
            @include('partials.admin-map-legend')
            {{-- H16-r30: marker mini ini memakai $markers yang sama dengan peta
                 penuh (dibatasi 500 terbaru) — penanda yang sama. --}}
            @if (! empty($petaTerbatas ?? null))
                <p class="hint">Menampilkan laporan terbaru (dibatasi).</p>
            @endif
            <style nonce="{{ $cspNonce ?? '' }}">.lc-bg-terang{background-image:url({{ asset('images/peta-terang.jpg') }})}</style>
            <div class="adm-map lc-bg-terang" id="lc-map-mini" role="application" aria-label="Peta mini laporan"></div>
            @if (empty($markers))
                {{-- Hunt 30 C-r09: samakan redaksi halaman peta — sebut
                     juga sebab tanpa titik lokasi kecamatan/desa. --}}
                <p class="adm-map-empty">Belum ada laporan berlokasi yang tampil di peta ini — laporan yang disembunyikan tidak ditampilkan di peta ini, dan laporan yang belum punya titik lokasi kecamatan/desa juga tidak bisa tampil sebagai penanda{{ $petugasLapangan ? '; cakupan Anda hanya laporan diteruskan/selesai' : '' }}.</p>
            @endif
            <p class="adm-map-foot">Cara memakai peta: klik pin untuk membuka halaman detail laporannya. Nomor pada pin adalah 4 karakter terakhir kode lacak laporan (mis. LC-AB12CD34 → pin CD34). @if (auth('admin')->user()?->boleh('pemantauan.lihat'))<a href="{{ route('admin.map.index') }}">Buka Peta Penuh</a> · @endif Basemap © OpenStreetMap contributors.</p>
        </section>

        <section class="lc-panel lc-rise" style="--d:140ms" aria-label="{{ $petugasLapangan ? 'Laporan Cakupan Saya' : 'Laporan masuk' }}">
            <div class="lc-panel-head">
                <div>
                    @if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS && ! auth('admin')->user()?->isSuperAdmin())
                    <h2>Laporan Cakupan Saya</h2>
                    <p class="lc-panel-note">Laporan diteruskan/selesai terbaru, mendesak dulu</p>
                    @else
                    <h2>Laporan Masuk</h2>
                    <p class="lc-panel-note">Laporan terbaru, mendesak dulu</p>
                    @endif
                </div>
            </div>

            @include('partials.admin-filter', ['filterAction' => route('admin.dashboard'), 'searchLabel' => 'Cari laporan', 'daftarSubset' => true])

            {{-- Hunt 27 C-r09: hitungan + label tautan mengikuti filter aktif. --}}
            @php $filterDashboardAktif = ! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['category_id']) || ! empty($filters['district_id'] ?? null); @endphp
            <p class="lc-count">Menampilkan <b>{{ $reports->count() }}</b> laporan{{ $filterDashboardAktif ? ' yang cocok dengan filter ini' : ' terbaru' }} (maksimal {{ $batasDaftarDashboard }}, mendesak dulu)</p>

            @if ($reports->isEmpty())
                {{-- H20-r22: bedakan kosong total vs filter tanpa hasil. --}}
                @if (! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['category_id']) || ! empty($filters['district_id'] ?? null))
                    <p class="empty-state">Tidak ada laporan yang cocok dengan filter ini{{ $petugasLapangan ? ' dalam cakupan Anda (diteruskan/selesai)' : '' }}.</p>
                @else
                    {{-- Hunt 26 C-r03: kosong daftar menyebut pengecualian/cakupan. --}}
                    <p class="empty-state">Belum ada laporan yang tampil di daftar ini (laporan yang disembunyikan tidak termasuk daftar ini{{ $petugasLapangan ? '; cakupan Anda hanya laporan diteruskan/selesai' : '' }}).</p>
                @endif
            @else
                <ul class="lc-report-list">
                    @foreach ($reports as $report)
                        <li class="lc-report-card">
                            <div class="lc-report-top">
                                <span class="track-code">{{ $report->tracking_code }}</span>
                                <span class="lc-kind-badge lc-kind-badge--laporan">Laporan</span>
                                <span class="lc-report-time" title="{{ $report->created_at->translatedFormat('d F Y, H:i') }} WIB">{{ $report->created_at->diffForHumans() }}</span>
                                @include('partials.report-hide-button', ['report' => $report])
                            </div>
                            <h3 class="lc-report-title">
                                <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">{{ $report->title }}</a>
                            </h3>
                            <p class="lc-report-meta">
                                {{ $report->district?->name ?? '—' }}@if ($report->village), {{ $report->village->name }}@endif
                            </p>
                            <p class="lc-report-desc">{{ \Illuminate\Support\Str::limit($report->description, 140) }}</p>
                            @include('partials.report-chips', ['report' => $report, 'statusLabels' => $statusLabels])
                            <div class="lc-report-foot">
                                <span>{{ $report->namaPelaporUntuk(auth('admin')->user()) }} · {{ $report->waTersamarUntuk(auth('admin')->user()) }}</span>
                                <span>{{ $report->supports_count }} dukungan</span>
                                <a href="{{ route('admin.reports.show', ['report' => $report->id]) }}">Buka Detail</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="lc-more"><a href="{{ route('admin.reports.index') }}{{ ! empty($filterQuery) ? '?'.$filterQuery : '' }}">{{ $filterDashboardAktif ? 'Lihat Laporan dengan Filter Ini' : ($petugasLapangan ? 'Lihat Laporan Cakupan Saya' : 'Lihat Semua Laporan') }}</a></p>
        </section>
    </div>

    <aside class="lc-panel lc-footnote lc-rise" style="--d:200ms">
        {{-- Hunt 26 C-r01: footnote mengikuti cakupan Petugas. --}}
        <b>Cara kerja Dashboard ini:</b> @if ($petugasLapangan) laporan dalam cakupan Anda (diteruskan/selesai) tampil sebagai pin di peta dan masuk daftar laporan (maksimal {{ $batasDaftarDashboard }} yang ditampilkan di sini, mendesak dulu — laporan diteruskan/selesai yang baru belum tentu tampil di daftar ini; kecuali yang disembunyikan, dan laporan tanpa jangkar lokasi yang valid tidak mendapat pin). @else laporan warga tampil sebagai pin di peta dan masuk daftar laporan (maksimal {{ $batasDaftarDashboard }} yang ditampilkan di sini, mendesak dulu — laporan baru belum tentu tampil di daftar ini; kecuali yang disembunyikan, laporan ditolak tampil sebagai pin abu-abu, dan laporan tanpa jangkar lokasi yang valid tidak mendapat pin). @endif
        @if (filled(config('services.gemini.key')))
            Sistem analisis membaca judul dan isi laporan, lalu memberi saran kategori, urgensi, dan dinas tujuan; bila analisis belum jalan atau gagal, saran itu bisa belum ada.
        @else
            Sistem analisis berjalan dalam <b>Mode Aturan</b> (aturan kata kunci, tanpa kunci Gemini): ia memberi saran kategori, urgensi, dan dinas tujuan dari kata kunci laporan; bila analisis belum jalan atau gagal, saran itu bisa belum ada.
        @endif
        Staf tetap memeriksa foto, isi, dan lokasi sendiri, lalu memutuskan.
        @if (auth('admin')->user()?->boleh('laporan.kelola'))
            Buka laporan dari peta atau daftar, periksa saran analisisnya, lalu tekan <b>Teruskan Sekarang</b> bila lolos — status dan pin berubah seketika.
        @elseif (auth('admin')->user()?->boleh('laporan.selesai'))
            Peran Anda menindaklanjuti laporan yang sudah diteruskan dan dapat menandainya selesai; meneruskan laporan adalah tugas Admin/Moderator.
        @else
            Peran Anda hanya melihat — meneruskan laporan adalah tugas Admin/Moderator.
        @endif
    </aside>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-map.js') }}?v={{ filemtime(public_path('js/admin-map.js')) }}" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}">
        document.addEventListener('DOMContentLoaded', function () {
            if (window.LampungCareAdminMap) {
                window.LampungCareAdminMap.init({
                    el: document.getElementById('lc-map-mini'),
                    bgUrl: @json(asset('images/peta-terang.jpg')),
                    markers: @json($markers)
                });
            }
        });
    </script>
@endpush
