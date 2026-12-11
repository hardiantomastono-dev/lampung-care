<?php

namespace App\Services\AiAgent;

use App\Models\Report;

/** Tool Agen AI: saran urgensi dari kata kunci bahaya/kosmetik + flag is_darurat.
 * Sengaja sempit: tanpa tanda bahaya jelas, hampir semua jatuh ke 'sedang'. */
class UrgencyAssessor
{
    use TeksPencarianNegasi;

    /** Kata/frasa yang menandakan bahaya langsung → urgensi tinggi. */
    private const KATA_BAHAYA = [
        'banjir', 'longsor', 'kebakaran', 'terbakar', 'ledakan', 'gempa',
        'tanah bergerak', 'tanggul jebol', 'sungai meluap',
        'jembatan retak', 'jembatan runtuh', 'jembatan ambruk',
        'jalan putus', 'jalan amblas',
        'korban', 'meninggal', 'luka berat', 'keracunan', 'wabah',
        'listrik padam', 'mati lampu', 'pemadaman listrik',
        'kabel terbakar', 'tiang listrik roboh',
        'pohon tumbang', 'gas bocor',
        'kebanjiran',
        // H13-M16: 'air meluap'/'genangan'/'menggenangi' (bukan
        // hanya 'sungai meluap') + urutan terbalik 'mati listrik'.
        'air meluap', 'genangan', 'menggenangi', 'mati listrik',
    ];

    /** Kata/frasa kosmetik/minor → urgensi rendah (bila tanpa bahaya). */
    private const KATA_MINOR = [
        'rumput liar', 'cat pudar', 'cat memudar', 'pagar berkarat',
        'taman kotor', 'papan nama rusak', 'baliho rusak',
    ];

    /** Kata konteks latihan/simulasi: kata bahaya di konteks ini bukan bahaya nyata,
     * jangan jadikan urgensi tinggi. */
    private const KATA_KONTEKS_LATIHAN = [
        'simulasi', 'latihan', 'gladi', 'sosialisasi',
    ];

    /** @return array{urgency: string, alasan: string} */
    public function assess(Report $report): array
    {
        if ($report->is_darurat) {
            return [
                'urgency' => 'tinggi',
                'alasan' => 'Laporan ditandai darurat oleh pelapor (sinyal lemah: checkbox publik — admin memutuskan urgensi final).',
            ];
        }

        $teks = $this->teksPencarian($report);

        foreach (self::KATA_BAHAYA as $kata) {
            if ($this->mengandung($teks, $kata)) {
                return [
                    'urgency' => 'tinggi',
                    'alasan' => 'Kata kunci bahaya yang cocok: '.$kata.'.',
                ];
            }
        }

        foreach (self::KATA_MINOR as $kata) {
            if ($this->mengandung($teks, $kata)) {
                return [
                    'urgency' => 'rendah',
                    'alasan' => 'Tidak ada tanda bahaya; hanya keluhan minor: '.$kata.'.',
                ];
            }
        }

        return [
            'urgency' => 'sedang',
            'alasan' => 'Tidak ada kata kunci bahaya maupun minor; urgensi default sedang.',
        ];
    }

    /** Apakah $teks mengandung $kata sebagai kata/frasa utuh? Bila semua
     * kemunculan dinegasikan (TeksPencarianNegasi::dinegasikan) atau
     * berkonteks latihan/simulasi di jendela yang sama → tidak cocok. */
    private function mengandung(string $teks, string $kata): bool
    {
        $pola = '/\b'.preg_quote(mb_strtolower($kata), '/').'\b/u';

        if (! preg_match_all($pola, $teks, $cocok, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $polaKonteks = '/\b('.implode('|', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            self::KATA_KONTEKS_LATIHAN
        )).')\b/u';

        foreach ($cocok[0] as [, $posisiByte]) {
            [$kataSebelumnya, $kataSesudahnya, $konteksAndaian] = $this->jendelaKata($teks, $posisiByte, strlen($kata));

            if ($this->dinegasikan($kataSebelumnya, $kataSesudahnya, $konteksAndaian)) {
                continue;
            }

            // Konteks latihan dilihat di kedua sisi jendela yang sama
            // ("simulasi banjir" maupun "banjir simulasi" bukan bahaya
            // nyata), tetap tidak menyeberang batas kalimat.
            if (preg_match($polaKonteks, implode(' ', array_merge($kataSebelumnya, $kataSesudahnya)))) {
                continue;
            }

            return true;
        }

        return false;
    }
}
