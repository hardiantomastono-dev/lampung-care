<?php

namespace App\Services\AiAgent;

use App\Models\Category;
use App\Models\Report;

/** Tool Agen AI: susun teks rekomendasi dari template tetap + hasil tool lain. Teks
 * laporan warga tidak pernah dikutip, dan kalimat penutup kejujuran selalu ada di
 * akhir. */
class RecommendationComposer
{
    /** Panjang maksimum teks rekomendasi (karakter). */
    public const MAKS_PANJANG = 1000;

    /** Kalimat penutup kejujuran — WAJIB ada di akhir teks, apa pun yang terjadi.
     * Dipakai juga oleh batasiPanjang() supaya pemotongan tidak pernah
     * memenggalnya. Hunt 27 B-r9: netral-waktu ("pada saat analisis
     * ini dibuat") — teks yang sama tetap tampil sesudah laporan
     * diteruskan/selesai/ditolak, jadi tidak boleh mengklaim keadaan
     * sekarang. */
    public const KALIMAT_PENUTUP = 'Rekomendasi ini masih menunggu peninjauan admin; pada saat analisis ini dibuat, laporan belum diteruskan dan belum ditangani.';

    /** Teks bila kategori saran tidak punya instansi otomatis. */
    public const TANPA_INSTANSI = 'belum ada instansi otomatis';

    /** Susun teks rekomendasi Bahasa Indonesia. */
    public function compose(Report $report, array $klasifikasi, array $kelengkapan, array $urgensi): string
    {
        $kategori = $this->kategoriSaran($klasifikasi);
        $namaKategori = $kategori?->name ?? $this->namaDariSlug((string) ($klasifikasi['category_slug'] ?? 'lainnya'));
        $namaInstansi = $kategori?->institution?->name ?? self::TANPA_INSTANSI;
        $labelUrgensi = $this->labelUrgensi((string) ($urgensi['urgency'] ?? 'sedang'));

        $teks = 'Berdasarkan analisis awal, laporan ini disarankan masuk kategori '.$namaKategori
            .'. Instansi tujuan yang disarankan: '.$namaInstansi
            .'. Tingkat urgensi saran: '.$labelUrgensi.'. ';

        $kurang = $kelengkapan['kurang'] ?? [];

        if ($kurang === []) {
            $teks .= 'Kelengkapan laporan sudah terpenuhi (kecamatan, desa, detail alamat, foto bukti, dan deskripsi). ';
        } else {
            $teks .= 'Kelengkapan yang masih kurang: '.implode(', ', $kurang)
                .'. Sebaiknya dilengkapi sebelum laporan ditinjau lebih lanjut. ';
        }

        $teks .= self::KALIMAT_PENUTUP;

        return $this->batasiPanjang($teks);
    }

    /** Muat kategori saran (beserta instansinya) dari hasil classifier. */
    private function kategoriSaran(array $klasifikasi): ?Category
    {
        if (! empty($klasifikasi['category_id'])) {
            return Category::with('institution')->find($klasifikasi['category_id']);
        }

        if (! empty($klasifikasi['category_slug'])) {
            return Category::with('institution')->where('slug', $klasifikasi['category_slug'])->first();
        }

        return null;
    }

    /** Nama tampil dari slug bila baris kategori tidak ditemukan di DB. */
    private function namaDariSlug(string $slug): string
    {
        $nama = str_replace('-', ' ', $slug);

        return mb_convert_case($nama, MB_CASE_TITLE, 'UTF-8');
    }

    /** Label Bahasa Indonesia untuk nilai urgensi saran. */
    private function labelUrgensi(string $urgency): string
    {
        return match ($urgency) {
            'rendah' => 'Rendah',
            'tinggi' => 'Tinggi',
            default => 'Sedang',
        };
    }

    /** Potong ke MAKS_PANJANG (aman multi-byte) tanpa memenggal kalimat penutup
     * kejujuran: isi dipotong, penutup ditambah utuh di akhir. */
    private function batasiPanjang(string $teks): string
    {
        if (mb_strlen($teks) <= self::MAKS_PANJANG) {
            return $teks;
        }

        $penutup = ' '.self::KALIMAT_PENUTUP;
        $batasIsi = self::MAKS_PANJANG - mb_strlen($penutup);

        $isi = mb_substr($teks, 0, $batasIsi);

        // Rapikan ke batas kata terakhir supaya tidak terpotong di
        // tengah kata.
        $spasiTerakhir = mb_strrpos($isi, ' ');

        if ($spasiTerakhir !== false) {
            $isi = mb_substr($isi, 0, $spasiTerakhir);
        }

        return rtrim($isi).$penutup;
    }
}
