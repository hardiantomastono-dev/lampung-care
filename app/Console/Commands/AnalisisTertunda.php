<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Services\AiAgent\AiAgentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Backfill Agen AI: analisis laporan baru_masuk/diperiksa_ai/menunggu_admin yang
 * belum pernah dianalisis (ai_analyzed_at null), satu per satu dengan jeda supaya
 * Gemini tidak dihantam beruntun. */
class AnalisisTertunda extends Command
{
    protected $signature = 'ai:analisis-tertunda {--limit=0 : Batasi jumlah laporan yang dianalisis (0 = semua)} {--jeda=1 : Jeda antar laporan dalam detik (0 = tanpa jeda)}';

    protected $description = 'Analisis laporan baru_masuk/diperiksa_ai/menunggu_admin yang belum pernah dianalisis (backfill Agen AI).';

    public function handle(AiAgentService $service): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $jeda = max(0, (int) $this->option('jeda'));

        // Kunci proses (TTL 8 jam, dilepas di finally): dua proses bersamaan tidak
        // menganalisis laporan yang sama dua kali, dan backfill panjang tidak
        // kehabisan kunci di tengah jalan.
        $kunci = Cache::lock('ai:analisis-tertunda', 8 * 3600);

        if (! $kunci->acquire()) {
            $this->error('Proses ai:analisis-tertunda lain sedang berjalan — batal supaya tidak menganalisis laporan yang sama dua kali.');

            return self::FAILURE;
        }

        try {
            return $this->jalankan($service, $limit, $jeda);
        } finally {
            $kunci->release();
        }
    }

    private function jalankan(AiAgentService $service, int $limit, int $jeda): int
    {
        $query = Report::whereIn('status', [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN])
            // Menunggu_admin + ai_analyzed_at null ikut di-backfill — status itu
            // biasanya sudah teranalisis, tapi laporan lama / hasil regresi bisa
            // sampai di menunggu_admin tanpa jejak analisis.
            ->whereNull('ai_analyzed_at')
            ->orderBy('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $sukses = 0;
        $gagal = 0;
        $diproses = 0;

        // Lazy (chunk 100), bukan ->get() sekaligus — backfill ribuan laporan lama
        // tidak boleh memuat semuanya ke memori.
        foreach ($query->lazy(100) as $report) {
            if ($diproses > 0 && $jeda > 0) {
                sleep($jeda);
            }

            $diproses++;

            if ($service->analyze($report)) {
                $sukses++;
                $this->info("OK {$report->tracking_code}: analisis selesai.");
            } else {
                $gagal++;
                $this->warn("GAGAL {$report->tracking_code}: analisis tidak selesai, laporan dibiarkan apa adanya.");
            }
        }

        if ($diproses === 0) {
            $this->info('Tidak ada laporan tertunda untuk dianalisis.');

            return self::SUCCESS;
        }

        $this->info("Selesai: {$sukses} berhasil, {$gagal} gagal, dari {$diproses} laporan tertunda.");

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
