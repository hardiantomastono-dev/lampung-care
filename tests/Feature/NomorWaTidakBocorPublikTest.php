<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Item 18 (S-11): tombol/tautan chat WA berisi nomor lengkap HANYA
 * boleh tampil untuk pemilik laporan terverifikasi dan admin, bukan
 * publik. Hasil penyelidikan (2026-12-07): sudah benar di semua
 * jalur — file ini MENGUNCI fakta itu supaya tidak regresi:
 * - Report::waMeUrl() hanya dirender di view ADMIN
 *   (admin/reports/show.blade.php, di balik auth:admin) — publik
 *   tidak pernah memanggilnya.
 * - partials/track-detail hanya menampilkan $waTersamar (masker
 *   5+****+5), dan hanya Riwayat Saya yang mengopernya (pemilik
 *   terverifikasi kode+WA); /lacak publik tidak mengopernya.
 * - /api/peta/markers dan endpoint dukung tidak menyertakan WA.
 * - Tautan bagikan WA publik (wa.me/?text=...) tidak berisi nomor.
 * Tidak ada perubahan kode untuk item ini — hanya tes pengunci.
 */
class NomorWaTidakBocorPublikTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    // Nomor unik per file tes supaya assertDontSee tidak tertipu
    // data lain (nomor default MakesReports adalah 081234567890).
    private const WA_UNIK = '081299887766';

    private const WA_INTERNASIONAL = '6281299887766';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function buatLaporanDisetujui(): Report
    {
        return $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'DESKRIPSI-DISETUJUI-UNIK-12345',
            'status' => Report::STATUS_TERUSKAN,
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => self::WA_UNIK,
        ]);
    }

    /** Nomor lengkap tidak boleh muncul di halaman publik mana pun. */
    private function assertTanpaNomorLengkap($response): void
    {
        $response->assertDontSee(self::WA_UNIK)
            ->assertDontSee(self::WA_INTERNASIONAL)
            ->assertDontSee('wa.me/'.self::WA_INTERNASIONAL);
    }

    public function test_daftar_dan_detail_publik_tanpa_nomor_wa_lengkap(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanDisetujui();

        $this->assertTanpaNomorLengkap($this->get('/permasalahan')->assertOk());
        $this->assertTanpaNomorLengkap($this->get('/permasalahan/'.$report->public_id)->assertOk());

        // Tautan bagikan WA publik memang ada, tapi tanpa nomor:
        // bentuknya wa.me/?text=... (bukan wa.me/62...).
        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee('wa.me/?text=', false)
            ->assertDontSee('wa.me/'.self::WA_INTERNASIONAL);
    }

    public function test_lacak_publik_tanpa_nomor_wa_lengkap_maupun_tersamar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanDisetujui();

        // /lacak tidak mengoper $waTersamar — bahkan nomor tersamar
        // pun tidak tampil di jalur publik ini.
        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee(self::WA_UNIK)
            ->assertDontSee(self::WA_INTERNASIONAL)
            ->assertDontSee('08129****87766');
    }

    public function test_api_peta_markers_tanpa_nomor_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->buatLaporanDisetujui();

        $isi = $this->getJson('/api/peta/markers')->assertOk()->getContent();

        $this->assertStringNotContainsString(self::WA_UNIK, $isi);
        $this->assertStringNotContainsString(self::WA_INTERNASIONAL, $isi);
        $this->assertStringNotContainsString('wa.me', $isi);
    }

    public function test_riwayat_tanpa_verifikasi_tidak_menampilkan_nomor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanDisetujui();

        // Tanpa flag verifikasi sesi → dialihkan ke form, bukan
        // halaman detail — nomor tidak tampil.
        $this->get('/riwayat/'.$report->tracking_code)
            ->assertRedirect(route('riwayat.index'));
    }

    public function test_riwayat_pemilik_terverifikasi_hanya_melihat_nomor_tersamar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanDisetujui();

        $this->withSession([
            'riwayat_verified:'.$report->tracking_code => true,
            'riwayat_verified_at:'.$report->tracking_code => now()->timestamp,
        ])->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            // Pemilik terverifikasi melihat nomornya sendiri TERSAMAR.
            ->assertSee('08129****87766')
            // Nomor lengkap tetap tidak tampil, bahkan untuk pemilik.
            ->assertDontSee(self::WA_UNIK)
            ->assertDontSee(self::WA_INTERNASIONAL)
            ->assertDontSee('wa.me/'.self::WA_INTERNASIONAL);
    }

    public function test_admin_masih_bisa_melihat_tombol_hubungi_wa(): void
    {
        $report = $this->buatLaporanDisetujui();

        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        // Jalur admin memang BOLEH melihat nomor lengkap (keputusan
        // user 6 Des 2026) — tombol "Hubungi via WhatsApp" harus
        // tetap ada di detail admin.
        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('Hubungi via WhatsApp')
            ->assertSee('wa.me/'.self::WA_INTERNASIONAL, false);
    }
}
