<?php

namespace Tests\Unit\AiAgent;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Basis test Agen AI: database fresh + data master (wilayah,
 * 7 kategori, pemetaan kategori → instansi) + helper pembuat
 * laporan. Laporan yang dibuat lewat createReport() (MakesReports)
 * tersimpan lengkap; laporanBelumDisimpan() dipakai untuk kasus
 * yang butuh atribut null (mis. tanpa kecamatan/desa) yang tidak
 * bisa tersimpan karena kolomnya NOT NULL.
 */
abstract class AiAgentTestCase extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        // H13-r17: CompletenessChecker kini memeriksa file foto
        // benar-benar ada di storage — fixture standar
        // ('reports/contoh.jpg') harus benar-benar ada supaya
        // laporan lengkap tetap 'lengkap'. Disk dipalsukan di sini
        // (semua test turunan memakai foto fixture yang sama).
        Storage::fake('public');
        Storage::disk('public')->put('reports/contoh.jpg', 'foto-fixture');
    }

    /**
     * Laporan BELUM disimpan (tanpa INSERT) dengan nilai default
     * yang lengkap; override lewat $overrides. photo_path bukan
     * $fillable sehingga ditulis lewat assignment langsung.
     */
    protected function laporanBelumDisimpan(array $overrides = []): Report
    {
        $foto = $overrides['photo_path'] ?? 'reports/contoh.jpg';
        unset($overrides['photo_path']);

        $report = new Report(array_merge([
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => '081234567890',
        ], $overrides));

        $report->photo_path = $foto;

        return $report;
    }
}
