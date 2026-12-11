<?php

namespace Database\Seeders;

use App\Models\Story;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 3 cerita contoh (DATA DEMO) sesuai brief fitur Bab 4:
 * perjuangan siswa melewati jembatan, kondisi jalan pedesaan, dan
 * keterbatasan fasilitas pendidikan.
 *
 * Foto memakai foto demo yang SUDAH ADA (foto ilustrasi dari
 * public/images/demo — lihat SOURCES.md di folder itu): jembatan
 * gantung, jalan rusak, dan anak sekolah. TIDAK ada foto yang dikarang.
 * Cerita-cerita ini adalah CONTOH editorial — ditandai DATA DEMO di
 * halaman publik dan dihapus `demo:clear` sebelum deploy.
 *
 * Seeder ini DIPANGGIL DatabaseSeeder (sejak 2026-12-05, supaya
 * `migrate --seed` langsung menampilkan 3 cerita demo seperti preview
 * tanpa langkah manual yang bisa terlewat) — jalankan manual bila perlu:
 *   php artisan db:seed --class=DemoStorySeeder
 * (idempotent: bila data demo sudah ada, dilewati).
 */
class DemoStorySeeder extends Seeder
{
    public function run(): void
    {
        // H12-r34: SELURUH seed dibungkus SATU transaksi + guard
        // PER-JUDUL (bukan per-keberadaan-apa-pun): bila seed gagal
        // di tengah, tidak ada cerita yang ter-commit, dan re-run
        // melengkapi cerita yang kurang (pola yang sama dengan
        // DemoReportSeeder — guard per-kode di sana).
        $dibuat = 0;

        DB::transaction(function () use (&$dibuat) {
            foreach ($this->demoStories() as $data) {
                if (Story::where('title', $data['title'])->exists()) {
                    continue;
                }

                $story = Story::create([
                    'title' => $data['title'],
                    'body' => $data['body'],
                    'author_name' => $data['author'],
                    'photo_path' => $this->storeDemoPhoto($data['photo']),
                    'published_at' => $data['published_at'],
                ]);

                // Kolom internal is_demo hanya boleh ditulis lewat assignment
                // langsung (bukan mass assignment) — lihat Story::$fillable.
                $story->is_demo = true;
                $story->created_at = $data['published_at'];
                $story->updated_at = $data['published_at'];
                $story->save();

                $dibuat++;
            }
        });

        $this->command->info("{$dibuat} cerita demo dibuat (total demo: ".Story::where('is_demo', true)->count().').');
    }

    /** Salin foto demo ke storage dengan nama acak (seperti foto laporan). */
    private function storeDemoPhoto(string $file): string
    {
        $source = public_path('images/demo/'.$file);

        if (! is_file($source)) {
            throw new \RuntimeException("Foto demo tidak ditemukan: {$source}");
        }

        $konten = file_get_contents($source);

        if ($konten === false) {
            throw new \RuntimeException("Foto demo tidak bisa dibaca: {$source}");
        }

        $path = 'stories/'.Str::random(40).'.jpg';

        // H12-M18: nilai kembali put() DIPERIKSA — disk penuh
        // sebelumnya membuat seeder tetap menulis path foto yang
        // tidak ada di disk.
        if (! Storage::disk('public')->put($path, $konten)) {
            throw new \RuntimeException("Gagal menyimpan foto demo ke storage: {$path}");
        }

        return $path;
    }

    /** Daftar 3 cerita contoh. */
    private function demoStories(): array
    {
        return [
            [
                'title' => 'Menyeberang Jembatan Sebelum Matahari Terbit',
                'author' => 'Warga Way Bungur',
                'photo' => 'demo-jembatan-gantung.jpg',
                'published_at' => now()->subDays(6),
                'body' => <<<'TEKS'
                    Setiap pagi sebelum matahari terbit, anak-anak dusun sudah berbaris di ujung jembatan gantung. Tas di punggung, sandal dijinjing supaya tidak licin, dan doa yang sama: semoga papan hari ini tidak ada yang patah.

                    Jembatan ini satu-satunya jalan mereka ke sekolah. Papan lantainya sudah lapuk di sana-sini, dan kabel penahannya mulai berkarat. Orang tua bergantian mengantar sampai ke ujung jembatan, lalu melepas anaknya menyeberang sendiri — karena mereka juga harus segera ke sawah.

                    "Kalau hujan, kami yang paling takut," kata seorang ibu. "Lantainya licin, anak-anak jadi pelan sekali. Tapi tidak menyeberang bukan pilihan. Sekolah ada di seberang sana."

                    Jembatan yang sama juga dipakai warga membawa hasil panen ke pasar. Bila jembatan ini putus, dua dusun terputus sekaligus: anak tidak sekolah, panen tidak terjual.

                    Karena itu warga melaporkannya ke Lampung Care. Bukan karena mereka tidak bisa memperbaiki sendiri — mereka sudah menambal papan itu berkali-kali dengan kayu seadanya. Mereka melapor karena perbaikan kali ini butuh lebih dari gotong royong: butuh papan yang kuat dan kabel yang diperiksa ahlinya.

                    Cerita ini adalah contoh (DATA DEMO) — kisah ilustrasi berdasarkan laporan contoh jembatan di Way Bungur.
                    TEKS,
            ],
            [
                'title' => 'Jalan Pulang yang Makin Dalam Lubangnya',
                'author' => 'Warga Sukadana',
                'photo' => 'demo-jalan-rusak.jpg',
                'published_at' => now()->subDays(4),
                'body' => <<<'TEKS'
                    Jalan desa ini dulu mulus. Aspalnya baru beberapa tahun lalu, dan warga bangga karena akhirnya bisa naik motor tanpa berdebu.

                    Lalu datang musim hujan. Retakan kecil muncul di tengah jalan, lalu melebar. Kendaraan berat yang lewat setiap hari membuat retakan itu menjadi lubang — dan setiap hujan, lubang itu terisi air sampai tidak terlihat dalamnya.

                    Warga sudah hafal letak tiap lubang di siang hari. Malam hari lain cerita: lubang yang tergenang air hampir tidak terlihat. Sudah ada yang jatuh dari motor, untung hanya luka ringan dan motornya yang rusak.

                    Yang paling terasa adalah biaya. Ban bocor, pelek bengkok, dan waktu tempuh ke pasar yang makin lama karena harus pelan-pelan atau memutar jauh. Hasil panen yang dibawa ke pasar pun ikut terguncang di jalan.

                    "Kami tidak minta jalan tol," kata seorang warga sambil tertawa getir. "Cukup lubangnya ditambal dan pinggirnya dibuat saluran air, supaya tidak rusak lagi setiap hujan."

                    Cerita ini adalah contoh (DATA DEMO) — kisah ilustrasi berdasarkan laporan contoh jalan rusak di Sukadana.
                    TEKS,
            ],
            [
                'title' => 'Berkilo-kilo Meter Demi Satu Ruang Kelas',
                'author' => 'Warga Purbolinggo',
                'photo' => 'demo-akses-sekolah.jpg',
                'published_at' => now()->subDays(2),
                'body' => <<<'TEKS'
                    Anak-anak desa ini berangkat sekolah saat langit masih gelap. Jaraknya berkilo-kilo meter melewati jalan tanah, tanpa angkutan umum yang masuk ke dusun.

                    Di musim kemarau, debu menempel di seragam sebelum mereka sampai. Di musim hujan, jalan berubah menjadi becek dan licin. Beberapa anak pernah terpeleset dan sampai di sekolah dengan baju kotor — lalu duduk paling belakang supaya tidak terlihat.

                    Orang tua mereka tahu persis risikonya, tapi tidak ada pilihan lain. Sekolah terdekat memang sejauh itu. Anak yang masih kecil diantar bergantian oleh orang tua yang sedang tidak ke sawah.

                    Pulang sekolah, mereka berjalan lagi dengan sisa tenaga. Waktu belajar di rumah tinggal sedikit, karena badan sudah lelah. Saat hujan deras, sebagian anak memilih tidak masuk sekolah sama sekali.

                    Yang mereka harapkan sederhana: jalan menuju sekolah diperkeras, atau ada angkutan yang menjemput. Supaya jarak bukan lagi alasan anak berhenti sekolah.

                    Cerita ini adalah contoh (DATA DEMO) — kisah ilustrasi berdasarkan laporan contoh akses sekolah di Purbolinggo.
                    TEKS,
            ],
        ];
    }
}
