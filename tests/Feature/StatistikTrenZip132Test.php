<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** ZIP #132 — pil persen naik di kartu statistik Beranda, dihitung
 * dari laporan masuk 7 hari terakhir dibanding 7 hari sebelumnya. */
class StatistikTrenZip132Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
    }

    public function test_persen_naik_dari_data_laporan(): void
    {
        // Minggu lalu 1 laporan, minggu ini 3 laporan: total +200%.
        $lalu = $this->createReport(['status' => Report::STATUS_BARU]);
        $lalu->forceFill(['created_at' => now()->subDays(10)])->save();
        foreach (range(1, 3) as $i) {
            $this->createReport(['status' => Report::STATUS_BARU]);
        }

        $this->masukSebagaiWarga();
        $this->get('/')->assertOk()->assertSee('↑ +200%', false);
    }

    public function test_captcha_gambar_puluhan_dan_ganti_soal(): void
    {
        $html = $this->get('/masuk')->assertOk()
            ->assertSee('Verifikasi Keamanan')
            ->assertSee('Ganti Soal')
            ->assertSee('Hasil = ?')
            ->getContent();
        $this->assertStringContainsString('data:image/png;base64,', $html);
        // Soal puluhan, mis. "24 + 15" — tidak bocor sebagai teks.
        $soal = session('captcha_soal:masuk');
        $this->assertMatchesRegularExpression('/^\d{2} [+−] \d$/u', $soal);
        $this->assertStringNotContainsString($soal, $html);

        $this->postJson('/captcha/ganti/masuk')->assertOk()
            ->assertJsonStructure(['gambar']);
        $this->postJson('/captcha/ganti/ngawur')->assertNotFound();
    }
}
