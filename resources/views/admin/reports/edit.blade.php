@extends('layouts.admin')

@section('title', 'Ubah Laporan ' . $report->tracking_code . ' — Lampung Care')

@section('content')
    <div class="container">
        <div class="page-head">
            <p><a class="btn btn-secondary js-back" href="{{ route('admin.reports.show', ['report' => $report->id]) }}">← Kembali ke Detail</a></p>
            <p class="breadcrumb"><a href="{{ route('admin.dashboard') }}">Dashboard Admin</a> <span aria-hidden="true">/</span> Ubah Laporan</p>
            <h1>{{ $report->title }}</h1>
            <p>Kode lacak: <span class="track-code">{{ $report->tracking_code }}</span> &middot; {{ $report->category?->name ?? '—' }} &middot; {{ $report->district?->name }}@if ($report->village), {{ $report->village->name }}@endif</p>
        </div>

        <section class="section lc-rise" style="--d:0ms">
            @if ($errors->any())
                <div class="flash flash-rejected" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="admin-edit-grid">
                <form class="form-card" method="POST" action="{{ route('admin.reports.update', ['report' => $report->id]) }}">
                    @csrf
                    @method('PUT')
                    {{-- H20-r09: token versi isi wajib (anti timpa edit bersamaan). --}}
                    <input type="hidden" name="versi_laporan" value="{{ \App\Http\Controllers\AdminController::versiLaporan($report) }}">
                    <h2>Status &amp; Narasi</h2>
                    @php $laporanFinal = in_array($report->status, ['selesai', 'ditolak'], true); @endphp
                    @if ($laporanFinal)
                        {{-- Hunt 25 C-r01: laporan final tidak menawarkan edit
                             yang pasti ditolak server. --}}
                        <p class="hint" role="note">Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya — form di bawah hanya untuk dilihat.</p>
                    @endif

                    <div class="form-field">
                        <label for="status">Status laporan</label>
                        <select id="status" name="status" required @disabled($laporanFinal)>
                            @foreach ($statusLabels as $value => $label)
                                <option value="{{ $value }}" @selected(old('status', $report->status) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="hint">Status hanya berubah lewat aksi admin — tidak ada klaim tindak lanjut otomatis.</p>
                    </div>

                    <div class="form-field">
                        <label for="urgency">Tingkat urgensi</label>
                        <select id="urgency" name="urgency" required @disabled($laporanFinal)>
                            @foreach ($urgencyLabels as $value => $label)
                                <option value="{{ $value }}" @selected(old('urgency', $report->urgencyOrDefault()) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="is_darurat">
                            <input type="hidden" name="is_darurat" value="0">
                            {{-- Hunt 26 C-S1: @disabled/@checked di luar nilai atribut. --}}
                            <input type="checkbox" id="is_darurat" name="is_darurat" value="1" @disabled($laporanFinal) @checked(old('is_darurat', $report->is_darurat))>
                            Laporan Darurat
                        </label>
                        <p class="hint">Bila dicentang, laporan ditandai merah, diprioritaskan, dan urgensinya menjadi "Tinggi".</p>
                    </div>

                    <div class="form-field">
                        <label for="institution_id">Dinas tujuan</label>
                        <select id="institution_id" name="institution_id" @disabled($laporanFinal)>
                            <option value="" @selected(old('institution_id', $report->institution_id) === null || old('institution_id', $report->institution_id) === '')>— Ikuti otomatis —</option>
                            @foreach ($institutions as $institution)
                                <option value="{{ $institution->id }}" @selected((int) old('institution_id', $report->institution_id ?? 0) === (int) $institution->id)>{{ $institution->name }}</option>
                            @endforeach
                        </select>
                        {{-- H20-r10: saran info saja; kosong = otomatis (null). --}}
                        <p class="hint">Saran otomatis: <b>{{ $report->dinasSaranOtomatis()?->name ?? 'belum ada — pilih manual bila meneruskan' }}</b>. Bila dikosongkan ("Ikuti otomatis"), pilihan manual yang tersimpan dihapus dan dinas mengikuti saran otomatis.</p>
                    </div>

                    <div class="form-field">
                        <label for="note">Catatan untuk riwayat status</label>
                        <input type="text" id="note" name="note" @disabled($laporanFinal) value="{{ old('note') }}" maxlength="500" placeholder="Mis. diteruskan ke Dinas PUPR">
                        <p class="hint">Wajib diisi bila status diubah menjadi &quot;Ditolak&quot; atau melompati tahap (mis. langsung ke &quot;Selesai&quot;) — catatan itu yang dilihat pelapor di halaman lacak, dan alasan lompat tahap juga tercatat di log audit. Catatan hanya tercatat bila disertai perubahan status/isi laporan — catatan tanpa perubahan lain tidak disimpan.</p>
                    </div>

                    <div class="form-field">
                        <label for="kronologi">Kronologi permasalahan</label>
                        <textarea id="kronologi" name="kronologi" rows="4" maxlength="5000" @disabled($laporanFinal)>{{ old('kronologi', $report->kronologi) }}</textarea>
                    </div>

                    <div class="form-field">
                        <label for="dampak">Dampak terhadap masyarakat</label>
                        <textarea id="dampak" name="dampak" rows="4" maxlength="5000" @disabled($laporanFinal)>{{ old('dampak', $report->dampak) }}</textarea>
                    </div>

                    <div class="form-field">
                        <label for="aspirasi">Aspirasi masyarakat</label>
                        <textarea id="aspirasi" name="aspirasi" rows="4" maxlength="5000" @disabled($laporanFinal)>{{ old('aspirasi', $report->aspirasi) }}</textarea>
                    </div>

                    {{-- Hunt 27 C-r02: edit ke tahap pemeriksaan memicu analisis berkuota bersama. --}}
                    @if ($report->status === 'baru_masuk')
                        <p class="hint">Mengubah status ke &quot;Diperiksa (Analisis)&quot; menjalankan analisis laporan ini dan memakai kuota analisis bersama: maksimal {{ $analisisKuotaMaks }} kali per {{ $analisisKuotaJendela }} per akun untuk laporan ini, bersama dengan tombol Jalankan Ulang Analisis, Kembalikan, dan Setujui.</p>
                    @endunless
                    <button class="btn btn-primary" type="submit" @disabled($laporanFinal)>Simpan Perubahan</button>
                    <a class="btn btn-secondary" href="{{ route('admin.dashboard') }}">Kembali</a>
                </form>

                <div>
                    {{-- Hasil analisis AI (Agen AI Tahap 2, Langkah 5) —
                         partial hanya tampil bila laporan sudah
                         dianalisis. --}}
                    @include('partials.ai-analysis-box')

                    {{-- Hunt 29 C-r5: hint foto hilang hanya untuk foto
                         yang benar-benar tercatat — sentinel
                         placeholder.jpg (laporan contoh/demo), kosong,
                         dan spasi BUKAN foto hilang. Memakai
                         Report::photoPathTercatat() bila tersedia
                         (defensif method_exists; hasil bool maupun
                         path sama-sama diterima), fallback cek manual. --}}
                    @php
                        $hasilFotoTercatat = method_exists($report, 'photoPathTercatat')
                            ? $report->photoPathTercatat()
                            : null;
                        $fotoTercatat = is_bool($hasilFotoTercatat)
                            ? $hasilFotoTercatat
                            : (is_string($hasilFotoTercatat)
                                ? (trim($hasilFotoTercatat) !== '' && trim($hasilFotoTercatat) !== 'placeholder.jpg')
                                : (trim((string) $report->photo_path) !== '' && trim((string) $report->photo_path) !== 'placeholder.jpg'));
                        // Hunt 32 C-r03/A-r01: tiga keadaan foto —
                        // klaim "berkasnya ada" hanya bila 'ada'
                        // terbukti; gangguan storage dan path di
                        // luar reports/ disebut apa adanya.
                        $keadaanFotoLaporan = $report->keadaanFoto();
                        $pathFotoLaporanAman = \App\Services\PhotoStorage::pathFotoAmanUntuk(is_string($report->photo_path) ? $report->photo_path : null, 'reports');
                    @endphp

                    @if (in_array($report->status, ['selesai', 'ditolak'], true))
                        {{-- H20-M6: foto laporan final tidak bisa diganti. --}}
                        <article class="form-card">
                            <h2>Ganti Foto</h2>
                            {{-- Hunt 27 A-r08: foto final juga lewat fotoUrl()
                                 bergerbang, bukan URL storage/ langsung. --}}
                            @if ($keadaanFotoLaporan === 'ada' && $report->fotoUrl())
                                <img src="{{ $report->fotoUrl() }}" alt="Foto laporan saat ini" class="admin-photo-preview" loading="lazy" decoding="async" width="800" height="600">
                            @elseif ($keadaanFotoLaporan === 'tidak_diketahui' && $fotoTercatat)
                                <p class="hint" role="note">Keadaan foto laporan sedang tidak dapat dipastikan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti berkas foto hilang.</p>
                            @elseif ($fotoTercatat && ! $pathFotoLaporanAman)
                                <p class="hint" role="note">Path foto tercatat berada di luar folder foto laporan sehingga tidak ditampilkan — periksa data laporan ini, foto tidak disajikan dari folder lain.</p>
                            @elseif ($keadaanFotoLaporan === 'ada')
                                <p class="hint" role="note">Foto tercatat dan berkasnya ada, tetapi tautan fotonya belum bisa dibuat (kode publik laporan kosong) — foto tidak ditampilkan di sini.</p>
                            @elseif ($fotoTercatat)
                                <p class="hint" role="note">Foto tercatat tetapi berkas tidak ditemukan di penyimpanan — berkas foto laporan ini hilang/rusak, bukan laporan tanpa foto.</p>
                            @endif
                            <p class="hint">Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya.</p>
                        </article>
                    @else
                    <form class="form-card" method="POST" action="{{ route('admin.reports.photo', ['report' => $report->id]) }}" enctype="multipart/form-data">
                        @csrf
                        <h2>Ganti Foto</h2>
                        @if ($keadaanFotoLaporan === 'ada' && $report->fotoUrl())
                            <img src="{{ $report->fotoUrl() }}" alt="Foto laporan saat ini" class="admin-photo-preview" loading="lazy" decoding="async" width="800" height="600">
                        @elseif ($keadaanFotoLaporan === 'tidak_diketahui' && $fotoTercatat)
                            <p class="hint" role="note">Keadaan foto laporan sedang tidak dapat dipastikan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti berkas foto hilang. Muat ulang halaman ini sesudah gangguan berlalu sebelum mengunggah foto pengganti.</p>
                        @elseif ($fotoTercatat && ! $pathFotoLaporanAman)
                            <p class="hint" role="note">Path foto tercatat berada di luar folder foto laporan sehingga tidak ditampilkan — unggah foto pengganti di bawah bila perlu.</p>
                        @elseif ($keadaanFotoLaporan === 'ada')
                            <p class="hint" role="note">Foto tercatat dan berkasnya ada, tetapi tautan fotonya belum bisa dibuat (kode publik laporan kosong) — unggah foto pengganti di bawah bila perlu.</p>
                        @elseif ($fotoTercatat)
                            <p class="hint" role="note">Foto tercatat tetapi berkas tidak ditemukan di penyimpanan — berkas foto laporan ini hilang/rusak, bukan laporan tanpa foto.</p>
                        @endif
                        <div class="form-field">
                            <label for="photo">Foto pengganti (JPG/PNG/WebP, maks 5 MB)</label>
                            <input type="file" id="photo" name="photo" accept=".jpg,.jpeg,.png,.webp" required>
                            <p class="hint">Foto dibersihkan seperti upload publik: di-encode ulang, metadata EXIF (termasuk GPS) dihapus.</p>
                        </div>
                        <button class="btn btn-primary" type="submit">Ganti Foto</button>
                    </form>
                    @endif

                    <article class="form-card">
                        <h2>Riwayat Status</h2>
                        @if ($histories->isEmpty())
                            <p class="empty-state">Belum ada riwayat status.</p>
                        @else
                            <ol class="status-timeline">
                                @foreach ($histories as $history)
                                    <li>
                                        <strong>{{ $statusLabels[$history->status] ?? $history->status }}</strong>
                                        @if ($history->noteUntuk(auth('admin')->user()))
                                            <span> — {{ $history->noteUntuk(auth('admin')->user()) }}</span>
                                        @endif
                                        {{-- H20-r11: pelaku riwayat (snapshot bila akun terhapus). --}}
                                        @if ($history->namaPelaku())
                                            <span> oleh {{ $history->namaPelaku() }}</span>
                                        @endif
                                        <time datetime="{{ $history->created_at->toIso8601String() }}">{{ $history->created_at->translatedFormat('d F Y, H:i') }} WIB</time>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </article>
                </div>
            </div>
        </section>
    </div>
@endsection
