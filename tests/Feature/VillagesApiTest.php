<?php

namespace Tests\Feature;

use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class VillagesApiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    public function test_api_desa_district_benar_hanya_id_dan_name(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->getJson('/api/desa/'.$this->district->id);

        $response->assertOk();
        $data = $response->json();
        $this->assertNotEmpty($data);
        $this->assertSame($this->district->villages()->count(), count($data));
        foreach ($data as $desa) {
            $this->assertSame(['id', 'name'], array_keys($desa));
            $this->assertIsInt($desa['id']);
            $this->assertIsString($desa['name']);
        }
        // Terurut berdasarkan nama.
        $names = array_column($data, 'name');
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
        // Tidak ada data pelapor / data lain yang bocor.
        $this->assertStringNotContainsString('reporter', $response->getContent());
    }

    public function test_api_desa_district_tidak_ada_404(): void
    {
        $this->getJson('/api/desa/99999')->assertNotFound();
    }

    public function test_api_desa_id_bukan_angka_404(): void
    {
        $this->getJson('/api/desa/abc')->assertNotFound();
    }
}
