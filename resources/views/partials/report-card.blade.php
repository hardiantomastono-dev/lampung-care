{{-- Kartu laporan ala preview (.card): foto, pil status, judul, lokasi,
     tanggal, "Dinas tujuan: ...", pelacak 6 tahap, tombol
     Bagikan ke WhatsApp. Dipakai beranda + daftar Permasalahan +
     Riwayat Saya.
     $report, $statusLabels wajib; $tampilkanDeskripsi dan $detailRoute
     opsional ($detailRoute default 'reports.show' — Riwayat Saya
     mengoper 'riwayat.show' supaya kartu menaut ke detail Riwayat).
     $tampilkanKontenPenuh opsional (hanya Riwayat Saya = true):
     pemilik terverifikasi tetap melihat judul + deskripsi aslinya.
     Akarnya <article> (BUKAN <a>) supaya tombol WA — yang juga <a> —
     tidak bersarang di dalam tautan kartu (HTML tidak valid).
     Foto + judul masing-masing menaut ke halaman detail.
     Pelacak memakai Report::displayStages() untuk bilah 6 tahap dan
     Report::stageInfo() untuk teks "Tahap X dari 6" — SATU sumber
     dengan halaman Lacak (bukan lagi hitungan manual di Blade).
     Kode lacak TIDAK tampil di kartu publik: tidak di data-q, tidak
     di teks bagikan WA (tautan detail memakai public_id karena route
     reports.show berbasis {public_id} — B9). Pengecualian: kartu di
     Riwayat Saya ($detailRoute 'riwayat.show') menaut dengan kode
     lacak — itu halaman milik pelapor sendiri sesudah verifikasi
     kode+WA, jadi kodenya memang sudah diketahui pelapor. --}}
@php
    $namaKecamatan = $report->district?->name ?? '—';
    // Nama kecamatan berasal dari tabel districts (seed
    // wilayah-lampung-timur.json): tidak ada kecamatan bernama
    // 'Metro' — yang ada 'Metro Kibang' — jadi tidak ada cabang
    // khusus; nama tampil apa adanya + ', Lampung Timur'.
    $lokasiKartu = $namaKecamatan . ', Lampung Timur';
    $teksDukungan = isset($report->supports_count) && $report->supports_count > 0 ? ' · ' . $report->supports_count . ' dukungan' : '';
    $labelStatus = $statusLabels[$report->status] ?? $report->status;
    // H20-M11: sesudah diteruskan/selesai tampilkan dinas EFEKTIF
    // (sama seperti surat/CSV/admin); sebelumnya label netral —
    // dinas belum diputuskan admin.
    $namaInstansi = in_array($report->status, ['diteruskan', 'selesai'], true)
        ? ($report->dinasEfektif()?->name ?? 'Menunggu penentuan admin')
        : 'Ditentukan sesudah verifikasi';
    $detailRoute = $detailRoute ?? 'reports.show';
    // Tautan detail: halaman publik memakai public_id (B9 — jangan
    // pernah memakai tracking_code di sini); hanya Riwayat Saya
    // (riwayat.show, milik pelapor terverifikasi) yang memakai kode.
    // Hunt 30 C-r03 (ditemukan tes regresi): public_id kosong dulu
    // membuat route() melempar dan SELURUH daftar 500, bukan hanya
    // gambar rusak.
    // Hunt 31 C-S1: kartu tanpa public_id dirender TANPA tautan
    // detail sama sekali ($detailUrl null) — bukan tautan ke daftar
    // Permasalahan berlabel/aria-label "Lihat detail" yang
    // menjanjikan detail tetapi mendarat di daftar.
    // Hunt 32 B32-r12: satu definisi public_id kosong
    // (Report::publicIdTerisi) — '0' terisi, ' ' kosong.
    $detailUrl = $detailRoute === 'riwayat.show'
        ? route($detailRoute, ['kode' => $report->tracking_code])
        : ($report->publicIdTerisi()
            ? route($detailRoute, ['public_id' => $report->public_id])
            : null);
    // Enam tahap tampilan — SATU sumber dengan halaman Lacak:
    // displayStages() untuk bilah, stageInfo() untuk teks tahap kini.
    // stageInfo() mengembalikan null untuk status 'ditolak' (kartu
    // menampilkan "Ditolak" tanpa bar tahap).
    $stages = $report->displayStages();
    $infoTahap = $report->stageInfo();
    // H10-10(a): judul laporan yang BELUM disetujui admin ikut
    // DISEMBUNYIKAN dari publik — diganti teks pengganti yang sama
    // dengan deskripsi (keputusan user). $tampilkanKontenPenuh
    // (opsional, hanya Riwayat Saya = true) membiarkan pemilik
    // TERVERIFIKASI tetap melihat judulnya sendiri — pola yang sama
    // dengan partials/track-detail.
    $judulTampil = ($report->kontenPublikDisembunyikan() && empty($tampilkanKontenPenuh ?? false))
        ? \App\Models\Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI
        : $report->title;
    // Teks bagikan WA — format kanonis, SAMA dengan halaman detail
    // (reports/show.blade.php): teks + URL detail laporan. SELALU
    // memakai URL publik (reports.show via public_id), BUKAN
    // $detailUrl: di konteks Riwayat Saya $detailUrl adalah
    // riwayat.show yang mengandung kode lacak — kode itu rahasia dan
    // tidak boleh ikut terkirim ke penerima WA. Judul di teks ini
    // memakai $judulTampil supaya judul tersembunyi tidak bocor
    // lewat bagikan WA (H10-10(a)).
    $teksBagikan = 'Laporan Lampung Care: ' . $judulTampil . ' — ' . $lokasiKartu . '. Status: ' . $labelStatus . '.' . ($report->publicIdTerisi() ? ' ' . route('reports.show', ['public_id' => $report->public_id]) : '');
    $urlBagikan = 'https://wa.me/?text=' . rawurlencode($teksBagikan);
    // Pencarian "Laporan Terverifikasi Terbaru" (data-q): semedan
    // kata-utuh dengan pencarian server /permasalahan (hunt
    // putaran 8 #1 + Hunt 21 r07) — judul + deskripsi +
    // kecamatan + desa + kategori, supaya kata kunci yang sama memberi
    // hasil yang sama di beranda dan di Daftar Permasalahan (tautan
    // "Lihat semua hasil" tidak lagi berbohong).
    // KECUALI deskripsi laporan yang BELUM disetujui admin (opsi 1,
    // 2026-12-07): deskripsi TIDAK boleh bocor lewat atribut ini —
    // kontennya disembunyikan dari publik sampai disetujui
    // (diteruskan).
    // H10-10(a): judul yang disembunyikan juga TIDAK boleh bocor
    // lewat atribut ini — data-q memakai $judulTampil (teks
    // pengganti) bila judul disembunyikan.
    $atributCari = mb_strtolower($judulTampil . ' ' . ($report->kontenPublikDisembunyikan() ? '' : $report->description) . ' ' . $lokasiKartu . ' ' . ($report->village?->name ?? '') . ' ' . ($report->category?->name ?? ''));
@endphp
<article class="card" data-q="{{ $atributCari }}">
    @if ($detailUrl !== null)
    <a class="card-ph" href="{{ $detailUrl }}" aria-label="Lihat detail laporan {{ $judulTampil }}">
    @else
    <div class="card-ph">
    @endif
        @if ($report->kontenPublikDisembunyikan())
            {{-- Opsi 1 (2026-12-07): laporan belum disetujui admin —
                 foto DISEMBUNYIKAN dari publik; tampilkan placeholder
                 netral (inisial kategori) seperti kartu tanpa foto,
                 BUKAN foto aslinya. --}}
            <div class="ph np">{{ mb_substr($report->category?->name ?? '?', 0, 1) }}</div>
        {{-- Hunt 30 C-r03: gerbang fotoUrl() juga — public_id kosong
                 tidak boleh jadi <img src=""> rusak ber-alt.
                 Hunt 32 C-r03: hanya keadaan 'ada' yang terbukti —
                 'tidak_diketahui' (gangguan storage) tampil
                 placeholder netral, bukan img rusak ber-alt
                 mengklaim ada foto. --}}
        @elseif ($report->keadaanFoto() === 'ada' && $report->fotoUrl())
            {{-- ZIP #98 (laporan user 9 Des: area foto kartu kosong
                 polos): foto dirender sebagai <img> (pola yang sama
                 dengan halaman detail), BUKAN background-image lewat
                 <style> inline — bila gambar gagal dimuat, background
                 menyisakan kotak kosong polos tanpa tanda apa pun.
                 Inisial kategori tetap ada di belakang <img>: foto
                 yang berhasil dimuat menutupinya penuh, foto yang
                 gagal menyisakan placeholder berinisial yang terlihat
                 disengaja. H12-r22: tidak ada id numerik di markup
                 foto — URL memakai public_id (fotoUrl()). --}}
            <div class="ph np ph-foto"><span aria-hidden="true">{{ mb_substr($report->category?->name ?? '?', 0, 1) }}</span><img src="{{ $report->fotoUrl() }}" alt="Foto laporan {{ $judulTampil }}" loading="lazy" decoding="async" width="800" height="600"></div>
        @else
            <div class="ph np">{{ mb_substr($report->category?->name ?? '?', 0, 1) }}</div>
        @endif
    @if ($detailUrl !== null)
    </a>
    @else
    </div>
    @endif
    <div class="in">
        @include('partials.status-badge', ['status' => $report->status, 'labels' => $statusLabels])
        @if ($report->is_darurat)
            <span class="badge-darurat">Darurat</span>
        @endif
        @if ($report->isDemoEfektif())
            <span class="badge-demo">DATA DEMO</span>
        @endif
        {{-- H20-r27: judul ter-clamp 2 baris di kartu; atribut title
             memberi judul penuh saat diarahkan kursor (memakai
             $judulTampil supaya judul tersembunyi tidak bocor). --}}
        @if ($detailUrl !== null)
            <b><a class="card-title" href="{{ $detailUrl }}" title="{{ $judulTampil }}">{{ $judulTampil }}</a></b>
        @else
            <b><span class="card-title" title="{{ $judulTampil }}">{{ $judulTampil }}</span></b>
        @endif
        <small>
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-pin"/></svg>
            {{ $lokasiKartu }}
        </small>
        <small>
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#i-cal"/></svg>
            {{ $report->created_at->translatedFormat('d M Y') }}
        </small>
        <small class="inst">Dinas tujuan: {{ $namaInstansi }}</small>
        {{-- Teks pengganti "Menunggu verifikasi admin." tampil MAKSIMAL
             1x per kartu: bila konten disembunyikan, judul di atas
             sudah memakai teks itu, jadi baris deskripsi tidak
             dirender (sebelumnya tampil 2x — 2026-12-07). Pemilik
             terverifikasi (Riwayat Saya, $tampilkanKontenPenuh)
             tetap melihat deskripsi aslinya. --}}
        @if (! empty($tampilkanDeskripsi) && (! $report->kontenPublikDisembunyikan() || ! empty($tampilkanKontenPenuh ?? false)))
            <small class="desc">{{ \Illuminate\Support\Str::limit($report->description, 110) }}</small>
        @endif
        <small class="cat">{{ $report->category?->name ?? '—' }} &middot; Urgensi: {{ $report->urgencyLabel() }}{{ $teksDukungan }}</small>
    </div>
    <div class="trk">
        @if ($report->status === 'ditolak')
            <p class="trk-cap"><b>Ditolak</b></p>
        @elseif ($infoTahap !== null)
            <ol class="trk-bar" aria-label="Tahap penanganan laporan">
                @foreach ($stages as $tahap)
                    <li class="{{ $tahap['state'] === 'done' ? 'done' : ($tahap['state'] === 'active' ? 'act' : '') }}"><span></span></li>
                @endforeach
            </ol>
            <p class="trk-cap">
                @if ($report->status === 'selesai')
                    <b>Selesai</b> &middot; 6 dari 6 tahap — ditandai selesai
                @else
                    <b>Tahap {{ $infoTahap['tahap'] }} dari {{ $infoTahap['total'] }}</b> &middot; {{ $infoTahap['label'] }}
                @endif
            </p>
        @endif
    </div>
    {{-- Hunt 31 C-r08: tanpa public_id tidak ada tautan detail
         yang bisa dibagikan — tombol bagikan disembunyikan, bukan
         mengirim teks bagikan yang kehilangan tautannya diam-diam. --}}
    @if ($report->publicIdTerisi())
    <div class="wa-row">
        <a class="wabtn" target="_blank" rel="noopener noreferrer" href="{{ $urlBagikan }}">Bagikan ke WhatsApp</a>
    </div>
    @endif
</article>
