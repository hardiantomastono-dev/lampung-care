<?php

namespace App\Services\AiAgent;

use App\Models\Report;

/** Deteksi laporan ganda (ZIP #122) — tool deterministik agen,
 * jalan di Mode Aturan tanpa kunci Gemini. Menandai laporan lain
 * yang mirip: kecamatan sama DAN (desa sama ATAU kategori sama)
 * DAN isi teks mirip (kata kunci judul/deskripsi/kronologi yang
 * sama). Hasilnya hanya TANDA untuk admin (human-in-the-loop):
 * tidak menolak, menghapus, atau mengubah status laporan apa pun.
 * Alasan bahasa manusia dari data nyata; tanpa data pelapor. */
class DuplicateDetector
{
    /** Kandidat dibatasi laporan terbaru sekecamatan supaya
     * analisis tetap ringan walau laporan menumpuk. */
    private const MAKS_KANDIDAT = 200;

    private const MAKS_HASIL = 5;

    /** Kata umum bahasa Indonesia yang tidak membedakan isi. */
    private const KATA_UMUM = [
        'yang', 'dan', 'atau', 'di', 'ke', 'dari', 'untuk', 'dengan',
        'pada', 'ini', 'itu', 'ada', 'tidak', 'sudah', 'belum', 'akan',
        'juga', 'sangat', 'sekali', 'para', 'warga', 'mohon', 'tolong',
        'agar', 'karena', 'saat', 'setiap', 'hari', 'kami', 'kita',
        'saya', 'mereka', 'bisa', 'dapat', 'lebih', 'kurang', 'dalam',
        'atas', 'bawah', 'dekat', 'sekitar', 'daerah', 'tempat',
        'kondisi', 'keadaan', 'terjadi', 'mengalami', 'seperti',
    ];

    /**
     * Cari laporan mirip untuk $report.
     *
     * @return array{hasil: array<int, array{report_id:int, skor:float, alasan:string}>, alasan_kosong: ?string}
     *         alasan_kosong terisi bila pemeriksaan tidak bisa
     *         berjalan penuh (mis. kecamatan laporan kosong).
     */
    public function cari(Report $report): array
    {
        if ($report->district_id === null) {
            return [
                'hasil' => [],
                'alasan_kosong' => 'Kecamatan laporan ini kosong, jadi laporan mirip tidak bisa dicari dari lokasi.',
            ];
        }

        $kataSendiri = $this->kataKunci($report);

        if (count($kataSendiri) < 3) {
            return [
                'hasil' => [],
                'alasan_kosong' => 'Isi laporan ini terlalu singkat untuk dibandingkan dengan laporan lain.',
            ];
        }

        $kandidat = Report::query()
            ->with(['category:id,name', 'district:id,name', 'village:id,name'])
            ->where('district_id', $report->district_id)
            ->whereKeyNot($report->getKey())
            // Laporan demo hanya dibandingkan dengan demo, laporan
            // sungguhan hanya dengan sungguhan.
            ->where('is_demo', (bool) $report->is_demo)
            // Laporan ditolak tidak ditandai sebagai pasangan.
            ->where('status', '!=', Report::STATUS_TOLAK)
            ->orderByDesc('id')
            ->limit(self::MAKS_KANDIDAT)
            ->get(['id', 'title', 'description', 'kronologi', 'category_id', 'district_id', 'village_id', 'status', 'is_demo']);

        $hasil = [];

        foreach ($kandidat as $lain) {
            $desaSama = $report->village_id !== null
                && (int) $lain->village_id === (int) $report->village_id;
            $kategoriSama = $report->category_id !== null
                && (int) $lain->category_id === (int) $report->category_id;

            // Kecamatan sama saja tidak cukup: harus desa sama
            // atau kategori sama, ditambah isi yang mirip.
            if (! $desaSama && ! $kategoriSama) {
                continue;
            }

            $kataLain = $this->kataKunci($lain);
            $sama = array_values(array_intersect($kataSendiri, $kataLain));

            if (count($sama) < 3 || $kataLain === []) {
                continue;
            }

            // Kemiripan = kata sama dibanding isi yang lebih
            // singkat (laporan pendek yang seluruhnya terkandung
            // di laporan panjang tetap terdeteksi).
            $skor = count($sama) / min(count($kataSendiri), count($kataLain));
            $ambang = ($desaSama && $kategoriSama) ? 0.30 : 0.45;

            if ($skor < $ambang) {
                continue;
            }

            sort($sama);
            $hasil[] = [
                'report_id' => (int) $lain->id,
                'skor' => round($skor, 4),
                'alasan' => $this->alasan($report, $lain, $desaSama, $kategoriSama, $sama, $skor),
            ];
        }

        usort($hasil, fn (array $a, array $b) => $b['skor'] <=> $a['skor']);

        return [
            'hasil' => array_slice($hasil, 0, self::MAKS_HASIL),
            'alasan_kosong' => null,
        ];
    }

    /** Alasan kemiripan bahasa manusia dari data nyata pasangan. */
    private function alasan(Report $report, Report $lain, bool $desaSama, bool $kategoriSama, array $kataSama, float $skor): string
    {
        $bagian = ['Kecamatan sama ('.($lain->district?->name ?? '—').')'];

        $bagian[] = $desaSama
            ? 'desa sama ('.($lain->village?->name ?? '—').')'
            : 'desa berbeda';

        $bagian[] = $kategoriSama
            ? 'kategori sama ('.($lain->category?->name ?? '—').')'
            : 'kategori berbeda ('.($lain->category?->name ?? '—').')';

        $contoh = implode(', ', array_slice($kataSama, 0, 6));
        $bagian[] = 'isi mirip: '.count($kataSama).' kata kunci sama ('.$contoh.')'
            .', kemiripan isi '.(int) round($skor * 100).'%';

        return implode('; ', $bagian).'.';
    }

    /** Himpunan kata kunci isi laporan (judul + deskripsi +
     * kronologi). Nama/WA pelapor TIDAK pernah dibaca di sini. */
    private function kataKunci(Report $report): array
    {
        $teks = mb_strtolower(
            (string) $report->title.' '.(string) $report->description.' '.(string) $report->kronologi,
            'UTF-8'
        );

        $kata = preg_split('/[^\p{L}\p{N}]+/u', $teks, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $kata = array_filter($kata, fn (string $k) => mb_strlen($k) >= 3
            && ! in_array($k, self::KATA_UMUM, true)
            && ! ctype_digit($k));

        return array_values(array_unique($kata));
    }
}
