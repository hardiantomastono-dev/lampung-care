<?php

namespace Database\Seeders;

use App\Models\District;
use App\Models\Village;
use Illuminate\Database\Seeder;

class WilayahSeeder extends Seeder
{
    /**
     * Seed kecamatan dan desa Lampung Timur dari file data lokal.
     * Idempotent: memakai firstOrCreate sehingga aman dijalankan ulang.
     */
    public function run(): void
    {
        $path = database_path('seeders/data/wilayah-lampung-timur.json');

        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach ($data as $item) {
            $district = District::firstOrCreate(
                ['name' => $item['kecamatan']],
                [
                    'kemendagri_code' => $item['kode_kemendagri'] ?? null,
                    'postal_code' => $item['kodepos'] ?? null,
                ]
            );

            foreach ($item['desa'] as $desa) {
                Village::firstOrCreate(
                    [
                        'district_id' => $district->id,
                        'name' => $desa,
                    ]
                );
            }
        }
    }
}
