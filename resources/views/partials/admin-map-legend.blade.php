{{-- Legenda warna pin peta ADMIN — SATU sumber untuk dashboard (peta mini)
     dan halaman Peta penuh. Hex mengikuti AdminController::warnaPinAdmin()
     (semantik STATUS + URGENSI, BUKAN palet publik kategori/judul):
     hijau #16a34a = selesai dan abu-abu #6b7280 = ditolak (keduanya
     menang atas mendesak), merah #dc2626 = baru masuk / mendesak
     selain final, kuning #eab308 = menunggu / proses / diteruskan
     yang tidak mendesak (H20-r27). Jangan menulis ulang blok ini di halaman lain — pakai
     @include('partials.admin-map-legend').
     Warna dot lewat class .lg-dot--* (13-admin.css), BUKAN atribut
     inline style="background:..." — hash CSP di style-src tidak
     mengesahkan atribut style di Chromium (hanya style-src-attr
     + 'unsafe-hashes' yang berlaku untuk atribut, R11-02 — lihat
     map-legend.blade.php dan ContentSecurityPolicy.php), sehingga
     dot sempat tampil putih. Class CSS tidak kena CSP, jadi pola
     class ini DIPERTAHANKAN. --}}
@php
    // Hunt 26 C-r01: legenda mengikuti cakupan Petugas (diteruskan/
    // selesai saja) — partial ini dipakai peta mini dashboard dan
    // peta penuh; peta penuh bukan cakupan Petugas, jadi di sana
    // legenda penuh tetap tampil.
    $petugasLegenda = auth('admin')->user()?->peranEfektif() === \App\Models\User::PERAN_PETUGAS
        && ! auth('admin')->user()?->isSuperAdmin();
@endphp
<ul class="lc-legend" aria-label="Legenda peta">
    {{-- H20-r27: urutan warna warnaPinAdmin() — Selesai/Ditolak menang
         atas mendesak; merah = baru ATAU mendesak (selain final);
         kuning = menunggu/proses/diteruskan yang tidak mendesak. --}}
    @if ($petugasLegenda)
        <li><span class="lc-legend-dot lg-dot--merah"></span> Diteruskan yang mendesak</li>
        <li><span class="lc-legend-dot lg-dot--kuning"></span> Diteruskan (tidak mendesak)</li>
        <li><span class="lc-legend-dot lg-dot--hijau"></span> Selesai (termasuk yang mendesak)</li>
    @else
        <li><span class="lc-legend-dot lg-dot--merah"></span> Mendesak / Baru (selain Selesai/Ditolak)</li>
        <li><span class="lc-legend-dot lg-dot--kuning"></span> Menunggu / Proses / Diteruskan (tidak mendesak)</li>
        <li><span class="lc-legend-dot lg-dot--hijau"></span> Selesai (termasuk yang mendesak)</li>
        <li><span class="lc-legend-dot lg-dot--abu"></span> Ditolak (termasuk yang mendesak)</li>
    @endif
</ul>
