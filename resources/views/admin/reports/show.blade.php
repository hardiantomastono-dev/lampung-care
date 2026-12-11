@extends('layouts.admin')

@section('title', 'Detail ' . $report->tracking_code . ' — Dashboard Admin Lampung Care')
@section('page-title', 'Detail Laporan')

@section('head-actions')
    <a class="lc-back-btn" href="{{ route('admin.reports.index') }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
        Kembali
    </a>
    {{-- ZIP #73: surat pengantar ke dinas — halaman HTML ramah-cetak,
         dibuka di tab baru supaya detail laporan tidak tertutup. --}}
    {{-- H20-M1: tombol surat hanya Admin/Admin Utama + status sah. --}}
    @if (auth('admin')->user()?->boleh('laporan.surat') && ! $report->isDemoEfektif() && in_array($report->status, ['diteruskan', 'selesai'], true))
    <a class="lc-back-btn" href="{{ route('admin.reports.surat-pengantar', ['report' => $report->id]) }}" target="_blank" rel="noopener">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 13h6"/><path d="M9 17h6"/></svg>
        Surat Pengantar
    </a>
    @endif
@endsection

@section('content')
    {{-- ZIP #94: tombol aksi mengikuti peran (penegakan aslinya
         middleware 'peran' di route — ini hanya tampilan). --}}
    @php
        $stafLogin = auth('admin')->user();
        $bolehKelolaLaporan = $stafLogin?->boleh('laporan.kelola') ?? false;
        $bolehSelesaiLaporan = $stafLogin?->boleh('laporan.selesai') ?? false;
        $bolehHapusLaporan = $stafLogin?->boleh('laporan.hapus') ?? false;
    @endphp
    <p style="margin:0 0 18px"><a class="btn btn-secondary" href="{{ route('admin.reports.index') }}">← Kembali ke Laporan</a></p>
    <p class="lc-page-sub"><a href="{{ route('admin.reports.index') }}">Laporan</a> / {{ $report->tracking_code }}</p>

    {{-- H10-04: laporan tersembunyi bisa dikembalikan dari detailnya.
         R11-16: tegaskan di sini juga — disembunyikan dari daftar
         admin saja, tetap tampil di halaman publik. --}}
    @if ($report->is_hidden)
        <div class="flash flash-rejected" role="status" style="margin-bottom:18px">
            Laporan ini disembunyikan dari daftar admin; tampilan publik tidak berubah.
            @if ($bolehKelolaLaporan)
            <form method="POST" action="{{ route('admin.reports.unhide', ['report' => $report->id]) }}" style="display:inline;margin-left:8px">
                @csrf
                <button class="btn btn-secondary" type="submit" data-confirm="Tampilkan lagi laporan ini di daftar admin?">Tampilkan lagi di daftar</button>
            </form>
            @endif
        </div>
    @endif

    {{-- ZIP #88 + Hunt 30 C-r12: error kata sandi hapus permanen
         hanya tampil sebagai flash layout sekali (destroyReport
         tidak lagi mengirim error bag current_password — di daftar
         laporan error bag itu menempel di form ekspor CSV dan
         pesannya dobel). Pengecualian current_password di daftar
         ini dipertahankan sebagai pengaman bila aksi lain di
         halaman ini suatu saat mengirim error bag itu. --}}
    @if (collect($errors->messages())->except('current_password')->flatten()->isNotEmpty())
        <div class="flash flash-rejected" role="alert">
            <ul>
                @foreach (collect($errors->messages())->except('current_password')->flatten() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="lc-detail-grid">
        <div>
            {{-- Panel detail utama. --}}
            <section class="lc-panel lc-rise" style="--d:0ms" aria-label="Detail laporan">
                <div class="lc-report-top">
                    <span class="track-code">{{ $report->tracking_code }}</span>
                    @include('partials.status-badge', ['status' => $report->status, 'labels' => $statusLabels])
                    @if ($report->isDemoEfektif())
                        <span class="badge-demo">DATA DEMO</span>
                    @endif
                </div>
                <h2 class="lc-detail-title">{{ $report->title }}</h2>

                {{-- ZIP #68 (Item 2): ringkasan analisis AI di atas (di dalam
                     .lc-detail-grid supaya drawer ikut menampilkannya). --}}
                @include('partials.ai-analysis-summary')

                {{-- Hunt 30 C-r03: gerbang fotoUrl() juga — public_id
                     kosong tidak boleh jadi gambar rusak + figcaption
                     mengklaim ada foto; beri catatan jujur pola form edit.
                     Hunt 32 C-r03/A-r01: tiga keadaan foto — klaim
                     "berkasnya ada"/figcaption hanya bila 'ada'
                     terbukti; 'tidak_diketahui' catatan gangguan
                     storage; path tercatat di luar reports/ disebut
                     apa adanya, bukan dituduh hilang. --}}
                @php
                    $keadaanFotoLaporan = $report->keadaanFoto();
                    $fotoLaporanTercatat = $report->photoPathTercatat();
                    $pathFotoLaporanAman = \App\Services\PhotoStorage::pathFotoAmanUntuk(is_string($report->photo_path) ? $report->photo_path : null, 'reports');
                @endphp
                @if ($keadaanFotoLaporan === 'ada' && $report->fotoUrl())
                    <figure style="margin:0">
                        <img class="lc-detail-photo" decoding="async" width="1200" height="900" src="{{ $report->fotoUrl() }}" alt="Foto laporan {{ $report->tracking_code }}">
                        <figcaption style="font-size:11px;color:var(--lc-ink-3);margin-top:7px">Foto terlampir dari pelapor</figcaption>
                    </figure>
                @elseif ($keadaanFotoLaporan === 'tidak_diketahui' && $fotoLaporanTercatat)
                    <p class="hint" role="note">Keadaan foto laporan sedang tidak dapat dipastikan karena penyimpanan (storage) tidak terbaca — ini gangguan storage, bukan bukti berkas foto hilang.</p>
                @elseif ($fotoLaporanTercatat && ! $pathFotoLaporanAman)
                    <p class="hint" role="note">Path foto tercatat berada di luar folder foto laporan sehingga tidak ditampilkan — periksa data laporan ini, foto tidak disajikan dari folder lain.</p>
                @elseif ($keadaanFotoLaporan === 'ada')
                    <p class="hint" role="note">Foto tercatat dan berkasnya ada, tetapi tautan fotonya belum bisa dibuat (kode publik laporan kosong) — foto tidak ditampilkan di sini.</p>
                @elseif ($fotoLaporanTercatat)
                    <p class="hint" role="note">Foto tercatat tetapi berkas tidak ditemukan di penyimpanan — berkas foto laporan ini hilang/rusak, bukan laporan tanpa foto.</p>
                @else
                    <p class="lc-detail-no-photo">Tidak ada foto</p>
                @endif

                <dl class="lc-detail-facts">
                    <div>
                        <dt>Lokasi Kejadian</dt>
                        <dd>{{ $report->district?->name ?? '—' }}@if ($report->village), {{ $report->village->name }}@endif</dd>
                        {{-- H20-M3: alamat detail hanya peran berhak data pelapor. --}}
                        @if ($report->alamatDetailUntuk($stafLogin))
                            <dd class="lc-detail-sub">{{ $report->alamatDetailUntuk($stafLogin) }}</dd>
                        @endif
                    </div>
                    <div>
                        <dt>Waktu Masuk</dt>
                        <dd>{{ $report->created_at->translatedFormat('l, d F Y, H:i') }} WIB</dd>
                    </div>
                    <div>
                        <dt>Kategori</dt>
                        <dd>{{ $report->category?->name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Urgensi</dt>
                        <dd>{{ $urgencyLabels[$report->urgencyOrDefault()] ?? $report->urgencyOrDefault() }}</dd>
                    </div>
                    <div>
                        <dt>Dukungan</dt>
                        <dd>{{ $report->supports()->count() }} dukungan</dd>
                    </div>
                    <div>
                        <dt>Pelapor</dt>
                        {{-- H20-M3: nama/WA/tombol WA mengikuti hak data
                             pelapor per peran (Pengamat: tanpa nama,
                             WA 2+2, tanpa tombol wa.me). --}}
                        <dd>{{ $report->namaPelaporUntuk($stafLogin) }}</dd>
                        <dd class="lc-detail-sub">{{ $report->waTersamarUntuk($stafLogin) }}</dd>
                        @if ($report->waMeUrlUntuk($stafLogin) !== '')
                            <dd><a class="btn btn-secondary" href="{{ $report->waMeUrlUntuk($stafLogin) }}" target="_blank" rel="noopener noreferrer">Hubungi via WhatsApp</a></dd>
                        @endif
                    </div>
                </dl>

                <div class="lc-detail-body">
                    <h3>Isi Laporan Warga</h3>
                    <p class="lc-isi">{{ $report->description }}</p>
                    @if ($report->kronologi)
                        <h3>Kronologi</h3>
                        <p class="lc-isi">{{ $report->kronologi }}</p>
                    @endif
                    @if ($report->dampak)
                        <h3>Dampak</h3>
                        <p class="lc-isi">{{ $report->dampak }}</p>
                    @endif
                    @if ($report->aspirasi)
                        <h3>Aspirasi</h3>
                        <p class="lc-isi">{{ $report->aspirasi }}</p>
                    @endif
                </div>

                <div class="lc-checklist">
                    <h3>Kelengkapan Berkas</h3>
                    <ul>
                        <li>
                            @if ($report->district_id) <span class="lc-check lc-check--ok" aria-hidden="true">✓</span> @else <span class="lc-check lc-check--no" aria-hidden="true">✗</span> @endif
                            Lokasi terisi
                        </li>
                        <li>
                            {{-- Hunt 32 C-r03: ✓ "Foto ada" hanya bila
                                 terbukti ada; gangguan storage =
                                 tanda tanya + label tidak pasti,
                                 bukan ✓ maupun ✗. --}}
                            @if ($keadaanFotoLaporan === 'ada') <span class="lc-check lc-check--ok" aria-hidden="true">✓</span> Foto ada
                            @elseif ($keadaanFotoLaporan === 'tidak_diketahui') <span class="lc-check" aria-hidden="true">?</span> Foto tidak dapat dipastikan (gangguan penyimpanan)
                            @else <span class="lc-check lc-check--no" aria-hidden="true">✗</span> Foto ada @endif
                        </li>
                        <li>
                            @if (mb_strlen($report->description ?? '') >= 50) <span class="lc-check lc-check--ok" aria-hidden="true">✓</span> @else <span class="lc-check lc-check--no" aria-hidden="true">✗</span> @endif
                            Deskripsi ≥ 50 karakter ({{ mb_strlen($report->description ?? '') }} karakter)
                        </li>
                    </ul>
                </div>
            </section>

            {{-- Hasil analisis AI (Agen AI Tahap 2, Langkah 5) — partial
                 hanya tampil bila laporan sudah dianalisis. --}}
            @include('partials.ai-analysis-box')

            {{-- Riwayat status. --}}
            <section class="lc-panel lc-rise" style="--d:140ms" aria-label="Riwayat status">
                <h2>Riwayat Status</h2>
                @if ($histories->isEmpty())
                    <p class="empty-state">Belum ada riwayat status.</p>
                @else
                    <ol class="status-timeline">
                        @foreach ($histories as $history)
                            <li>
                                <strong>{{ $statusLabels[$history->status] ?? $history->status }}</strong>
                                @if ($history->noteUntuk($stafLogin))
                                    <span> — {{ $history->noteUntuk($stafLogin) }}</span>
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
            </section>
        </div>

        <div>
            {{-- Dinas tujuan (terisi otomatis dari bidang) — gaya .dinas-box preview. --}}
            <section class="lc-panel lc-rise" style="--d:60ms" aria-label="Dinas tujuan">
                <div class="lc-dinas-box">
                    {{-- H16-r38: label dinamis — "Terisi Otomatis dari
                         Bidang" hanya bila memang ada dinas otomatis;
                         bila tidak, judulnya "Dinas Tujuan" saja. --}}
                    {{-- H19-M6: nama dinas = dinas EFEKTIF (manual/
                         ditetapkan > saran AI > kategori), sama
                         seperti surat pengantar + CSV. --}}
                    <label>{{ $effectiveInstitution && ! $report->institution && ! $report->aiCategory?->institution ? 'Dinas Tujuan — Terisi Otomatis dari Bidang' : 'Dinas Tujuan' }}</label>
                    <p class="lc-dinas-flow">Bidang <b>{{ $report->category?->name ?? '—' }}</b> <span class="lc-arrow">→</span> diteruskan ke</p>
                    <p class="lc-dinas-name">{{ $effectiveInstitution?->name ?? '— (belum ada dinas tujuan — pilih manual di bawah)' }}</p>
                    {{-- H18-r14: badge "Otomatis" + note "Sistem mengisi
                         dinas dari bidang laporan" HANYA bila memang ada
                         dinas otomatis dari bidang ($autoInstitution).
                         Bila tidak ada dinas efektif sama sekali
                         (bukan dari bidang, bukan saran AI, bukan yang
                         ditetapkan), tampilkan "Dinas belum terisi
                         otomatis — pilih manual" — sebelumnya kartu ini
                         mengklaim "Otomatis" sambil label di atasnya
                         berkata kategori ini tidak punya dinas otomatis. --}}
                    @if ($autoInstitution && ! $report->institution && ! $report->aiCategory?->institution)
                        <span class="lc-auto-badge">Otomatis · Periksa Sebelum Teruskan</span>
                    @endif
                    @if ($report->institution)
                        <p class="lc-dinas-note">Dinas yang sedang ditetapkan: {{ $report->institution->name }}</p>
                    @elseif ($report->aiCategory?->institution)
                        <p class="lc-dinas-note">Dinas mengikuti saran analisis: {{ $report->aiCategory->institution->name }}</p>
                    @endif
                    @if ($autoInstitution && ! $report->institution && ! $report->aiCategory?->institution)
                        <p class="lc-dinas-note">Sistem mengisi dinas dari bidang laporan.</p>
                    @elseif ($effectiveInstitution === null)
                        <p class="lc-dinas-note">Dinas belum terisi otomatis — pilih manual.</p>
                    @endif
                    @if ($report->status === 'menunggu_admin' && ! $report->isDemoEfektif())
                        <p class="lc-dinas-note">Bila bidangnya keliru, ganti dinasnya di daftar di bawah, lalu klik Teruskan Sekarang.</p>
                    @endif

                    {{-- Hunt 24 C-S2: server menolak setujui/teruskan laporan
                         demo — jangan tawarkan form aktifnya; tombol
                         nonaktif + hint, pola tombol Dukung publik. --}}
                    @if ($report->status === 'menunggu_admin' && $bolehKelolaLaporan && $report->isDemoEfektif())
                        <button class="lc-btn-forward" type="button" disabled style="margin-top:13px">Teruskan Sekarang</button>
                        <p class="lc-dinas-note">Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.</p>
                    @endif

                    @if ($report->status === 'menunggu_admin' && $bolehKelolaLaporan && ! $report->isDemoEfektif())
                        {{-- S-08: kategori tanpa dinas otomatis (mis. "Lainnya") +
                             belum ada dinas yang ditetapkan → dinas tujuan
                             WAJIB dipilih manual (required); server menolak
                             penerusan tanpa dinas (lihat approveReport).
                             H16-r13: saran AI ikut dihitung — urutan server
                             manual > saran AI > ditetapkan > otomatis
                             kategori — jadi bila aiCategory punya
                             instansi, pilih manual TIDAK wajib. --}}
                        @php($wajibPilihDinas = $effectiveInstitution === null)
                        <form method="POST" action="{{ route('admin.reports.approve', ['report' => $report->id]) }}" style="margin:13px 0 0">
                            @csrf
                            {{-- H12-M1: guard idempotensi approve — server menolak
                                 bila status segar ≠ dari_status (laporan sudah
                                 berubah — muat ulang). --}}
                            <input type="hidden" name="dari_status" value="{{ $report->status }}">
                            <div class="form-field" style="margin:0">
                                <label for="institution_id" style="color:#7a5c00">Dinas tujuan{{ $wajibPilihDinas ? ' *' : '' }}</label>
                                <select id="institution_id" name="institution_id"@if ($wajibPilihDinas) required @endif>
                                    <option value="">— Ikuti otomatis —</option>
                                    @foreach ($institutions as $institution)
                                        {{-- H20-r10: preselect HANYA pilihan
                                             manual tersimpan (institution_id);
                                             saran otomatis tidak dibekukan —
                                             default kosong "Ikuti otomatis". --}}
                                        <option value="{{ $institution->id }}" @selected((int) old('institution_id', $report->institution_id ?? 0) === (int) $institution->id)>{{ $institution->name }}</option>
                                    @endforeach
                                </select>
                                @if ($wajibPilihDinas)
                                    <p class="hint" style="color:#92400e; font-weight:700">Kategori laporan ini tidak punya dinas otomatis — dinas tujuan wajib dipilih secara manual sebelum diteruskan.</p>
                                @else
                                    <p class="hint">Saran otomatis: <b>{{ $report->dinasSaranOtomatis()?->name ?? '—' }}</b>. Kosongkan ("Ikuti otomatis") untuk mengikuti saran itu tanpa menyimpannya sebagai pilihan manual; pilih dinas lain hanya bila ingin menetapkan manual. Mengosongkan pilihan manual yang tersimpan mengembalikannya ke otomatis.</p>
                                @endif
                                @error('institution_id')
                                    <p class="hint" style="color:#b91c1c; font-weight:700">{{ $message }}</p>
                                @enderror
                            </div>
                            <button class="lc-btn-forward" type="submit" style="margin-top:13px">Teruskan Sekarang</button>
                        </form>
                    @endif
                </div>
            </section>

            {{-- Aksi verifikasi. --}}
            <section class="lc-panel lc-rise" style="--d:120ms" aria-label="Aksi verifikasi">
                <h2>Aksi</h2>

                @if ($bolehKelolaLaporan && $report->isDemoEfektif() && in_array($report->status, ['baru_masuk', 'diperiksa_ai'], true))
                    <button class="lc-btn-forward" type="button" disabled>Setujui</button>
                    <p class="lc-note">Laporan contoh (DATA DEMO) tidak dapat disetujui atau diteruskan.</p>
                @endif

                @if ($bolehKelolaLaporan && ! $report->isDemoEfektif() && in_array($report->status, ['baru_masuk', 'diperiksa_ai'], true))
                    <form method="POST" action="{{ route('admin.reports.approve', ['report' => $report->id]) }}">
                        @csrf
                        {{-- H12-M1: guard idempotensi approve (lihat form di atas). --}}
                        <input type="hidden" name="dari_status" value="{{ $report->status }}">
                        <button class="lc-btn-forward" type="submit">Setujui</button>
                        @if ($report->status === 'baru_masuk')
                        {{-- Hunt 27 C-r02: kuota analisis BERSAMA diumumkan di pemicu. --}}
                        <p class="lc-note">Menyetujui menjalankan analisis laporan ini. Analisis dari Setujui, Kembalikan, edit ke tahap pemeriksaan, dan tombol analisis ulang memakai kuota bersama yang sama: maksimal {{ $analisisKuotaMaks }} kali per {{ $analisisKuotaJendela }} per akun untuk laporan ini.</p>
                        @endif
                    </form>
                @endif

                {{-- Agen AI Tahap 2 (Langkah 4): jalankan ulang analisis —
                     hanya selama laporan masih di tahap analisis.
                     H12-M3: tombol tampil JUGA untuk status
                     diperiksa_ai (sebelumnya hanya baru_masuk /
                     menunggu_admin — padahal returnReport /
                     approveReport bisa menaruh laporan di diperiksa_ai
                     tanpa analisis apa pun berjalan, dan tombol
                     untuk menjalankan analisisnya tidak ada).
                     H12-M2: data-confirm (konfirmasi dulu, pola
                     admin.js) — tombol TIDAK diberi atribut disabled
                     statis (tombol disabled tidak bisa diklik sama
                     sekali); cegah-kirim-ganda sudah ditangani
                     admin.js yang menonaktifkan tombol submit form
                     /admin/laporan/* sesudah terkirim. --}}
                @if ($bolehKelolaLaporan && in_array($report->status, ['baru_masuk', 'diperiksa_ai', 'menunggu_admin'], true))
                    <form method="POST" action="{{ route('admin.reports.reanalyze', ['report' => $report->id]) }}">
                        @csrf
                        {{-- H16-M7: konfirmasi sadar-mode — ai_mode null
                             (belum pernah dianalisis) tidak boleh
                             mengklaim "AI": tanpa kunci Gemini analisis
                             berjalan Mode Aturan (lihat $adaKunciGemini
                             dari controller). --}}
                        <button class="lc-btn-ghost" type="submit" data-confirm="Jalankan ulang analisis{{ $report->ai_mode === 'aturan' ? ' (Mode Aturan)' : ($report->ai_mode === 'gemini' ? ' AI' : (($adaKunciGemini ?? false) ? ' AI' : ' (Mode Aturan)')) }} untuk laporan ini? Bila berhasil, hasilnya mengganti analisis sebelumnya (bila ada). Percobaan yang gagal ikut terhitung dalam batas {{ $analisisKuotaMaks }} kali per {{ $analisisKuotaJendela }} per akun untuk laporan ini — batas itu bersama dengan analisis dari Kembalikan, edit ke tahap pemeriksaan, dan Setujui.">Jalankan Ulang Analisis</button>
                        {{-- Hunt 26 C-r07 + Hunt 27 C-r02: kuota BERSAMA diumumkan. --}}
                        <p class="lc-note">Maksimal {{ $analisisKuotaMaks }} kali per {{ $analisisKuotaJendela }} per akun untuk laporan ini; percobaan yang gagal ikut terhitung. Kuota ini bersama dengan analisis yang dipicu Kembalikan, edit ke tahap pemeriksaan, dan Setujui — pemicu mana pun mengurangi sisa yang sama.</p>
                    </form>
                @endif

                @if ($bolehSelesaiLaporan && $report->isDemoEfektif() && $report->status === 'diteruskan')
                    <button class="lc-btn-forward" type="button" disabled>Tandai Selesai</button>
                    <p class="lc-note">Laporan contoh (DATA DEMO) tidak dapat ditandai selesai.</p>
                @endif

                @if ($bolehSelesaiLaporan && ! $report->isDemoEfektif() && $report->status === 'diteruskan')
                    <form method="POST" action="{{ route('admin.reports.complete', ['report' => $report->id]) }}">
                        @csrf
                        <button class="lc-btn-forward" type="submit">Tandai Selesai</button>
                    </form>
                    <p class="lc-note">Klik bila dinas terkait sudah memperbaiki masalah — status berubah menjadi Selesai dan terlihat di Riwayat Status (admin + warga lewat lacak).</p>
                @endif

                @if ($bolehKelolaLaporan && in_array($report->status, ['menunggu_admin', 'diteruskan'], true))
                    <form method="POST" action="{{ route('admin.reports.return', ['report' => $report->id]) }}">
                        @csrf
                        {{-- H18-r01: pengembalian dari 'diteruskan' wajib
                             disertai alasan (min 10 karakter) — surat
                             pengantar mungkin sudah dicetak. Peringatan
                             + kolom alasan hanya tampil bila status saat
                             ini diteruskan; dari menunggu_admin form
                             tetap tombol saja seperti sebelumnya. --}}
                        @if ($report->status === 'diteruskan')
                            <p class="lc-note" role="alert"><strong>Perhatian:</strong> Surat pengantar mungkin sudah dicetak. Pengembalian laporan yang sudah diteruskan wajib disertai alasan. Alasan bersifat internal admin — tidak ditampilkan ke warga.</p>
                            <div class="form-field">
                                <label for="alasan-kembali">Alasan pengembalian</label>
                                <textarea id="alasan-kembali" name="alasan" rows="3" required minlength="10" maxlength="500" placeholder="Alasan pengembalian (minimal 10 karakter)…">{{ old('alasan') }}</textarea>
                                @error('alasan')
                                    <p class="lc-field-error">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                        <button class="lc-btn-ghost" type="submit">Kembalikan ke Pemeriksaan</button>
                        {{-- Hunt 27 C-r02: kuota analisis BERSAMA diumumkan di pemicu. --}}
                        <p class="lc-note">Mengembalikan laporan menjalankan analisis lagi dan memakai kuota analisis bersama: maksimal {{ $analisisKuotaMaks }} kali per {{ $analisisKuotaJendela }} per akun untuk laporan ini, bersama dengan tombol analisis ulang, edit ke tahap pemeriksaan, dan Setujui.</p>
                    </form>
                @endif

                {{-- H18-M1: form Tolak DISEMBUNYIKAN bila laporan sudah
                     'diteruskan' — penolakan dari diteruskan dilarang
                     (H17-r04/H18-M1, surat pengantar mungkin sudah
                     dicetak); sebelumnya form ini tampil dan admin
                     selalu mendapat error sesudah mengisi alasan. --}}
                @if ($report->status === 'diteruskan')
                    <p class="lc-note">Laporan yang sudah diteruskan tidak bisa ditolak lagi — surat pengantar mungkin sudah dicetak dan tidak bisa ditarik kembali.</p>
                @endif

                @if ($bolehKelolaLaporan && ! in_array($report->status, ['selesai', 'ditolak', 'diteruskan'], true))
                    <form method="POST" action="{{ route('admin.reports.reject', ['report' => $report->id]) }}">
                        @csrf
                        <div class="form-field">
                            <label for="alasan">Alasan penolakan</label>
                            <textarea id="alasan" name="alasan" rows="3" required minlength="10" maxlength="500" placeholder="Alasan penolakan (minimal 10 karakter)…">{{ old('alasan') }}</textarea>
                            @error('alasan')
                                <p class="lc-field-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <button class="btn btn-danger lc-btn-block" type="submit">Tolak</button>
                    </form>
                @endif

                @if ($bolehKelolaLaporan)
                    <p class="lc-actions-link"><a class="lc-btn-ghost" href="{{ route('admin.reports.edit', ['report' => $report->id]) }}">Ubah</a></p>
                @endif
                @if (! $bolehKelolaLaporan && ! $bolehSelesaiLaporan && ! $bolehHapusLaporan)
                    <p class="lc-note">Peran {{ $stafLogin?->labelPeran() }} hanya bisa melihat laporan ini, tanpa mengubah apa pun.</p>
                @endif
                {{-- H20-M12: Petugas pada laporan selesai — panel Aksi
                     tidak kosong tanpa catatan. --}}
                @if ($bolehSelesaiLaporan && ! $bolehKelolaLaporan && ! $bolehHapusLaporan && $report->status === 'selesai')
                    <p class="lc-note">Laporan ini sudah selesai — peran {{ $stafLogin?->labelPeran() }} hanya bisa melihatnya, tanpa mengubah apa pun.</p>
                @endif
                @if (! $report->isDemoEfektif() && ! in_array($report->status, ['selesai', 'ditolak'], true))
                    <p class="lc-note" style="text-align:center">Sesudah diteruskan, status berubah menjadi Diteruskan dan warga dapat melacaknya dengan kode lacak di atas.</p>
                @endif

                {{-- H13 (ZIP #69): hapus laporan PERMANEN — baris
                     laporan + foto + dukungan + riwayat status ikut
                     terhapus dan tidak bisa dikembalikan. BEDA dengan
                     tombol X "Sembunyikan" (hanya menyembunyikan dari
                     daftar admin; laporan tetap tampil publik).
                     Konfirmasi dulu (data-confirm, pola admin.js)
                     sebelum form DELETE terkirim. TANPA inline style
                     (CSP: style inline harus punya hash di
                     style-src-attr — lihat CspStyleSrcAttrTest). --}}
                @if ($bolehHapusLaporan)
                <hr>
                <p class="lc-note"><strong>Zona berbahaya — hapus tidak bisa dibatalkan</strong></p>
                <form method="POST" action="{{ route('admin.reports.destroy', ['report' => $report->id]) }}">
                    @csrf
                    @method('DELETE')
                    {{-- H16-M4: hapus permanen wajib konfirmasi kata
                         sandi admin (validasi current_password di
                         destroyReport). --}}
                    <div class="form-field form-field--jarak-bawah">
                        <label for="hapus_current_password">Kata sandi admin (konfirmasi hapus permanen)</label>
                        <div class="pw-wrap">
                            <input id="hapus_current_password" type="password" name="current_password" required autocomplete="new-password" placeholder="Kata sandi Anda saat ini">
                            <button type="button" class="toggle-pw" data-target="hapus_current_password" aria-label="Tampilkan kata sandi konfirmasi hapus laporan permanen" aria-pressed="false">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                        {{-- Hunt 30 C-r12: tanpa @error di sini —
                             kegagalan kata sandi hapus tampil sekali
                             sebagai flash layout (destroyReport). --}}
                    </div>
                    <button class="btn btn-danger lc-btn-block" type="submit" data-confirm="Hapus laporan {{ $report->tracking_code }} PERMANEN? Laporan, foto, dukungan, dan riwayat status ikut terhapus dan tidak bisa dikembalikan. Jejak auditnya (kode + judul) tetap tersimpan di Riwayat Audit.">Hapus Laporan Permanen</button>
                </form>
                @endif
            </section>
        </div>
    </div>
@endsection
