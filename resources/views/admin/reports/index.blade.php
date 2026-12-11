@extends('layouts.admin')

@section('title', 'Laporan — Dashboard Admin Lampung Care')
@section('page-title', 'Laporan')

@section('head-actions')
    <a class="lc-back-btn" href="{{ route('admin.dashboard') }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
        Kembali
    </a>
    <button class="lc-replay-btn" type="button" id="lc-replay-intro">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/><path d="M3 3v5h5"/></svg>
        Replay intro
    </button>
@endsection

@section('content')
    <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Daftar laporan">
        <div class="lc-panel-head">
            <div>
                <h2>Daftar Laporan</h2>
                {{-- Hunt 26 C-r04: urutan Menumpuk tertua dulu, bukan mendesak/terbaru. --}}
                <p class="lc-panel-note">{{ ($menumpuk ?? false) ? 'Tertua dulu (paling lama menunggu)' : 'Mendesak dulu, lalu terbaru' }} · klik judul untuk membuka detail</p>
            </div>
            {{-- H20-M2/M5: ekspor CSV POST + konfirmasi kata sandi;
                 filter saat ini ikut sebagai hidden field (kecuali
                 page) supaya ekspor = yang tampil. --}}
            @if (auth('admin')->user()?->boleh('laporan.ekspor'))
                <form method="POST" action="{{ route('admin.reports.export') }}">
                    @csrf
                    @foreach (request()->except(['page', 'current_password']) as $kunciFilter => $nilaiFilter)
                        @if (is_scalar($nilaiFilter))
                            <input type="hidden" name="{{ $kunciFilter }}" value="{{ $nilaiFilter }}">
                        @endif
                    @endforeach
                    <label for="ekspor_current_password">Kata sandi Anda (konfirmasi ekspor)</label>
                    {{-- ZIP #100: tombol mata kolom kata sandi ekspor. --}}
                    <span class="pw-wrap pw-wrap--inline">
                        <input id="ekspor_current_password" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Anda saat ini">
                        <button type="button" class="toggle-pw" data-target="ekspor_current_password" aria-label="Tampilkan kata sandi konfirmasi ekspor" aria-pressed="false">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </span>
                    <button class="btn" type="submit">Unduh CSV</button>
                    @error('current_password')
                        <p class="lc-panel-note" role="alert">{{ $message }}</p>
                    @enderror
                </form>
                {{-- Hint persis per peran (H20-M5). Hunt 29 C-r8 +
                     Hunt 30 C-r07: angka batas/kuota wajib dari
                     konstanta controller, TANPA fallback angka di
                     Blade (salinan kedua bisa drift diam-diam);
                     Moderator juga diberi tahu baris CATATAN
                     terpotong. --}}
                @php
                    $eksporMaksBarisTampil = number_format((int) $eksporMaksBaris, 0, ',', '.');
                    $eksporKuotaMaksTampil = (int) $eksporKuotaMaks;
                    $eksporKuotaJendelaTampil = $eksporKuotaJendela;
                @endphp
                @if (auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_MODERATOR && ! auth('admin')->user()?->isSuperAdmin())
                    {{-- Hunt 26 C-r08: ekspor Moderator dari Menumpuk/antrean pasti kosong. --}}
                    <p class="lc-panel-note">CSV Moderator hanya memuat laporan yang sudah disetujui (diteruskan, selesai, ditolak), tanpa DATA DEMO. Maksimal {{ $eksporMaksBarisTampil }} baris, kuota {{ $eksporKuotaMaksTampil }} kali per {{ $eksporKuotaJendelaTampil }} per akun.</p>
                @else
                    <p class="lc-panel-note">CSV mengikuti filter yang tampil, tanpa DATA DEMO. Maksimal {{ $eksporMaksBarisTampil }} baris, kuota {{ $eksporKuotaMaksTampil }} kali per {{ $eksporKuotaJendelaTampil }} per akun.</p>
                @endif
            @endif
        </div>
        @include('partials.admin-filter', ['filterAction' => route('admin.reports.index'), 'searchLabel' => 'Cari laporan', 'daftarSubset' => true])

        {{-- H10-04: tab Tersembunyi — satu-satunya jalan menemukan
             laporan is_hidden=true lewat UI (pencarian + filter di
             atas ikut jalan di tab ini). --}}
        {{-- ZIP #94: tab Tersembunyi/Menumpuk bukan cakupan Petugas
             Lapangan (daftarnya dibatasi diteruskan/selesai). --}}
        @if (auth('admin')->user()?->peranEfektif() !== \App\Models\User::PERAN_PETUGAS || auth('admin')->user()?->isSuperAdmin())
        <p style="margin:14px 0 0">
            <a class="btn {{ ($showHidden ?? false) ? 'btn-secondary' : '' }}" href="{{ route('admin.reports.index') }}">Semua Laporan (selain tersembunyi)</a>
            <a class="btn {{ ($showHidden ?? false) ? '' : 'btn-secondary' }}" href="{{ route('admin.reports.index', ['hidden' => 1]) }}">Tersembunyi @if (($hiddenCount ?? 0) > 0) ({{ $hiddenCount }}) @endif</a>
            {{-- ZIP #74 (SLA): filter daftar prioritas — hanya laporan
                 menumpuk (biasa &gt; 7 hari, darurat &gt; 3 hari). --}}
            <a class="btn {{ ($menumpuk ?? false) ? '' : 'btn-secondary' }}" href="{{ route('admin.reports.index', ['menumpuk' => 1]) }}">Menumpuk</a>
        </p>
        @endif
        @if ($antrean ?? false)
            {{-- Hunt 27 C-r09: "persis badge" hanya tanpa saringan lain;
                 pencarian/kategori/kecamatan aktif = subset antrean. --}}
            @php $saringanAntreanAktif = ! empty($filters['q'] ?? null) || ! empty($filters['category_id'] ?? null) || ! empty($filters['district_id'] ?? null) || request()->query('district_id'); @endphp
            <p class="lc-panel-note">{{ $saringanAntreanAktif ? 'Menampilkan sebagian antrean pemeriksaan yang cocok dengan pencarian/filter aktif — badge menu Laporan menghitung seluruh antrean, jadi angka badge bisa lebih besar dari daftar ini. Antrean berisi laporan baru masuk, diperiksa, dan menunggu persetujuan (bukan demo, tidak tersembunyi).' : 'Menampilkan antrean pemeriksaan persis seperti badge menu Laporan — laporan baru masuk, diperiksa, dan menunggu persetujuan (bukan demo, tidak tersembunyi).' }} <a href="{{ route('admin.reports.index') }}">Tampilkan Semua Laporan (selain tersembunyi)</a></p>
        @endif
        @if ($menumpuk ?? false)
            <p class="lc-panel-note">Menampilkan hanya laporan menumpuk — laporan yang menunggu terlalu lama (biasa 7 hari atau lebih, darurat 3 hari atau lebih); tidak termasuk laporan contoh (DATA DEMO); laporan yang disembunyikan tetap tampil di daftar ini agar tidak terlupakan. <a href="{{ route('admin.reports.index') }}">Tampilkan Semua Laporan (selain tersembunyi)</a></p>
        @endif
        {{-- R11-16: label "Tersembunyi" mudah disalahartikan sebagai
             hilang dari publik — tegaskan: laporan di tab ini hanya
             disembunyikan dari daftar admin, tetap tampil penuh di
             halaman publik. Perilaku publik TIDAK diubah. --}}
        @if ($showHidden ?? false)
            <p class="lc-panel-note">Tab ini hanya menyembunyikan laporan dari daftar admin; tampilan publik tidak berubah. Tombol X menghapus PERMANEN (wajib kata sandi), jejak audit tetap tersimpan.</p>
        @endif

        @if ($reports->total() > 0)
            <p class="lc-count">Menampilkan <b>{{ $reports->firstItem() }}–{{ $reports->lastItem() }}</b> dari <b>{{ $reports->total() }}</b> laporan</p>
        @endif

        @if ($reports->isEmpty())
            {{-- H20-r22: bedakan kosong total vs filter/tab tanpa hasil.
                 Hunt 26 C-r03: kondisi mencakup mode antrean + cakupan
                 Petugas, dan pesan menyebut definisi daftar ini. --}}
            @php
                $petugasIndex = auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS
                    && ! auth('admin')->user()?->isSuperAdmin();
            @endphp
            @if (! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['category_id']) || ! empty($filters['district_id'] ?? null) || ($showHidden ?? false) || ($menumpuk ?? false) || ($antrean ?? false) || $petugasIndex)
                <p class="empty-state">Tidak ada laporan yang tampil di daftar ini untuk filter/mode ini.@if ($antrean ?? false) Antrean memuat laporan baru masuk, diperiksa, dan menunggu persetujuan, termasuk laporan contoh berlabel DATA DEMO (tidak tersembunyi).@elseif ($menumpuk ?? false) Daftar Menumpuk hanya memuat laporan yang menunggu terlalu lama (bukan laporan contoh (DATA DEMO)).@elseif ($showHidden ?? false) Tab ini hanya memuat laporan yang disembunyikan dari daftar admin.@elseif ($petugasIndex) Cakupan Anda hanya laporan diteruskan/selesai (laporan yang disembunyikan tidak termasuk daftar ini).@else Laporan yang disembunyikan tidak termasuk daftar ini.@endif</p>
            @else
                <p class="empty-state">Belum ada laporan yang tampil di daftar ini (laporan yang disembunyikan tidak termasuk daftar ini).</p>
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
                            {{-- H10-04: di tab Tersembunyi, tiap kartu
                                 punya tombol tampilkan-lagi. --}}
                            @if (($showHidden ?? false) && auth('admin')->user()?->boleh('laporan.kelola'))
                                <form method="POST" action="{{ route('admin.reports.unhide', ['report' => $report->id]) }}" style="display:inline">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm" data-confirm="Tampilkan lagi laporan ini di daftar admin?">Tampilkan lagi</button>
                                </form>
                                {{-- ZIP #88 X tahap 2: di tab Tersembunyi,
                                     X = hapus PERMANEN (endpoint
                                     destroyReport, pola H16-M4: konfirmasi
                                     data-confirm + kata sandi admin).
                                     Kata sandi salah/kosong menampilkan
                                     flash error yang terlihat (layout). --}}
                                @if (auth('admin')->user()?->boleh('laporan.hapus'))
                                <form method="POST" action="{{ route('admin.reports.destroy', ['report' => $report->id]) }}" class="lc-report-delete">
                                    @csrf
                                    @method('DELETE')
                                    <span class="pw-wrap pw-wrap--inline">
                                        <input id="hapus-password-{{ $report->id }}" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi" aria-label="Kata sandi admin untuk menghapus laporan {{ $report->tracking_code }} permanen">
                                        <button type="button" class="toggle-pw" data-target="hapus-password-{{ $report->id }}" aria-label="Tampilkan kata sandi konfirmasi hapus laporan permanen" aria-pressed="false">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </button>
                                    </span>
                                    <button type="submit" class="lc-report-delete-btn" data-confirm="Hapus laporan {{ $report->tracking_code }} PERMANEN? Laporan, foto, dukungan, dan riwayat status ikut terhapus (termasuk dari beranda) dan tidak bisa dikembalikan. Jejak auditnya (kode + judul) tetap tersimpan di Riwayat Audit." aria-label="Hapus laporan {{ $report->tracking_code }} permanen" title="Hapus permanen">&times;</button>
                                </form>
                                @endif
                            @endif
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

            {{ $reports->links() }}
        @endif
    </section>
@endsection
