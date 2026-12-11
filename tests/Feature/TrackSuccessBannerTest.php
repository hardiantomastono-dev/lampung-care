<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #68 (Item 3) merapikan banner sukses di atas form /lapor;
 * ZIP #95 (permintaan user 8 Des 2026) MEMINDAHKANNYA ke halaman
 * sukses terpisah /lapor/berhasil — semua di tengah: ucapan berhasil
 * → kode lacak besar → tombol Salin Kode → QR → keterangan cara
 * memantau. Form /lapor sesudah kirim bersih tanpa banner lama.
 * Keamanan session/kedaluwarsa dikunci Zip95HalamanSuksesTest.
 */
class TrackSuccessBannerTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_sukses_tampil_di_halaman_terpisah_bukan_banner_di_form(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $post = $this->post('/lapor', $this->validPayload());
        $post->assertStatus(302)->assertRedirectContains('/lapor/berhasil');

        $report = Report::first();
        $this->assertNotNull($report);

        $html = $this->get('/lapor/berhasil')->assertOk()->getContent();

        // Urutan blok tengah: judul berhasil → kode besar → Salin
        // Kode → QR → keterangan cara memantau.
        $posisi = fn (string $jarum) => strpos($html, $jarum);
        $this->assertNotFalse($posisi('Laporan Berhasil Terkirim'));
        $this->assertLessThan($posisi('lapor-berhasil-code'), $posisi('Laporan Berhasil Terkirim'));
        $this->assertLessThan($posisi('Salin Kode'), $posisi('lapor-berhasil-code'));
        $this->assertLessThan($posisi('track-qr'), $posisi('Salin Kode'));
        $this->assertLessThan($posisi('Cara memantau'), $posisi('track-qr'));
        $this->assertStringContainsString('data-copy="'.$report->tracking_code.'"', $html);

        // Form /lapor bersih: banner lama + kode + QR tidak tampil.
        $form = $this->get('/lapor')->assertOk()->getContent();
        $this->assertStringNotContainsString('track-success', $form);
        $this->assertStringNotContainsString('track-qr', $form);
        $this->assertStringNotContainsString($report->tracking_code, $form);
    }
}
