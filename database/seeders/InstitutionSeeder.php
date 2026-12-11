<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Institution;
use Illuminate\Database\Seeder;

class InstitutionSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Satu institusi per kategori sesuai pemetaan kategori -> instansi.
     * Kategori "Lainnya" sengaja TIDAK punya institusi (null).
     */
    public function run(): void
    {
        $mapping = [
            'infrastruktur' => 'Dinas PUPR',
            'kebersihan-lingkungan' => 'Dinas Lingkungan Hidup',
            'air-listrik' => 'PDAM / PLN',
            'kesehatan' => 'Dinas Kesehatan / Puskesmas',
            'pendidikan' => 'Dinas Pendidikan',
            'keamanan' => 'Polsek / Polres',
            // 'lainnya' => tidak ada institusi
        ];

        foreach ($mapping as $slug => $name) {
            $category = Category::where('slug', $slug)->first();

            if ($category === null) {
                continue;
            }

            Institution::firstOrCreate(
                ['category_id' => $category->id],
                ['name' => $name]
            );
        }
    }
}
