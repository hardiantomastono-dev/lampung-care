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

/**
 * ZIP #95: halaman sukses QR TERPISAH (/lapor/berhasil) — permintaan
 * user 8 Des 2026. Sesudah laporan terkirim, warga dialihkan ke
 * halaman sendiri (ucapan berhasil + kode lacak besar + Salin Kode +
 * QR + cara memantau, semua di tengah); banner sukses lama di atas
 * form /lapor dihapus.
 *
 * KEAMANAN kode lacak rahasia: URL halaman sukses TIDAK memuat kode
 * mentah — kode hanya ada di session pengirim berumur 30 menit.
 * Akses langsung tanpa session pengiriman yang masih hidup (atau
 * sesudah kedaluwarsa) tidak menampilkan kode siapa pun.
 */
class Zip95HalamanSuksesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_kirim_redirect_ke_halaman_sukses_tanpa_kode_di_url(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $post = $this->post('/lapor', $this->validPayload());

        $report = Report::first();
        $this->assertNotNull($report);

        // Redirect ke halaman terpisah; URL tujuan bersih dari kode.
        $post->assertStatus(302)->assertRedirectContains('/lapor/berhasil');
        $this->assertStringNotContainsString(
            $report->tracking_code,
            (string) $post->headers->get('Location')
        );

        // Kode hanya di session pengirim, dengan kedaluwarsa ~30 menit.
        // H20-r12: session kini antrean per kiriman (ref => entri).
        $post->assertSessionHas('laporan_berhasil', function ($data) use ($report) {
            $entri = is_array($data) ? (array_values($data)[0] ?? null) : null;

            return is_array($entri)
                && ($entri['tracking_code'] ?? null) === $report->tracking_code
                && is_int($entri['kedaluwarsa_pada'] ?? null)
                && $entri['kedaluwarsa_pada'] > now()->addMinutes(29)->timestamp
                && $entri['kedaluwarsa_pada'] <= now()->addMinutes(30)->timestamp;
        });
        // Flash lama tidak dipakai lagi.
        $post->assertSessionMissing('tracking_code');
        $post->assertSessionMissing('tracking_qr');

        // Agen AI tetap jalan sesudah kirim (status menunggu_admin).
        $this->assertSame('menunggu_admin', $report->status);
    }

    public function test_halaman_sukses_menampilkan_kode_besar_salin_dan_qr_benar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())->assertRedirectContains('/lapor/berhasil');
        $report = Report::firstOrFail();

        $expectedQr = app(QrCodeGenerator::class)->dataUri(
            route('track.show', ['kode' => $report->tracking_code])
        );

        $response = $this->get('/lapor/berhasil')->assertOk();
        $response->assertHeader('Cache-Control', 'no-store, private');
        $html = $response->getContent();

        $this->assertStringContainsString('Laporan Berhasil Terkirim', $html);
        // Kode besar + tombol Salin Kode (data-copy untuk app.js).
        $this->assertMatchesRegularExpression(
            '/<p class="lapor-berhasil-code"><span class="track-code">'.preg_quote($report->tracking_code, '/').'<\/span><\/p>/',
            $html
        );
        $this->assertStringContainsString('data-copy="'.$report->tracking_code.'"', $html);
        $this->assertStringContainsString('Salin Kode', $html);
        // QR persis QR URL lacak kode itu.
        $this->assertStringContainsString('track-qr', $html);
        $this->assertStringContainsString($expectedQr, $html);
        // Keterangan cara memantau + peringatan umur halaman.
        $this->assertStringContainsString('Cara memantau', $html);
        $this->assertStringContainsString('Riwayat Saya', $html);
        $this->assertStringContainsString('30 menit', $html);
        // Tombol Beranda / Lacak Laporan.
        $this->assertMatchesRegularExpression('/<a class="btn y" href="[^"]*\/lacak">Lacak Laporan<\/a>/', $html);
        $this->assertMatchesRegularExpression('/<a class="btn" href="[^"]*">Beranda<\/a>/', $html);
        // Form Lapor TIDAK ikut tampil di halaman sukses.
        $this->assertStringNotContainsString('id="fm"', $html);

        // Refresh dalam sesi yang sama tetap menampilkan kode yang sama.
        $this->get('/lapor/berhasil')
            ->assertOk()
            ->assertSee($report->tracking_code, false);
    }

    public function test_akses_langsung_tanpa_sesi_tidak_menampilkan_kode(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Ada laporan orang lain di database — kodenya tidak boleh
        // bocor lewat halaman sukses tanpa session pengiriman.
        $report = $this->createReport();

        $this->get('/lapor/berhasil')
            ->assertRedirect('/lapor')
            ->assertSessionHas('error');

        $this->get('/lapor')
            ->assertOk()
            ->assertSee('Halaman laporan berhasil hanya bisa dibuka', false)
            ->assertDontSee($report->tracking_code, false)
            ->assertDontSee('track-qr', false);
    }

    public function test_sesi_kedaluwarsa_tidak_bisa_menampilkan_kode_lagi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        $this->withSession(['laporan_berhasil' => [
            'tracking_code' => $report->tracking_code,
            'kedaluwarsa_pada' => now()->subMinute()->timestamp,
        ]])
            ->get('/lapor/berhasil')
            ->assertRedirect('/lapor')
            ->assertSessionMissing('laporan_berhasil');

        $this->get('/lapor')
            ->assertOk()
            ->assertDontSee($report->tracking_code, false);
    }

    public function test_sesi_menunjuk_kode_tak_dikenal_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->withSession(['laporan_berhasil' => [
            'tracking_code' => 'LC-XXXXXXXX',
            'kedaluwarsa_pada' => now()->addMinutes(30)->timestamp,
        ]])
            ->get('/lapor/berhasil')
            ->assertRedirect('/lapor')
            ->assertSessionMissing('laporan_berhasil');
    }

    public function test_form_lapor_bersih_tanpa_banner_sukses_lama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())->assertRedirectContains('/lapor/berhasil');
        $report = Report::firstOrFail();

        // Sesudah kirim, form /lapor bersih: tanpa banner lama, tanpa
        // kode, tanpa QR — form kosong siap laporan berikutnya.
        $this->get('/lapor')
            ->assertOk()
            ->assertSee('id="fm"', false)
            ->assertDontSee('track-success', false)
            ->assertDontSee('track-qr', false)
            ->assertDontSee($report->tracking_code, false);
    }

    public function test_validasi_gagal_tetap_kembali_ke_form_dengan_error_dan_isian(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // GET dulu supaya redirect back() kembali ke /lapor (pola
        // SecurityHuntTest::test_xss_old_input_di_escape_saat_validasi_gagal).
        $this->get('/lapor')->assertOk();

        $response = $this->post('/lapor', $this->validPayload([
            'title' => 'pendek',
        ]));

        $response->assertRedirect('/lapor');
        $this->assertSame(0, Report::count());

        // Form kembali dengan error + isian lama (bukan halaman
        // sukses). Assertion session sengaja tidak diselipkan di
        // antara POST dan GET ini — flash error/isian hanya hidup
        // satu request (pola SecurityHuntTest).
        $this->get('/lapor')
            ->assertOk()
            ->assertSee('Judul laporan minimal 10 karakter.', false)
            ->assertSee('value="pendek"', false);
        $this->assertNull(session('laporan_berhasil'));
    }
}
