<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            WilayahSeeder::class,
            CategorySeeder::class,
            InstitutionSeeder::class,
            // DATA DEMO TIDAK ikut seed default (OWASP #15, ZIP #34):
            // tadinya DemoReportSeeder + DemoStorySeeder dipanggil di
            // sini, sehingga `migrate --seed` di produksi ikut membawa
            // 8 laporan + 3 cerita contoh (dan 931 foto di storage)
            // dan pembersihannya mengandalkan langkah manual
            // `demo:clear` yang bisa terlewat. Sekarang seed demo
            // HANYA bila dijalankan manual secara eksplisit:
            //   php artisan db:seed --class=DemoReportSeeder
            //   php artisan db:seed --class=DemoStorySeeder
            // dan data demo yang telanjur ada dihapus dengan
            // `php artisan demo:clear` (lihat README).
            AdminSeeder::class,
        ]);
    }
}
