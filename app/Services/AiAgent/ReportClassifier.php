<?php

namespace App\Services\AiAgent;

use App\Models\Category;
use App\Models\Report;

/** Tool Agen AI: saran kategori dari kata kunci deterministik di judul + deskripsi.
 * Hanya saran untuk admin — category_id pilihan warga tidak pernah ditimpa. */
class ReportClassifier
{
    use TeksPencarianNegasi;

    /** Kata kunci per slug kategori. Urutan array menentukan pemenang bila skor seri
     * (yang lebih dulu menang). */
    private const KATA_KUNCI = [
        'infrastruktur' => [
            'jalan rusak', 'jalan berlubang', 'jembatan', 'jembatan retak',
            'jembatan runtuh', 'jembatan ambruk', 'jalan putus', 'jalan amblas',
            'drainase', 'gorong-gorong', 'trotoar', 'lampu jalan', 'aspal',
            'selokan', 'irigasi', 'bendungan', 'talud', 'longsor', 'bahu jalan',
            'jln', 'kebanjiran',
            // H13-M16: kata dasar + nominalisasi yang terbukti salah
            // kategori — 'banjir' (bukan hanya 'kebanjiran'), 'genangan',
            // 'air meluap'/'menggenangi', 'kerusakan jalan/jembatan'.
            'banjir', 'genangan', 'air meluap', 'menggenangi',
            'kerusakan jalan', 'kerusakan jembatan',
        ],
        'kebersihan-lingkungan' => [
            'sampah', 'tumpukan sampah', 'limbah', 'pencemaran', 'bau busuk',
            'sungai kotor', 'tpa', 'tempat pembuangan', 'lalat', 'nyamuk',
            'got mampet', 'selokan tersumbat', 'pohon tumbang', 'asap', 'debu',
            // Frasa 'selokan mampet'/'got tersumbat' adalah kebersihan, bukan
            // infrastruktur — frasa spesifik harus menang dari kata 'selokan' saja.
            'selokan mampet', 'got tersumbat',
        ],
        'air-listrik' => [
            'air bersih', 'air mati', 'air keruh', 'air tidak mengalir',
            'pdam', 'listrik padam', 'listrik mati', 'mati lampu',
            'pemadaman', 'pln', 'kabel listrik', 'tiang listrik',
            'sumur kering', 'kekeringan', 'pipa bocor', 'pipa air', 'tegangan',
            // H13-M16: urutan kata terbalik ('mati listrik' vs
            // 'listrik mati') + 'sumur keruh' (bukan hanya 'air keruh').
            'mati listrik', 'sumur keruh',
        ],
        'kesehatan' => [
            'puskesmas', 'rumah sakit', 'demam berdarah', 'dbd', 'malaria',
            'wabah', 'penyakit', 'gizi buruk', 'stunting', 'posyandu',
            'bidan', 'dokter', 'obat', 'klinik', 'jamban', 'sanitasi',
            'diare', 'muntaber',
        ],
        'pendidikan' => [
            'sekolah', 'guru', 'ruang kelas', 'kelas rusak',
            'buku pelajaran', 'beasiswa', 'putus sekolah', 'gedung sekolah',
            'sd negeri', 'smp negeri', 'sma negeri',
        ],
        'keamanan' => [
            'pencurian', 'pencuri', 'maling', 'perampokan', 'rampok',
            'begal', 'tawuran', 'preman', 'narkoba', 'judi', 'kekerasan',
            'penganiayaan', 'pembunuhan', 'teror', 'keamanan', 'pos kamling',
            'ronda', 'copet', 'jambret', 'penipuan', 'pungli',
        ],
    ];

    /** @return array{category_id: ?int, category_slug: ?string, confidence: string,
     * alasan: string} */
    public function suggest(Report $report): array
    {
        $teks = $this->teksPencarian($report);

        $skorTerbaik = 0;
        $slugTerbaik = null;
        $cocokTerbaik = [];
        $jumlahCocokTerbaik = 0;

        foreach (self::KATA_KUNCI as $slug => $kataKunci) {
            $cocok = [];
            // Skor = JUMLAH KATA dari semua kata kunci yang cocok (bukan jumlah
            // kata kuncinya): frasa yang lebih spesifik berbobot lebih besar.
            $skor = 0;

            // Kemunculan (rentang byte) tiap kata kunci yang tidak
            // dinegasikan — penelanan frasa di bawah bekerja atas
            // rentang ini, bukan atas jenis katanya.
            $kemunculanPerKata = [];
            foreach ($kataKunci as $kata) {
                $rentang = $this->kemunculan($teks, $kata);
                if ($rentang !== []) {
                    $kemunculanPerKata[$kata] = $rentang;
                }
            }

            // Hunt 25 B-r2: frasa menelan kata penyusunnya — "jembatan
            // retak" tidak lagi dihitung juga sebagai "jembatan"
            // (skor ganda + keyakinan tinggi dari satu frasa).
            // Hunt 26 B-r5: yang ditelan hanya kemunculan yang
            // rentangnya tumpang tindih frasa itu — "jembatan" yang
            // berdiri sendiri di kalimat lain tetap dihitung
            // ("Jembatan retak di desa A. Jembatan di desa B …" skor
            // infrastruktur 2 + 1 = 3). Frasa (kata lebih banyak)
            // diproses lebih dulu; urutan daftar dipertahankan untuk
            // yang sama panjang (usort stabil).
            $cocok = array_keys($kemunculanPerKata);
            usort($cocok, fn (string $a, string $b): int => count(preg_split('/\s+/u', $b) ?: []) <=> count(preg_split('/\s+/u', $a) ?: []));
            $cocokSaring = [];
            $rentangDiterima = [];
            foreach ($cocok as $kata) {
                $rentangBebas = array_values(array_filter(
                    $kemunculanPerKata[$kata],
                    fn (array $rentang): bool => ! $this->tumpangTindih($rentang, $rentangDiterima)
                ));
                if ($rentangBebas !== []) {
                    $cocokSaring[] = $kata;
                    $rentangDiterima = array_merge($rentangDiterima, $rentangBebas);
                    $skor += count(preg_split('/\s+/u', trim($kata)) ?: []);
                }
            }
            $cocok = $cocokSaring;

            // Hanya ganti pemenang bila skor LEBIH BESAR — bila seri,
            // pemenang lama (yang lebih dulu di daftar) dipertahankan.
            if ($skor > $skorTerbaik) {
                $skorTerbaik = $skor;
                $slugTerbaik = $slug;
                $cocokTerbaik = $cocok;
                $jumlahCocokTerbaik = count($cocok);
            }
        }

        if ($slugTerbaik === null || $skorTerbaik === 0) {
            $lainnya = Category::where('slug', 'lainnya')->first();

            return [
                'category_id' => $lainnya?->id,
                'category_slug' => 'lainnya',
                'confidence' => 'rendah',
                'alasan' => 'Tidak ada kata kunci kategori yang cocok pada judul atau deskripsi laporan.',
            ];
        }

        $kategori = Category::where('slug', $slugTerbaik)->first();

        return [
            'category_id' => $kategori?->id,
            'category_slug' => $slugTerbaik,
            // Hunt 27 B-r11: keyakinan sejalan skor pemenang, bukan
            // jumlah cocok saja — dua kata lemah (skor 2) tidak lagi
            // "tinggi" mengalahkan satu frasa spesifik (skor 3).
            // Tinggi hanya bila sinyal kuat DAN beragam (skor >= 3
            // dari >= 2 kata kunci) atau sangat kuat (skor >= 4).
            'confidence' => ($skorTerbaik >= 3 && $jumlahCocokTerbaik >= 2) || $skorTerbaik >= 4
                ? 'tinggi'
                : 'sedang',
            'alasan' => 'Kata kunci yang cocok: '.implode(', ', $cocokTerbaik).'.',
        ];
    }

    /** Rentang byte [awal, akhir) semua kemunculan $kata sebagai
     * kata/frasa utuh (sadar batas kata, bukan substring di tengah
     * kata lain) yang tidak dinegasikan jendelanya
     * (TeksPencarianNegasi::dinegasikan — 3 kata sebelum/sesudah,
     * tidak menyeberang batas kalimat/judul-deskripsi) — "tidak ada
     * sampah, yang rusak jalannya" tidak menyumbang skor kebersihan;
     * "sampah tidak diangkut" tetap kebersihan (negasi sesudah bukan
     * eksistensial). Hunt 26 B-r5: rentang dipakai penelanan frasa
     * per kemunculan di suggest().
     *
     * @return array<int, array{0: int, 1: int}> */
    private function kemunculan(string $teks, string $kata): array
    {
        $pola = '/\b'.preg_quote(mb_strtolower($kata), '/').'\b/u';

        if (! preg_match_all($pola, $teks, $cocok, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $rentang = [];

        foreach ($cocok[0] as [, $posisiByte]) {
            [$kataSebelumnya, $kataSesudahnya, $konteksAndaian] = $this->jendelaKata($teks, $posisiByte, strlen($kata));

            if ($this->dinegasikan($kataSebelumnya, $kataSesudahnya, $konteksAndaian)) {
                continue;
            }

            $rentang[] = [$posisiByte, $posisiByte + strlen($kata)];
        }

        return $rentang;
    }

    /** Apakah rentang [awal, akhir) tumpang tindih salah satu rentang
     * yang sudah diterima (frasa yang lebih spesifik)? */
    private function tumpangTindih(array $rentang, array $rentangDiterima): bool
    {
        foreach ($rentangDiterima as [$awalLain, $akhirLain]) {
            if ($rentang[0] < $akhirLain && $awalLain < $rentang[1]) {
                return true;
            }
        }

        return false;
    }
}
