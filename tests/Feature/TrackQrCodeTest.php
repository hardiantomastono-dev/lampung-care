<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Services\QrCode\QrCodeGenerator;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class TrackQrCodeTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_qr_tampil_di_halaman_sukses_dan_mengarah_ke_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #95: QR pindah dari banner di atas form ke halaman
        // sukses terpisah /lapor/berhasil (session pengirim).
        $response = $this->post('/lapor', $this->validPayload());
        $response->assertRedirectContains('/lapor/berhasil');

        $report = Report::first();
        $this->assertNotNull($report);
        $response->assertSessionHas('laporan_berhasil', fn ($data) => (array_values($data)[0]['tracking_code'] ?? null) === $report->tracking_code);
        $response->assertSessionMissing('tracking_qr');

        // QR yang tampil HARUS persis QR untuk URL lacak kode itu —
        // bukan URL lain, bukan data lain.
        $expected = app(QrCodeGenerator::class)->dataUri(
            route('track.show', ['kode' => $report->tracking_code])
        );

        $this->get('/lapor/berhasil')
            ->assertOk()
            ->assertSee('track-qr', false)
            // H20-r28: alt QR generik — kode rahasia tidak dibacakan
            // pembaca layar lewat alt (kode tetap tampil sebagai teks).
            ->assertSee('alt="Kode QR untuk melacak laporan Anda"', false)
            ->assertDontSee('alt="Kode QR untuk melacak laporan '.$report->tracking_code.'"', false)
            ->assertSee($expected, false);

        // Form Lapor sendiri bersih dari QR sesudah kirim.
        $this->get('/lapor')
            ->assertOk()
            ->assertDontSee('track-qr', false)
            ->assertDontSee($report->tracking_code, false);
    }

    public function test_qr_tidak_tampil_di_form_lapor_tanpa_session(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/lapor')
            ->assertOk()
            ->assertDontSee('track-qr');
    }

    public function test_qr_tampil_di_riwayat_terverifikasi_milik_sendiri(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        $this->post('/riwayat', [
            'kode' => strtolower($report->tracking_code),
            'wa' => '+6281234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$report->tracking_code);

        $expected = app(QrCodeGenerator::class)->dataUri(
            route('track.show', ['kode' => $report->tracking_code])
        );

        $this->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('track-qr', false)
            ->assertSee($expected, false);
    }

    public function test_qr_tidak_tampil_di_halaman_lacak_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('track-qr');
    }

    public function test_qr_tidak_tampil_di_riwayat_tanpa_verifikasi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        // Tanpa verifikasi kode+WA, halaman riwayat tidak terbuka
        // sama sekali — jadi QR milik orang lain tidak bisa dilihat.
        $this->get('/riwayat/'.$report->tracking_code)
            ->assertRedirect('/riwayat');
    }
}
