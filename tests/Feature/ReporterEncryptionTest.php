<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Enkripsi data pelapor (temuan keamanan 2026-12-07): nama + nomor WA
 * pelapor wajib tersimpan TERENKRIPSI di database (cast 'encrypted',
 * kunci APP_KEY); pencarian / batas harian per WA memakai kolom
 * reporter_wa_hash (HMAC-SHA256 dari WA ternormalisasi).
 */
class ReporterEncryptionTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_nilai_mentah_di_db_terenkripsi_bukan_plaintext(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ]))->assertStatus(302);

        $mentah = DB::table('reports')->first();

        // Nilai mentah di database BUKAN plaintext.
        $this->assertNotSame('Budi Santoso', $mentah->reporter_name);
        $this->assertNotSame('081234567890', $mentah->reporter_wa);
        $this->assertNotEmpty($mentah->reporter_name);
        $this->assertNotEmpty($mentah->reporter_wa);

        // Tapi mendekripsi kembali ke nilai asli.
        $this->assertSame('Budi Santoso', Crypt::decryptString($mentah->reporter_name));
        $this->assertSame('081234567890', Crypt::decryptString($mentah->reporter_wa));

        // Lewat model, nilainya terbaca normal (dekripsi otomatis).
        $report = Report::first();
        $this->assertSame('Budi Santoso', $report->reporter_name);
        $this->assertSame('081234567890', $report->reporter_wa);
    }

    public function test_reporter_wa_hash_terisi_dan_cocok_hash_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ]))->assertStatus(302);

        $mentah = DB::table('reports')->first();

        $this->assertNotEmpty($mentah->reporter_wa_hash);
        $this->assertSame(64, strlen($mentah->reporter_wa_hash));
        $this->assertSame(Report::hashWa('081234567890'), $mentah->reporter_wa_hash);

        // Normalisasi: 08... / 62... / +62... menghasilkan hash sama.
        $this->assertSame(Report::hashWa('081234567890'), Report::hashWa('6281234567890'));
        $this->assertSame(Report::hashWa('081234567890'), Report::hashWa('+6281234567890'));

        // Nomor lain menghasilkan hash berbeda.
        $this->assertNotSame(Report::hashWa('081234567890'), Report::hashWa('081299988877'));
    }

    public function test_hook_boot_isi_hash_otomatis_tanpa_controller(): void
    {
        // Jalur model langsung (seperti worker konkurensi + seeder):
        // hook saving di Report::boot() mengisi reporter_wa_hash
        // otomatis — tanpa perlu controller mengisinya.
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        $mentah = DB::table('reports')->where('id', $report->id)->first();
        $this->assertSame(Report::hashWa('081234567890'), $mentah->reporter_wa_hash);
        $this->assertSame(Report::hashWa('081234567890'), $report->reporter_wa_hash);

        // Ubah WA lewat model → hook hitung ulang hash-nya.
        $report->reporter_wa = '+6281299988877';
        $report->save();

        $mentah = DB::table('reports')->where('id', $report->id)->first();
        $this->assertSame(Report::hashWa('081299988877'), $mentah->reporter_wa_hash);
        // Nilai tersimpan APA ADANYA dari input (+62...); yang
        // ternormalisasi hanya HASH-nya (hashWa menormalisasi dulu).
        $this->assertSame('+6281299988877', $report->reporter_wa);
    }

    public function test_nama_kosong_tetap_null_dan_hash_tetap_terisi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'reporter_name' => '',
            'reporter_wa' => '081234567890',
        ]))->assertStatus(302);

        $report = Report::first();
        $this->assertNull($report->reporter_name);

        $mentah = DB::table('reports')->first();
        $this->assertNull($mentah->reporter_name);
        $this->assertSame(Report::hashWa('081234567890'), $mentah->reporter_wa_hash);
    }

    public function test_batas_harian_per_wa_tetap_jalan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $wa = '081234567890';

        // 5 laporan dengan WA yang sama (batas harian per WA = 5).
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Jalan rusak parah laporan ke-{$i}",
                'reporter_wa' => $wa,
            ]))->assertStatus(302);
        }

        $this->assertSame(5, Report::count());

        // Laporan ke-6 dengan WA yang sama DITOLAK (429).
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan ke-6',
            'reporter_wa' => $wa,
        ]))->assertStatus(429);

        $this->assertSame(5, Report::count());

        // WA lain (format +62, nomor sama ternormalisasi) ikut kena
        // batas — hash membuat ketiganya terhitung satu nomor.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan +62',
            'reporter_wa' => '+6281234567890',
        ]))->assertStatus(429);

        // WA yang benar-benar lain masih bisa melapor.
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan rusak parah laporan WA lain',
            'reporter_wa' => '081299988877',
        ]))->assertStatus(302);

        $this->assertSame(6, Report::count());
    }

    public function test_verifikasi_riwayat_tetap_jalan_dengan_data_terenkripsi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        // Nilai mentah di DB terenkripsi, tapi verifikasi Riwayat
        // tetap lolos (cast mendekripsi otomatis saat dibandingkan).
        $mentah = DB::table('reports')->where('id', $report->id)->first();
        $this->assertNotSame('081234567890', $mentah->reporter_wa);

        $this->post('/riwayat', [
            'kode' => strtolower($report->tracking_code),
            'wa' => '+6281234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$report->tracking_code);

        $this->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee($report->title)
            ->assertSee('08123****67890')
            ->assertDontSee('081234567890')
            ->assertDontSee('Budi Santoso');
    }

    public function test_wa_tersamar_dan_wa_me_url_tetap_benar(): void
    {
        $report = $this->createReport([
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ]);

        $this->assertSame('08123****67890', $report->waTersamar());
        $this->assertSame('https://wa.me/6281234567890', $report->waMeUrl());

        // WA format 62... tetap tersamar + tautan sama.
        $report62 = $this->createReport(['reporter_wa' => '6281234567890']);
        $this->assertSame('08123****67890', $report62->waTersamar());
        $this->assertSame('https://wa.me/6281234567890', $report62->waMeUrl());
    }

    public function test_laporan_demo_punya_hash_wa(): void
    {
        $this->seed([\Database\Seeders\DemoReportSeeder::class]);

        $demo = Report::where('is_demo', true)->get();
        $this->assertCount(8, $demo);

        foreach ($demo as $report) {
            $this->assertNotEmpty($report->reporter_wa_hash);
            $this->assertSame(Report::hashWa($report->reporter_wa), $report->reporter_wa_hash);

            // Nilai mentah demo pun terenkripsi.
            $mentah = DB::table('reports')->where('id', $report->id)->first();
            $this->assertNotSame($report->reporter_wa, $mentah->reporter_wa);
        }
    }
}
