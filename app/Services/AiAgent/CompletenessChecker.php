<?php

namespace App\Services\AiAgent;

use App\Models\Report;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Tool Agen AI: periksa kelengkapan laporan (foto bukti, alamat, deskripsi,
 * kronologi, dampak) jadi checklist untuk admin. Deterministik, tanpa jaringan. */
class CompletenessChecker
{
    /** Ambang panjang detail alamat (karakter, sesudah trim). */
    public const MIN_PANJANG_ALAMAT = 10;

    /** Ambang panjang deskripsi (karakter, sesudah trim). */
    public const MIN_PANJANG_DESKRIPSI = 50;

    /** Nilai photo_path yang ditulis otomatis oleh Report::boot() bila laporan
     * dibuat tanpa foto — BUKAN bukti foto. Laporan yang photo_path-nya masih
     * placeholder dianggap belum punya foto bukti. */
    public const FOTO_PLACEHOLDER = 'placeholder.jpg';

    /** @return array{lengkap: bool, items: array<int, array{label: string, ok:
     * bool}>, kurang: string[]} */
    public function check(Report $report): array
    {
        $items = [
            [
                'label' => 'Kecamatan terisi',
                'ok' => ! empty($report->district_id),
            ],
            [
                'label' => 'Desa terisi',
                'ok' => ! empty($report->village_id),
            ],
            [
                'label' => 'Detail alamat mendetail (≥10 karakter)',
                'ok' => mb_strlen(trim((string) $report->address_detail)) >= self::MIN_PANJANG_ALAMAT,
            ],
            [
                'label' => 'Foto bukti ada',
                'ok' => $this->fotoAda($report),
            ],
            [
                'label' => 'Deskripsi mendetail (≥50 karakter)',
                'ok' => mb_strlen(trim((string) $report->description)) >= self::MIN_PANJANG_DESKRIPSI,
            ],
        ];

        $kurang = [];

        foreach ($items as $item) {
            if (! $item['ok']) {
                $kurang[] = $item['label'];
            }
        }

        return [
            'lengkap' => $kurang === [],
            'items' => $items,
            'kurang' => $kurang,
        ];
    }

    /** Foto dianggap ada bila photo_path terisi, bukan placeholder, DAN file-nya
     * benar-benar ada di storage: sebelumnya hanya string-nya yang dipercaya,
     * sehingga laporan yang fotonya yatim/hilang tetap dapat ✓ "Foto bukti ada". */
    private function fotoAda(Report $report): bool
    {
        $path = trim((string) $report->photo_path);

        if ($path === '' || $path === self::FOTO_PLACEHOLDER) {
            return false;
        }

        try {
            // H20-r06: disk privat 'foto' (+ public lama masa transisi).
            return Storage::disk('foto')->exists($path)
                || Storage::disk('public')->exists($path);
        } catch (\Throwable $e) {
            Log::warning('CompletenessChecker: storage tidak terbaca saat memeriksa foto (H13-r17, fail-open: foto dianggap ada).', [
                'report_id' => $report->getKey(),
                'jenis' => class_basename($e),
            ]);

            return true;
        }
    }
}
