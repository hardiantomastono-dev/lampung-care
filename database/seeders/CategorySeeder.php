<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $categories = [
            ['name' => 'Infrastruktur', 'slug' => 'infrastruktur', 'sort_order' => 1],
            ['name' => 'Kebersihan & Lingkungan', 'slug' => 'kebersihan-lingkungan', 'sort_order' => 2],
            ['name' => 'Air & Listrik', 'slug' => 'air-listrik', 'sort_order' => 3],
            ['name' => 'Kesehatan', 'slug' => 'kesehatan', 'sort_order' => 4],
            ['name' => 'Pendidikan', 'slug' => 'pendidikan', 'sort_order' => 5],
            ['name' => 'Keamanan', 'slug' => 'keamanan', 'sort_order' => 6],
            ['name' => 'Lainnya', 'slug' => 'lainnya', 'sort_order' => 7],
        ];

        foreach ($categories as $category) {
            Category::firstOrCreate(
                ['slug' => $category['slug']],
                $category
            );
        }
    }
}
