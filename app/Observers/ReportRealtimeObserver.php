<?php

namespace App\Observers;

use App\Models\Report;
use App\Services\RealtimePublisher;
use App\Support\ImmediateTransaction;

/**
 * ZIP #124: laporan baru / status berubah -> kabar real-time ke
 * dashboard admin lewat Node.js. Satu titik ini menutup semua jalur
 * (kirim laporan warga, langkah Agen AI baru_masuk -> diperiksa_ai
 * -> menunggu_admin, setujui/tolak/selesai/kembalikan admin) tanpa
 * mengubah controller satu pun.
 *
 * Peristiwa diterbitkan SESUDAH transaksi commit: kabar tidak boleh
 * terkirim untuk perubahan yang batal/rollback, dan HTTP ke Node
 * tidak menahan kunci transaksi. Pola sama dengan cache tertunda
 * Setting (Hunt 32 B32-r02): transaksi mentah SQLite
 * (ImmediateTransaction, BEGIN IMMEDIATE) tidak menaikkan
 * transactionLevel() Laravel, jadi didaftarkan ke bingkai mentahnya
 * dulu; transaksi Laravel biasa memakai afterCommit; di luar
 * transaksi apa pun langsung diterbitkan.
 *
 * Laporan contoh (DATA DEMO) tidak dikabarkan — sama seperti
 * badge/toast antrean. Bila Node mati / token kosong, publisher
 * diam saja dan polling 30 detik tetap menjadi jalur utama.
 */
class ReportRealtimeObserver
{
    public function created(Report $report): void
    {
        $this->kabar('laporan_baru', $report);
    }

    public function updated(Report $report): void
    {
        if ($report->wasChanged('status')) {
            $this->kabar('status_berubah', $report);
        }
    }

    private function kabar(string $jenis, Report $report): void
    {
        if ($report->is_demo || ! app(RealtimePublisher::class)->aktif()) {
            return;
        }

        // Laporan baru yang sah hanya lahir dari request web warga.
        // Pembuatan lewat console = seeder (termasuk laporan demo,
        // yang tanda is_demo-nya baru ditulis pada save kedua
        // sesudah create) — tidak dikabarkan. Perubahan status dari
        // console (mis. perintah analisis tertunda) tetap dikabarkan.
        if ($jenis === 'laporan_baru' && app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        // Salin nilai sekarang: sesudah commit model bisa sudah
        // berubah lagi oleh langkah berikutnya (mis. Agen AI).
        $data = [
            'public_id' => $report->public_id,
            'judul' => $report->title,
            // Status bisa null di model sesaat sesudah create (nilai
            // default database belum terbaca ulang) — laporan baru
            // selalu mulai dari baru_masuk.
            'status' => $report->status ?: ($jenis === 'laporan_baru' ? Report::STATUS_BARU : null),
        ];
        $terbitkan = function () use ($jenis, $data) {
            app(RealtimePublisher::class)->terbitkanData($jenis, $data);
        };

        if (ImmediateTransaction::daftarkanSetelahTransaksi($terbitkan, function () {
            // Rollback: kabar dibuang, tidak ada yang diterbitkan.
        })) {
            return;
        }

        $koneksi = $report->getConnection();
        if ($koneksi->transactionLevel() === 0) {
            $terbitkan();

            return;
        }

        $koneksi->afterCommit($terbitkan);
    }
}
