<?php

namespace App\Jobs;

use App\Models\Report;
use App\Services\AiAgent\AiAgentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Job analisis Agen AI. Jangan kirim asinkron tanpa worker berjalan — analisis
 * dipanggil sinkron; job ini hanya pembungkus analyzeDenganHasil(). */
class AnalyzeReportJob implements ShouldQueue
{
    use Queueable;

    /** Hunt 30 B-r04/C-r13: token sekali-pakai dari pemanggil sinkron
     * (tombol analisis ulang) supaya kode hasil service bisa dibaca
     * pemanggil — dispatchSync() sendiri tidak mengembalikan nilai
     * handle(), dan inferensi dari keadaan segar menelan kegagalan
     * sungguhan / mengklaim keberhasilan admin lain. */
    public function __construct(
        public Report $report,
        public ?string $tokenHasil = null,
    ) {}

    /** Jalankan analisis; kembalikan kode hasil AiAgentService
     * (HASIL_OK / HASIL_STATUS_BERUBAH / HASIL_DIBUANG_STATUS_BERUBAH /
     * HASIL_GAGAL) dan titipkan kode yang sama di cache bila pemanggil
     * memberi token hasil. */
    public function handle(AiAgentService $service): string
    {
        $hasil = $service->analyzeDenganHasil($this->report);

        if ($this->tokenHasil !== null && $this->tokenHasil !== '') {
            try {
                Cache::put('analisis-hasil:'.$this->tokenHasil, $hasil, 300);
            } catch (\Throwable $e) {
                // Fail-soft: pemanggil membaca token kosong sebagai
                // hasil TIDAK TERKONFIRMASI (Hunt 31 SEDANG 3 —
                // audit/flash berredaksi tidak terkonfirmasi, hasil
                // mungkin sudah tersimpan; slot tidak kembali),
                // bukan kegagalan pasti dan bukan keberhasilan
                // tebakan.
                Log::warning('Kode hasil analisis gagal dititipkan ke cache', [
                    'jenis' => class_basename($e),
                    'report_id' => $this->report->getKey(),
                ]);
            }
        }

        return $hasil;
    }
}
