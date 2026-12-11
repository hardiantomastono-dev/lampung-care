<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\Story;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ClearDemoReports extends Command
{
    protected $signature = 'demo:clear';

    protected $description = 'Hapus semua data demo (laporan + cerita DATA DEMO, laporan terikat akun demo, dan akun demo juri) beserta foto dan riwayatnya — jalankan sebelum deploy ke produksi / sesudah penjurian.';

    /** Hapus laporan + cerita demo, laporan terikat akun demo juri, dukungan
     * akun demo, sesi akun demo, dan akun demo itu sendiri (Hunt 22 M8/r01:
     * bypass kode akun is_demo tidak boleh tertinggal sesudah bersih-bersih);
     * data asli tidak disentuh. Baris dihapus dalam satu transaksi, file
     * sesudah commit, placeholder.jpg tidak pernah dihapus. Latch
     * demo-keluar (M2) sengaja TIDAK direset. */
    public function handle(): int
    {
        $akunDemo = Schema::hasColumn('users', 'is_demo')
            ? User::where('is_demo', true)->get()
            : collect();
        $idAkunDemo = $akunDemo->pluck('id')->all();

        // Laporan demo = definisi demo efektif satu sumber (Hunt 24):
        // bertanda is_demo ATAU terikat akun demo (laporan lama sebelum
        // penandaan M9). Scope butuh kolom users.is_demo — database lama
        // yang belum migrasi jatuh ke flag laporan saja.
        $demos = (Schema::hasColumn('users', 'is_demo')
            ? Report::demoEfektif()
            : Report::where('is_demo', true))->get();
        $ceritaDemo = Story::where('is_demo', true)->get();

        if ($demos->isEmpty() && $ceritaDemo->isEmpty() && $akunDemo->isEmpty()) {
            $this->info('Tidak ada data demo.');

            return self::SUCCESS;
        }

        $fotoLaporan = $demos->map(fn (Report $r) => $r->photo_path)->all();
        $fotoCerita = $ceritaDemo->map(fn (Story $s) => $s->photo_path)->all();

        // Baris dulu, dalam satu transaksi.
        DB::transaction(function () use ($demos, $ceritaDemo, $akunDemo, $idAkunDemo) {
            foreach ($demos as $report) {
                // Riwayat ikut terhapus lewat foreign key cascade; hapus eksplisit
                // untuk database yang tidak menegakkan FK.
                $report->statusHistories()->delete();
                // Dukungan pada laporan demo ikut terhapus lewat FK cascade;
                // hapus eksplisit untuk database yang tidak menegakkan FK.
                $report->supports()->delete();
                $report->delete();
            }

            foreach ($ceritaDemo as $story) {
                $story->delete();
            }

            if ($idAkunDemo !== []) {
                // Dukungan akun demo pada laporan asli ikut dibersihkan
                // (akun bersama juri tidak meninggalkan jejak, r01), lalu
                // sesi + akun demo itu sendiri dihapus.
                ReportSupport::whereIn('user_id', $idAkunDemo)->delete();
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->whereIn('user_id', $idAkunDemo)->delete();
                }
                foreach ($akunDemo as $akun) {
                    $akun->delete();
                }
            }
        });

        // File sesudah commit — sentinel placeholder.jpg dijaga. Foto yang GAGAL
        // dihapus dicatat sebagai warning (path-nya) — sebelumnya kegagalan itu
        // senyap (berbeda dengan hapusFoto() yang me-log warning).
        $terhapus = 0;

        foreach (array_merge($fotoLaporan, $fotoCerita) as $path) {
            if (! is_string($path) || $path === '' || $path === 'placeholder.jpg') {
                continue;
            }

            // H20-r06: foto laporan demo di disk privat 'foto',
            // foto cerita demo di 'public' — hapus dari keduanya.
            $ada = Storage::disk('foto')->exists($path) || Storage::disk('public')->exists($path);

            if (! $ada) {
                continue;
            }

            $hapusFoto = ! Storage::disk('foto')->exists($path) || Storage::disk('foto')->delete($path);
            $hapusPublik = ! Storage::disk('public')->exists($path) || Storage::disk('public')->delete($path);

            if ($hapusFoto && $hapusPublik) {
                $terhapus++;
            } else {
                Log::warning('demo:clear: gagal menghapus foto demo.', ['path' => $path]);
                $this->warn("PERHATIAN: foto demo '{$path}' gagal dihapus — periksa izin/storage manual (file yatim ini akan ditangkap sweeper foto:bersihkan-yatim).");
            }
        }

        $this->info("Berhasil menghapus {$demos->count()} laporan demo, {$ceritaDemo->count()} cerita demo, dan {$akunDemo->count()} akun demo juri beserta laporan/dukungan/sesi terikatnya ({$terhapus} file foto ikut terhapus).");

        return self::SUCCESS;
    }
}
