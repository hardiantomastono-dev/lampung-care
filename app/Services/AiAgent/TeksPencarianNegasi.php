<?php

namespace App\Services\AiAgent;

use App\Models\Report;

/** Teks pencarian + jendela negasi bersama ReportClassifier &
 * UrgencyAssessor — SATU definisi supaya kedua tool tidak divergen.
 *
 * Hunt 24 B-r1: negasi tidak menyeberang batas kalimat (. ! ? ;) maupun
 * batas judul–deskripsi (judul dan deskripsi digabung dengan penanda
 * batas kalimat), dan negasi umum belum/nggak/gak/tak/tiada ikut dikenal
 * (selain tidak ada/tidak/tanpa/bukan). */
trait TeksPencarianNegasi
{
    /** Kata/frasa negasi. Frasa dua kata lebih dulu supaya alternasi regex
     * memilihnya sebelum kata tunggalnya. */
    private const KATA_NEGASI = [
        'tidak ada', 'belum ada', 'tidak', 'belum', 'nggak', 'gak', 'tak',
        'tiada', 'tanpa', 'bukan',
    ];

    /** Kata penjelas/sifat yang boleh berdiri antara kata kunci dan
     * koma/frasa eksistensial tanpa mengganti subjeknya ("banjir
     * bandang besar, tidak lagi ada"; "korban jiwa, tidak ada"). */
    private const KATA_PENJELAS = [
        'besar', 'kecil', 'parah', 'hebat', 'dahsyat', 'bandang',
        'ringan', 'berat', 'jiwa', 'luas', 'tinggi', 'rendah',
        'mendadak', 'tiba-tiba', 'sekali', 'sangat',
    ];

    /** Kata benda subjek LAIN: bila kata ini berdiri antara kata
     * kunci dan koma, frasa eksistensial sesudah koma menegasikan
     * subjek itu, bukan kata kuncinya ("banjir korban, tidak ada"
     * = korban yang tidak ada, banjirnya nyata). */
    private const KATA_SUBJEK_LAIN = [
        'korban', 'warga', 'rumah', 'ambulans', 'petugas', 'orang',
        'anak', 'api', 'listrik', 'kendaraan', 'bangunan', 'pohon',
        'jembatan', 'jalan', 'tanggul', 'sungai',
    ];

    /** Kata penegas nyata / kata kerja kejadian: bila kata ini berdiri
     * antara kata kunci dan frasa eksistensial (dengan/tanpa koma),
     * frasa itu BUKAN menegasikan kata kuncinya — kejadiannya nyata
     * ("banjir sungguhan tidak ada di desa ini warga minta tolong",
     * "banjir meluas/menggenang/muncul/tiba tidak ada lagi" —
     * Hunt 29 A-r03/B-r03). */
    private const KATA_BUKAN_AWALAN = [
        'sungguhan', 'sungguh', 'nyata', 'benar-benar', 'betul-betul',
        'meluas', 'menggenang', 'menggenangi', 'muncul', 'tiba',
        'melanda', 'terendam', 'membesar', 'naik', 'terjadi', 'datang',
        'mengungsi', 'terjebak', 'gagal', 'merendam', 'tenggelam',
        'membakar', 'terbakar', 'tertimbun', 'hanyut', 'roboh',
        'ambruk', 'runtuh', 'jebol', 'meluap', 'terperangkap',
        // Hunt 30 A-r04/B-r01: sinonim kejadian lain.
        'menimbun', 'menghanguskan', 'merobohkan', 'menerjang', 'sedada',
        // Hunt 31 A-r05: sinonim kejadian berikutnya.
        'menyapu', 'sepinggang', 'selutut',
    ];

    /** Gabungan judul + deskripsi, di-lowercase dan di-padding spasi di
     * kedua ujung supaya kata kunci di awal/akhir teks tetap punya batas
     * kata di kedua sisi. Judul dan deskripsi dipisah penanda batas
     * kalimat ' . ' (Hunt 24 B-r1) — negasi di akhir judul tidak
     * menegasikan kata pertama deskripsi, dan frasa kata kunci tidak
     * terbentuk menyeberang batas itu. */
    private function teksPencarian(Report $report): string
    {
        $judul = trim((string) ($report->title ?? ''));
        $deskripsi = trim((string) ($report->description ?? ''));
        $gabungan = trim($judul.($judul !== '' && $deskripsi !== '' ? ' . ' : '').$deskripsi);

        // Rapatkan SEMUA whitespace (baris baru, spasi ganda, tab) ke satu
        // spasi SEBELUM pencocokan — pola frasa multi-kata memakai spasi
        // literal.
        $gabungan = (string) preg_replace('/\s+/u', ' ', $gabungan);

        $teks = ' '.mb_strtolower($gabungan).' ';

        return (string) preg_replace('/\b(\p{L}{3,})(nya|ku|mu)\b/u', '$1', $teks);
    }

    /** Jendela 3 kata sebelum + 3 kata sesudah kemunculan kata kunci,
     * dipotong di batas kalimat terdekat (Hunt 24 B-r1): kata dari kalimat
     * lain tidak ikut menegasikan/menjadi konteks kemunculan ini.
     * Elemen ketiga: konteks andaian (Hunt 32 B32-r01/A-r06) — penanda
     * kalau/jika/bila/seandainya terdekat di jendela sebelum, kata di
     * antara penanda dan kata kunci, dan sisa kalimat sesudah kata
     * kunci (maks. 30 kata, koma ikut) — supaya dinegasikan() bisa
     * membedakan kata kunci yang sungguh di dalam klausa andaian dari
     * bahaya nyata yang kebetulan sesudah penanda. Null bila tidak ada
     * penanda di jendela sebelum.
     *
     * @return array{0: array<int, string>, 1: array<int, string>,
     *               2: ?array{penanda: string, antara: array<int, string>, sesudah: string}} */
    private function jendelaKata(string $teks, int $posisiByte, int $panjangKata): array
    {
        // Offset byte (preg_*): potongan diambil dengan substr() byte —
        // batasnya spasi/tanda baca ASCII, aman untuk teks UTF-8.
        $sebelum = substr($teks, 0, $posisiByte);
        // Hunt 25 B-r1: koma juga batas klausa — "Tidak ada korban,
        // banjir besar..." negasi klausa pertama tidak menelan bahaya
        // klausa berikutnya (konteks latihan sama).
        $batasTerakhir = max(
            strrpos($sebelum, '.'),
            strrpos($sebelum, '!'),
            strrpos($sebelum, '?'),
            strrpos($sebelum, ';'),
            strrpos($sebelum, ','),
        );
        if ($batasTerakhir !== false) {
            $sebelum = substr($sebelum, $batasTerakhir + 1);
        }
        $kataSebelumnya = array_slice(preg_split('/\s+/u', trim($sebelum)) ?: [], -3);

        $sesudah = substr($teks, $posisiByte + $panjangKata);

        $konteksAndaian = null;
        foreach ($kataSebelumnya as $indeks => $kata) {
            if (preg_match('/\b(kalau|jika|seandainya|seandai|andaikan|bila|apabila)\b/u', $kata, $cocokPenanda)) {
                $sisaKalimat = preg_split('/[.!?;]/u', $sesudah, 2)[0] ?? '';
                $konteksAndaian = [
                    'penanda' => $cocokPenanda[1],
                    'antara' => array_slice($kataSebelumnya, $indeks + 1),
                    'sesudah' => implode(' ', array_slice($this->pecahKata($sisaKalimat), 0, 30)),
                ];
            }
        }

        return [$kataSebelumnya, $this->kataSesudahKataKunci($sesudah), $konteksAndaian];
    }

    /** Kata sesudah kata kunci (maks. 4), dipotong di batas kalimat.
     *
     * Hunt 26 B-r4: koma HANYA memotong jendela sebelum kata kunci
     * (di atas) — jendela sesudah menyeberang koma secara sempit:
     * "Banjir, tidak lagi ada di desa" / "Korban jiwa, tidak ada" /
     * "Banjir, ini hanya simulasi warga" harus tetap terbaca
     * negasi/konteksnya. Penyeberangan dibatasi supaya klausa
     * berikutnya yang membicarakan hal lain tidak ikut menelan:
     * - pola eksistensial tepat sesudah koma ("tidak/belum … ada",
     *   "tiada") hanya bila kata antara kata kunci dan koma adalah
     *   kata penjelas (Hunt 27 B-r3: "banjir bandang besar, tidak
     *   lagi ada") atau maks. 1 kata yang bukan subjek lain
     *   ("banjir korban, tidak ada" TIDAK menegasikan banjir), DAN
     *   "ada" tidak diikuti kata benda eksplisit ("Banjir, tidak
     *   ada korban" / "tidak ada lagi korban" = banjir nyata tanpa
     *   korban) DAN klausa yang sama tidak menegaskan kejadian di
     *   tempat lain ("tidak ada di desa sebelah tapi desa kami
     *   terendam" — Hunt 27 A-r09);
     * - konteks latihan/simulasi sesudah koma hanya ikut bila
     *   klausa itu MENEGASKAN peristiwa ini latihan ("ini hanya
     *   simulasi", "sekadar latihan", "merupakan simulasi") —
     *   sekadar memuat kata konteks tidak cukup (Hunt 27 A-r09:
     *   "Banjir, simulasi evakuasi gagal total warga terjebak" dan
     *   "Banjir besar, sosialisasi warga dilakukan besok" adalah
     *   bahaya nyata). Kata penjelas sebelum koma tetap boleh
     *   ("Banjir besar, ini hanya simulasi" — B-r3);
     * - sisipan atribusi di antara dua koma dilewati ("Banjir,
     *   kata warga, tidak ada lagi" — B-r3). */
    /** Penegasan kejadian nyata/tempat ini (Hunt 28 A-r01/B-r07;
     * sinonim diperluas Hunt 29 A-r03/B-r03: tenggelam, air masuk,
     * membakar, minta tolong, di atap, setinggi, tertimbun, dst.;
     * Hunt 30 A-r04: menimbun, menghanguskan, merobohkan,
     * menerjang, sedada/segenteng, naik ke genteng, belum
     * mengungsi). */
    private function adaPenegasanNyata(string $frasa): bool
    {
        return (bool) preg_match(
            '/desa kami|desa kita|kampung kami|kampung kita|rumah kami|rumah kita|di sini|di atap|di genteng|di loteng|naik ke genteng|air masuk|air naik|minta tolong|butuh perahu|butuh bantuan|butuh pertolongan|tidak cukup|belum (sempat )?mengungsi|tidak (bisa|dapat) mengungsi'
            .'|\b(sungguhan|terendam|terjebak|terperangkap|mengungsi|membesar|tenggelam|membakar|terbakar|setinggi|sedada|segenteng|sepinggang|selutut|menyapu|tertimbun|menimbun|menghanguskan|merobohkan|menerjang|hanyut|roboh|ambruk|runtuh|jebol|meluap|meluas|menggenang|menggenangi|melanda|merendam)\b/u',
            $frasa
        );
    }

    /** Penegasan nyata yang TIDAK ikut dinegasikan di segmennya
     * sendiri: "tidak ada di desa kami" / "warga tidak mengungsi"
     * bukan penegasan (Hunt 29 B-r03 penjaga regresi), sedangkan
     * "tidak ada korban, desa kami terendam" tetap penegasan di
     * segmen sesudah koma. Hunt 30 B-r01: bentuk ternegasi frasa
     * penegas baru ("air tidak masuk rumah kami", "warga tidak
     * minta tolong", "air belum setinggi lutut", "warga tidak di
     * atap") juga bukan penegasan, dan penegasan lampau-yang-sudah
     * -pulih ("kemarin rumah kami tenggelam, sekarang sudah
     * surut") / hipotetis ("kalau hujan lagi rumah kami
     * tenggelam") tidak membatalkan negasi yang sah. Sebaliknya
     * "belum mengungsi" adalah penegasan bahaya (warga masih di
     * tempat), bukan negasi kejadian. */
    private function adaPenegasanNyataTegas(string $teks): bool
    {
        // Lampau yang sudah pulih: penegasan sebelum penanda pulih
        // ("… sekarang sudah surut/aman/reda/padam") tidak dihitung;
        // penegasan SESUDAH penanda pulih tetap dihitung.
        if (preg_match(
            '/\b(kemarin|dulu|tadi malam|minggu lalu|bulan lalu|semalam)\b.*?\b(sudah|kini|sekarang)\b[^,.;]*\b(surut|aman|reda|padam|normal|kembali seperti semula)\b/u',
            $teks,
            $cocokPulih,
            PREG_OFFSET_CAPTURE
        )) {
            $sisa = substr($teks, $cocokPulih[0][1] + strlen($cocokPulih[0][0]));
            // Penegasan masa kini SEBELUM klausa lampau itu tetap
            // penegasan ("rumah kami tenggelam, kemarin … sudah
            // surut" di tempat lain).
            $sebelum = substr($teks, 0, $cocokPulih[1][1]);

            return $this->adaPenegasanNyataTegas($sebelum)
                || $this->adaPenegasanNyataTegas($sisa);
        }

        // Segmen dipisah koma DAN kata pertentangan, supaya
        // "air tidak masuk tapi rumah kami tenggelam" tetap
        // penegasan di segmen keduanya.
        $segmenSegmen = preg_split('/,|\b(?:tapi|tetapi|namun|sedangkan)\b/u', $teks) ?: [];
        foreach ($segmenSegmen as $segmen) {
            if (! $this->adaPenegasanNyata($segmen)) {
                continue;
            }
            // Hunt 31 B-r01: hipotetis di awal segmen ("kalau hujan
            // lagi …", "seandainya tanggul jebol …" — di teks pencarian
            // 'seandainya' terpangkas akhiran -nya menjadi 'seandai')
            // bukan kejadian
            // sekarang — dicek SEBELUM penjaga belum-mengungsi, dan
            // pengecualian minta tolong/kebutuhan hanya berlaku
            // bila segmennya BUKAN andaian ("seandainya … warga
            // minta tolong" tetap andaian, bukan permintaan nyata).
            // Hunt 32 B32-r01/A-r06: penanda kondisional biasa
            // (kalau/jika/bila/apabila, BUKAN kontrafaktual
            // seandainya/andaikan) tidak lagi melewatkan segmen
            // yang memuat fakta kini eksplisit + penegasan nyata —
            // "kalau hujan lagi banjir sungguhan menggenang rumah
            // kami warga terjebak di atap minta tolong" dan
            // "kalau hujan lagi warga minta tolong sekarang" adalah
            // bahaya nyata walau tanpa koma (dengan koma segmen
            // penegasannya memang sudah terpisah dan terhitung).
            // Tanpa penanda fakta kini, segmen andaian tetap
            // dilewati ("kalau hujan lagi warga belum mengungsi",
            // "kalau hujan lagi rumah kami tenggelam").
            if (preg_match('/^\s*(kalau|jika|seandainya|seandai|andaikan|bila|apabila)\b/u', $segmen, $cocokAndaian)) {
                $kontrafaktual = in_array($cocokAndaian[1], ['seandainya', 'seandai', 'andaikan'], true);
                $faktaKini = (bool) preg_match(
                    '/\b(sedang|sudah|sekarang|kini|sungguhan|sungguh|nyata|benar-benar|betul-betul)\b|saat ini/u',
                    $segmen
                );
                if ($kontrafaktual || ! $faktaKini) {
                    continue;
                }
            }
            // "belum mengungsi" / "tidak bisa|dapat mengungsi" =
            // masih di tempat bahaya: penegasan, jangan tertelan
            // penjaga negasi kata kerja / "tidak ada" di bawah
            // (Hunt 31 A-r05: "tidak bisa mengungsi karena tidak
            // ada perahu" tetap penegasan).
            if (preg_match('/\bbelum (sempat )?mengungsi\b|\btidak (bisa|dapat) mengungsi\b/u', $segmen)) {
                return true;
            }
            if (preg_match('/\b(tidak|belum|nggak|gak|tak|tiada)\s+(lagi\s+)?ada\b/u', $segmen)) {
                continue;
            }
            // Bentuk ternegasi frasa penegas (Hunt 30 B-r01;
            // Hunt 31 A-r05: menyapu/sepinggang/selutut/di loteng).
            if (preg_match('/\b(tidak|belum|nggak|gak|tak)\s+(lagi\s+)?(masuk|naik|minta tolong|di atap|di genteng|di loteng|setinggi|sedada|sepinggang|selutut|menyapu|butuh (perahu|bantuan|pertolongan))\b/u', $segmen)) {
                continue;
            }
            if (preg_match('/\b(tidak|belum|nggak|gak|tak|tanpa)\s+((?!bisa\b|dapat\b|mampu\b)\S+\s+)?(mengungsi|terendam|tenggelam|terjebak|terperangkap|menyapu|tertimbun|menimbun|menghanguskan|merobohkan|menerjang|membakar|terbakar|hanyut|roboh|ambruk|runtuh|jebol|meluap|meluas|menggenang|menggenangi|melanda|merendam|membesar)\b/u', $segmen)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** Penegasan nyata di TIGA kalimat berikutnya (Hunt 30
     * A-r04/B-r01: kalimat penyela satu baris tidak boleh
     * mengalahkan penegasan di kalimat ketiga; Hunt 31 A-r05:
     * dua kalimat penyela juga tidak — penegasan kalimat
     * keempat ikut), dibatasi total 30 kata yang sama supaya
     * penegasan jauh di teks panjang tidak ikut membatalkan
     * negasi di awal. */
    private function adaPenegasanKalimatBerikutnya(string $sesudah): bool
    {
        $kalimatKalimat = preg_split('/[.!?;]/u', $sesudah) ?: [];
        $kataTersisa = 30;
        foreach (array_slice($kalimatKalimat, 1, 3) as $kalimat) {
            if ($kataTersisa <= 0) {
                break;
            }
            $kata = array_slice($this->pecahKata($kalimat), 0, $kataTersisa);
            $kataTersisa -= count($kata);
            if ($this->adaPenegasanNyataTegas(implode(' ', $kata))) {
                return true;
            }
        }

        return false;
    }

    /** Lebar jendela sesudah: pola eksistensial berawalan penjelas
     * dilebarkan supaya kata benda sesudah "ada lagi" terlihat
     * ("banjir besar tidak ada lagi korban" — korban di kata ke-5). */
    private function lebarJendelaSesudah(array $kata): int
    {
        $penjelas = implode('|', self::KATA_PENJELAS);
        $frasa = implode(' ', array_slice($kata, 0, 6));

        return preg_match('/^((('.$penjelas.') )+|\S+ )?((tidak|belum|nggak|gak|tak)( lagi)? ada|tiada)\b/u', $frasa)
            ? 8
            : 4;
    }

    private function kataSesudahKataKunci(string $sesudah): array
    {
        $kalimat = preg_split('/[.!?;]/u', $sesudah, 2)[0] ?? '';
        $posisiKoma = strpos($kalimat, ',');

        if ($posisiKoma === false) {
            $kata = $this->pecahKata($kalimat);
            $jendela = array_slice($kata, 0, $this->lebarJendelaSesudah($kata));

            // Hunt 29 B-r03: penegasan nyata di kalimat BERIKUTNYA
            // membatalkan negasi/simulasi kalimat ini juga tanpa koma
            // ("Banjir tidak ada. Desa kami terendam" / "Banjir ini
            // hanya simulasi. Rumah kami tenggelam") — jendela
            // dikosongkan supaya kata kunci terbaca bahaya nyata.
            $frasaJendela = implode(' ', $jendela);
            // Hunt 30 A-r04/B-r01: dua kalimat berikutnya, bukan
            // hanya kalimat pertama sesudahnya.
            if ($this->adaPenegasanKalimatBerikutnya($sesudah)
                && ($this->dinegasikan([], $jendela)
                    || preg_match('/\b(simulasi|latihan|gladi|sosialisasi)\b/u', $frasaJendela))) {
                return [];
            }

            return $jendela;
        }

        $kataSebelumKoma = $this->pecahKata(substr($kalimat, 0, $posisiKoma));
        // Klausa tepat sesudah koma pertama saja (koma kedua
        // memotong) — kecuali klausa itu sisipan atribusi pendek,
        // klausa sesudahnya yang dinilai.
        $sisaSesudahKoma = substr($kalimat, $posisiKoma + 1);
        $kataSesudahKoma = $this->pecahKata(explode(',', $sisaSesudahKoma, 2)[0]);

        if ($this->klausaAtribusi($kataSesudahKoma) && str_contains($sisaSesudahKoma, ',')) {
            $kataSesudahKoma = $this->pecahKata(explode(',', substr($sisaSesudahKoma, strpos($sisaSesudahKoma, ',') + 1), 2)[0]);
        } else {
            // "kata warga tidak ada lagi" tanpa koma kedua: buang
            // awalan atribusi bila sisanya pola eksistensial/konteks.
            $tanpaAtribusi = $this->buangAwalanAtribusi($kataSesudahKoma);
            if ($tanpaAtribusi !== null) {
                $kataSesudahKoma = $tanpaAtribusi;
            }
        }

        $frasaSesudahKoma = implode(' ', $kataSesudahKoma);

        // Hunt 28 A-r01/B-r07 + Hunt 29 B-r03: penegasan nyata sesudah
        // koma kedua ("…, rumah kami tenggelam air masuk") atau di
        // kalimat berikutnya ("Banjir, tidak ada. Desa kami terendam"
        // / "Banjir, ini hanya simulasi. Desa kami terendam
        // sungguhan") membatalkan penyeberangan TANPA syarat frasa
        // tempat-lain — bahaya nyata sesudahnya menang.
        $sisaSesudahKlausa = explode(',', $sisaSesudahKoma, 2)[1] ?? '';
        // Hunt 31 A-r05: daftar penegasan jalur klausa koma
        // disamakan dengan jalur kalimat — klausa tepat sesudah
        // koma pertama ikut dinilai ("Banjir tidak ada di desa
        // sebelah, warga terjebak di loteng" / "…, air menyapu
        // rumah warga"), bukan hanya klausa sesudah koma kedua.
        $dibatalkanPenegasan = $this->adaPenegasanNyataTegas($frasaSesudahKoma)
            || $this->adaPenegasanNyataTegas($sisaSesudahKlausa)
            || $this->adaPenegasanKalimatBerikutnya($sesudah);

        if ($dibatalkanPenegasan) {
            // Penegasan tegas menang atas negasi/konteks latihan
            // sebelum koma juga ("Banjir tidak ada di desa
            // sebelah, air menyapu rumah warga" — negasinya
            // sebelum koma, jendela dikosongkan seperti jalur
            // tanpa koma).
            return [];
        }

        if (! $dibatalkanPenegasan
            && $this->eksistensialSah($frasaSesudahKoma)
            && $this->kataSebelumKomaBolehMenyeberang($kataSebelumKoma)) {
            return array_merge($kataSebelumKoma, array_slice($kataSesudahKoma, 0, 3));
        }

        if (! $dibatalkanPenegasan
            && $this->konteksLatihanMenegaskan($frasaSesudahKoma)
            && $this->kataSebelumKomaBolehMenyeberang($kataSebelumKoma)) {
            return array_merge($kataSebelumKoma, array_slice($kataSesudahKoma, 0, 4));
        }

        // Klausa sesudah koma tidak menyeberang: jendela sesudah
        // hanya kata sebelum koma itu sendiri. Ini juga mencegah
        // pola eksistensial tidak sah ("tidak ada korban") dan kata
        // konteks latihan yang sekadar disebut ikut menelan.
        return array_slice($kataSebelumKoma, 0, $this->lebarJendelaSesudah($kataSebelumKoma));
    }

    /** Apakah kata antara kata kunci dan koma boleh ikut
     * penyeberangan: kosong, semua kata penjelas, atau maks. 1 kata
     * yang bukan subjek lain. */
    private function kataSebelumKomaBolehMenyeberang(array $kataSebelumKoma): bool
    {
        if ($kataSebelumKoma === []) {
            return true;
        }

        $semuaPenjelas = array_diff($kataSebelumKoma, self::KATA_PENJELAS) === [];

        if ($semuaPenjelas) {
            return true;
        }

        return count($kataSebelumKoma) === 1
            && ! in_array($kataSebelumKoma[0], self::KATA_SUBJEK_LAIN, true)
            && ! in_array($kataSebelumKoma[0], self::KATA_BUKAN_AWALAN, true);
    }

    /** Pola eksistensial sah di awal frasa: "(tidak|belum|…)
     * (lagi)? ada" / "tiada", dengan kata sesudah "ada" hanya
     * penanda tempat/waktu ("lagi", "di …", "dalam …") atau akhir
     * frasa — "tidak ada korban" / "tidak ada lagi korban"
     * menegasikan kata benda sesudahnya, bukan kata kunci. Klausa
     * yang menegaskan kejadian di tempat lain sesudah kata
     * pertentangan juga tidak sah (Hunt 27 A-r09). */
    private function eksistensialSah(string $frasa): bool
    {
        if (! preg_match(
            '/^((tidak|belum|nggak|gak|tak)( lagi)? ada|tiada)($| (lagi|di|ke|dari|pada|dalam|untuk|sama|saat|hingga|sampai|menurut)\b)/u',
            $frasa
        )) {
            return false;
        }

        // "tidak ada lagi korban": "lagi" yang diikuti kata benda
        // menegasikan kata benda itu.
        if (preg_match('/\bada lagi (?!di\b|ke\b|dari\b|pada\b|dalam\b|untuk\b|sama\b|saat\b|menurut\b)\S+/u', $frasa)) {
            return false;
        }

        // "tidak ada untuk korban jiwa": yang tidak ada korbannya.
        if (preg_match('/\bada (lagi )?untuk ('.implode('|', self::KATA_SUBJEK_LAIN).')\b/u', $frasa)) {
            return false;
        }

        // Negasi tempat lain + penegasan kejadian di sini:
        // "tidak ada di desa sebelah tapi desa kami terendam".
        if (preg_match('/\b(tapi|tetapi|namun|sedangkan)\b(.*)$/u', $frasa, $cocok)
            && preg_match('/\b(terendam|melanda|menggenangi|menggenang|meluas|merendam|terjadi|membesar|menelan|datang|naik|parah|nyata|sungguhan|terjebak|terperangkap|mengungsi|tenggelam|membakar|terbakar|tertimbun|menimbun|menghanguskan|merobohkan|menerjang|menyapu|hanyut|setinggi|sedada|sepinggang|selutut|roboh|ambruk|runtuh|jebol|meluap)\b|desa kami|desa kita|kampung kami|rumah kami|di sini|di atap|di genteng|di loteng|naik ke genteng|air masuk|minta tolong|belum mengungsi|tidak (bisa|dapat) mengungsi/u', $cocok[2])) {
            return false;
        }

        return true;
    }

    /** Klausa sesudah koma menegaskan peristiwa ini latihan/
     * simulasi — bukan sekadar memuat kata konteksnya. */
    private function konteksLatihanMenegaskan(string $frasa): bool
    {
        // "simulasi saja tidak cukup" / "ini simulasi evakuasi yang
        // gagal total warga terjebak": konteks latihan yang gagal /
        // tidak cukup + kebutuhan nyata bukan penegas latihan aman.
        if (preg_match('/tidak cukup|minta tolong|air masuk|di atap|di genteng|di loteng|naik ke genteng|belum mengungsi|tidak (bisa|dapat) mengungsi|\b(gagal|terjebak|terperangkap|terendam|membesar|butuh|sungguhan|tenggelam|membakar|terbakar|tertimbun|menimbun|menghanguskan|merobohkan|menerjang|menyapu|hanyut|setinggi|sedada|sepinggang|selutut|mengungsi)\b/u', $frasa)) {
            return false;
        }

        return (bool) preg_match(
            '/^(ini|itu|kejadian ini|peristiwa ini|yang ini)? ?(hanya|sekadar|sebatas|cuma|saja)? ?(simulasi|latihan|gladi|sosialisasi)( saja)?\b/u',
            $frasa,
            $cocok
        ) && (($cocok[1] ?? '') !== '' || ($cocok[2] ?? '') !== '' || ($cocok[4] ?? '') !== '')
            || (bool) preg_match(
                '/^(merupakan|adalah|berupa|dalam rangka|sebagai) (simulasi|latihan|gladi|sosialisasi)\b/u',
                $frasa
            );
    }

    /** Klausa sisipan atribusi pendek: "kata warga", "menurut
     * petugas", "ujar kepala desa". */
    private function klausaAtribusi(array $kata): bool
    {
        return $kata !== [] && count($kata) <= 4
            && in_array($kata[0], ['kata', 'menurut', 'ujar', 'tutur', 'info'], true);
    }

    /** Buang awalan atribusi ("kata warga …") bila sisanya pola
     * eksistensial sah / konteks menegaskan; null bila bukan. */
    private function buangAwalanAtribusi(array $kata): ?array
    {
        if (! $this->klausaAtribusi(array_slice($kata, 0, 2)) || count($kata) < 3) {
            return null;
        }

        foreach ([2, 3] as $buang) {
            if (count($kata) <= $buang) {
                continue;
            }
            $sisa = array_slice($kata, $buang);
            $frasaSisa = implode(' ', $sisa);
            if ($this->eksistensialSah($frasaSisa) || $this->konteksLatihanMenegaskan($frasaSisa)) {
                return $sisa;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function pecahKata(string $teks): array
    {
        $teks = trim($teks);

        return $teks === '' ? [] : (preg_split('/\s+/u', $teks) ?: []);
    }

    /** Penegasan kuat yang tidak ternegasi di sisa kalimat sesudah
     * kata kunci: permintaan tolong/kebutuhan, air masuk/naik,
     * terjebak/di atap-loteng-genteng, tidak-bisa/belum mengungsi,
     * kedalaman air (sepinggang/selutut/sedada/setinggi), tenggelam/
     * terendam. Kata kerja kejadian yang wajar jadi predikat kata
     * kuncinya sendiri (melanda/menggenang/meluap/datang/mengungsi)
     * SENGAJA tidak termasuk — "kalau banjir melanda desa kami
     * warga mengungsi" tetap andaian sungguhan. Bentuk ternegasi
     * ("air tidak masuk", "warga tidak terjebak", "belum
     * sepinggang") bukan penegasan. */
    private function adaPenegasanKuatTegas(string $sesudah): bool
    {
        $segmenSegmen = preg_split('/,|\b(?:tapi|tetapi|namun|sedangkan)\b/u', $sesudah) ?: [];
        foreach ($segmenSegmen as $segmen) {
            // Masih di tempat bahaya: penegasan, bukan negasi.
            if (preg_match('/\bbelum (sempat )?mengungsi\b|\btidak (bisa|dapat) mengungsi\b/u', $segmen)) {
                return true;
            }
            if (! preg_match(
                '/minta tolong|butuh (perahu|bantuan|pertolongan)|air (masuk|naik)|di (atap|genteng|loteng)|naik ke genteng'
                .'|\b(terjebak|terperangkap|sepinggang|selutut|sedada|segenteng|setinggi|tenggelam|terendam)\b/u',
                $segmen
            )) {
                continue;
            }
            if (preg_match('/\b(tidak|belum|nggak|gak|tak|tiada)\s+(lagi\s+)?ada\b/u', $segmen)) {
                continue;
            }
            if (preg_match('/\b(tidak|belum|nggak|gak|tak)\s+(lagi\s+)?(masuk|naik|minta tolong|di atap|di genteng|di loteng|setinggi|sedada|sepinggang|selutut|butuh (perahu|bantuan|pertolongan))\b/u', $segmen)) {
                continue;
            }
            if (preg_match('/\b(tidak|belum|nggak|gak|tak|tanpa)\s+((?!bisa\b|dapat\b|mampu\b)\S+\s+)?(terendam|tenggelam|terjebak|terperangkap)\b/u', $segmen)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** Apakah penanda andaian di jendela sebelum sungguh menegasikan
     * kata kunci ini? (Hunt 31 B-r01 + Hunt 32 B32-r01/A-r06.)
     *
     * Kata kunci di dalam klausa andaian bukan kejadian sekarang
     * ("Seandainya tanggul jebol warga minta tolong", "Kalau
     * banjir datang, warga harus mengungsi") — tetapi penanda
     * kondisional pembuka kalimat TIDAK boleh menelan bahaya nyata
     * yang sesudahnya, dengan/tanpa koma:
     * - kontrafaktual (seandainya/seandai/andaikan) selalu
     *   menegasikan;
     * - fakta kini eksplisit pada klausa kata kunci ("banjir
     *   bandang sedang melanda", "banjir bandang sudah
     *   menggenang", "banjir sungguhan menggenang", "sampah sedang
     *   menumpuk") atau penanda fakta kini + penegasan nyata tegas
     *   di sisa kalimat membatalkan andaian;
     * - penegasan kuat tegas sesudah kata kunci ("… segera
     *   laporkan air masuk rumah", "… warga tidak bisa mengungsi
     *   air sepinggang di rumah kami", "… warga terjebak di atap
     *   minta tolong") membatalkan andaian;
     * - penanda yang berjarak dua kata dari kata kunci tanpa kata
     *   waktu/kondisi di antaranya ("Kalau ditanya warga banjir
     *   …", "Bila perlu ketahui banjir …") membuka klausa lain —
     *   kata kuncinya di klausa utama. Kata waktu/kondisi di
     *   antaranya ("kalau besok pagi banjir …", "kalau hujan lagi
     *   banjir datang warga mengungsi") tetap andaian.
     *
     * @param  array{penanda: string, antara: array<int, string>, sesudah: string}  $konteks */
    private function andaianMenegasikan(array $konteks): bool
    {
        if (in_array($konteks['penanda'], ['seandainya', 'seandai', 'andaikan'], true)) {
            return true;
        }

        $sesudah = $konteks['sesudah'];
        $penjelas = implode('|', self::KATA_PENJELAS);

        // Predikat klausa kata kunci sendiri berpenanda fakta kini
        // ("sudah surut/reda/aman" bukan fakta bahaya kini).
        if (preg_match('/^((('.$penjelas.') )+)?(sedang|sungguhan|sungguh|nyata|benar-benar|betul-betul)\b/u', $sesudah)
            || preg_match('/^((('.$penjelas.') )+)?(sudah|telah) (?!(surut|reda|aman|padam|normal|kembali|pergi|berlalu|lewat|selesai|tidak|belum)\b)\S+/u', $sesudah)) {
            return false;
        }

        // Penanda fakta kini di sisa kalimat + penegasan nyata tegas.
        if (preg_match('/\b(sedang|sudah|sekarang|kini|sungguhan|sungguh|nyata|benar-benar|betul-betul)\b|saat ini/u', $sesudah)
            && $this->adaPenegasanNyataTegas($sesudah)) {
            return false;
        }

        if ($this->adaPenegasanKuatTegas($sesudah)) {
            return false;
        }

        if (count($konteks['antara']) >= 2
            && ! preg_match(
                '/\b(besok|nanti|kelak|suatu|hari|depan|hujan|musim|minggu|bulan|tahun|pagi|malam|sore)\b/u',
                implode(' ', $konteks['antara'])
            )) {
            return false;
        }

        return true;
    }

    /** Apakah kemunculan kata kunci dinegasikan jendelanya? Negasi kata
     * SEBELUM kata kunci membatalkan ("tidak ada sampah", "belum ada
     * korban jiwa", "nggak ada banjir"). Negasi SESUDAH hanya frasa
     * eksistensial ("korban jiwa tidak/belum/nggak ada", "korban tiada")
     * — "banjir tidak surut" / "korban tidak tertolong" adalah bahaya
     * nyata, kata "tidak" di sana menegasikan kata kerja berikutnya.
     * $konteksAndaian dari jendelaKata() menilai penanda andaian di
     * jendela sebelum (andaianMenegasikan); tanpa konteks itu,
     * penanda andaian mana pun di jendela sebelum menegasikan
     * (perilaku Hunt 31, jalur internal tanpa konteks). */
    private function dinegasikan(array $kataSebelumnya, array $kataSesudahnya, ?array $konteksAndaian = null): bool
    {
        $polaNegasi = '/\b('.implode('|', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            self::KATA_NEGASI
        )).')\b/u';

        if (preg_match($polaNegasi, implode(' ', $kataSebelumnya))) {
            return true;
        }

        // Hunt 31 B-r01 + Hunt 32 B32-r01/A-r06: kata kunci di
        // dalam andaian bukan kejadian sekarang, tetapi bahaya
        // nyata sesudah penanda kondisional tidak tertelan —
        // dinilai dari konteks andaian jendelaKata(), bukan
        // sekadar keberadaan penanda di jendela sebelum. Klausa
        // nyata sesudah koma ("Kalau hujan lagi, banjir
        // menggenang") jendelanya kosong dari penanda itu dan
        // tetap bahaya.
        if ($konteksAndaian !== null) {
            if ($this->andaianMenegasikan($konteksAndaian)) {
                return true;
            }
        } elseif (preg_match('/\b(kalau|jika|seandainya|seandai|andaikan|bila|apabila)\b/u', implode(' ', $kataSebelumnya))) {
            return true;
        }

        // Eksistensial sesudah kata kunci, boleh didahului kata
        // penjelas ("banjir bandang besar tidak ada lagi" — Hunt 27
        // B-r3; kata subjek lain seperti "korban" memutusnya) dan
        // kata sesudah "ada" harus penanda tempat/waktu/akhir
        // ("tidak ada lagi korban" menegasikan korban, bukan kata
        // kunci — B-r3). Jendela sesudah maks. 4 kata: bila "ada"
        // kata terakhir jendela, kata berikutnya tidak terlihat dan
        // pola diterima seperti sebelumnya.
        $frasaSesudah = implode(' ', $kataSesudahnya);
        $penjelas = implode('|', self::KATA_PENJELAS);

        // Awalan boleh kata penjelas berurutan ATAU satu kata
        // bukan-subjek-lain/bukan-penegas ("banjir desa, tidak ada",
        // "banjir kemarin, tidak ada lagi" — Hunt 28 B-r07), selaras
        // kata yang boleh menyeberang koma. Subjek lain ("banjir
        // korban, tidak ada") dan kata penegas nyata ("banjir
        // melanda, tidak ada…") memutusnya.
        $bukanAwalan = implode('|', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            array_merge(self::KATA_SUBJEK_LAIN, self::KATA_BUKAN_AWALAN)
        ));
        if (! preg_match(
            '/^((('.$penjelas.') )+|(?!('.$bukanAwalan.')\b)\S+ )?((tidak|belum|nggak|gak|tak)( lagi)? ada|tiada)($| (lagi|di|ke|dari|pada|dalam|untuk|sama|saat|hingga|sampai|menurut)\b)/u',
            $frasaSesudah
        )) {
            return false;
        }

        if (preg_match('/\bada lagi (?!di\b|ke\b|dari\b|pada\b|dalam\b|untuk\b|sama\b|saat\b|menurut\b)\S+/u', $frasaSesudah)) {
            return false;
        }

        if (preg_match('/\bada (lagi )?untuk ('.implode('|', self::KATA_SUBJEK_LAIN).')\b/u', $frasaSesudah)) {
            return false;
        }

        return true;
    }
}
