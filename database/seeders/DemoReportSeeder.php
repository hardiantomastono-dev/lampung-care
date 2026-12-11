<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\District;
use App\Models\Institution;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Village;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DemoReportSeeder extends Seeder
{
    /**
     * 8 laporan contoh (DATA DEMO) sesuai BRIEF-DESAIN.md §7
     * (4 laporan pertama) + 4 laporan tambahan (2026-12-05) supaya
     * pin peta beranda berjumlah 7–8 seperti preview.
     *
     * Kasusnya diilhami artikel nyata (DIANONIMKAN — tanpa nama/WA asli):
     * - Jembatan Sukorahayu–Margasari retak, besi terlihat (Labuhan Maringgai)
     * - Jalan desa rusak parah (Way Bungur; r8: judul + lokasi disamakan
     *   dengan popup referensi final "Jalan Desa Rusak, Way Bungur")
     * - Jalan Desa Tegal Gondo diperbaiki gotong royong (Purbolinggo)
     * - Drainase tersumbat sampah → genangan (pola keluhan warga di artikel)
     *
     * Koordinat tiap laporan adalah PERKIRAAN di sekitar pusat kecamatan
     * (lihat config/district-coordinates.php) — bukan GPS persis.
     *
     * Seeder ini DIPANGGIL DatabaseSeeder (sejak 2026-12-05, supaya
     * `migrate --seed` langsung menampilkan 8 pin demo seperti preview
     * tanpa langkah manual yang bisa terlewat) — jalankan manual bila
     * perlu: `php artisan db:seed --class=DemoReportSeeder` (idempotent:
     * bila data demo sudah ada, dilewati).
     * Hapus semua data demo sebelum deploy ke produksi:
     *   php artisan demo:clear
     */
    public function run(): void
    {
        // H12-r34: SELURUH seed dibungkus SATU transaksi — bila seed
        // gagal di laporan ke-5 (mis. satu file foto hilang), TIDAK
        // ADA laporan yang ter-commit (sebelumnya 4 laporan pertama
        // ter-commit dan re-run selamanya dilewati guard "ada demo").
        // Guard PER-KODE (where tracking_code), bukan
        // per-keberadaan-apa-pun: re-run melengkapi laporan yang
        // kurang, bukan melewati semuanya.
        $dibuat = 0;

        DB::transaction(function () use (&$dibuat) {
            foreach ($this->demoReports() as $data) {
                if (Report::where('tracking_code', $data['code'])->exists()) {
                    continue;
                }

                $category = Category::where('slug', $data['category'])->firstOrFail();
                $district = District::where('name', $data['district'])->firstOrFail();
                $village = Village::where('district_id', $district->id)
                    ->where('name', $data['village'])
                    ->firstOrFail();
                $institution = $data['forwarded']
                    ? Institution::where('category_id', $category->id)->first()
                    : null;

                // 'tracking_code', 'photo_path', 'status', dan 'urgency'
                // TIDAK ada di $fillable Report — ditulis lewat assignment
                // langsung di bawah bersama kolom internal (jalur
                // tepercaya). 'urgency' keluar dari $fillable sejak
                // H10-R14 (2026-12-07): mass assignment-nya diam-diam
                // dibuang Eloquent, jadi seeder WAJIB menulisnya langsung.
                $report = Report::create([
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'kronologi' => $data['kronologi'] ?? null,
                    'dampak' => $data['dampak'] ?? null,
                    'aspirasi' => $data['aspirasi'] ?? null,
                    'category_id' => $category->id,
                    'district_id' => $district->id,
                    'village_id' => $village->id,
                    'address_detail' => $data['address'],
                    'latitude' => $data['latitude'],
                    'longitude' => $data['longitude'],
                    'reporter_name' => $data['reporter'],
                    'reporter_wa' => $data['wa'],
                ]);

                $report->tracking_code = $data['code'];
                $report->urgency = $data['urgency'];
                $report->photo_path = $this->storeDemoPhoto($data['photo']);
                $report->status = $data['status'];
                // reporter_wa_hash TIDAK diisi di sini — hook saving di
                // Report::boot() mengisinya otomatis dari reporter_wa
                // (temuan keamanan 2026-12-07).

                // Kolom internal (institution_id, is_demo) TIDAK ada
                // di $fillable Report — diisi lewat assignment
                // langsung, bukan mass assignment. Disimpan bersama
                // penyesuaian tanggal di bawah (satu save).
                // H12-M17: ai_recommendation TIDAK lagi ditulis di
                // sini — 5 laporan demo lama mengisinya mentah tanpa
                // ai_mode/ai_analyzed_at/ai_category_id, yaitu fiksi
                // analisis (status diperiksa_ai tanpa analisis apa
                // pun yang berjalan). Laporan demo dibiarkan TANPA
                // ai_* (jujur: belum dianalisis).
                $report->institution_id = $institution?->id;
                $report->is_demo = true;

                // Tanggal dibuat disebar ke hari-hari lalu supaya daftar
                // laporan terasa hidup (bukan semua di hari yang sama) —
                // kecuali 2 laporan (DEMO0002, DEMO0005) yang sengaja
                // dibuat hari ini supaya angka hero "Laporan Baru Hari
                // Ini" tidak 0 (B6: dihitung ulang dari seeder ini).
                $report->created_at = $data['created_at'];
                $report->updated_at = $data['created_at'];
                $report->save();

                foreach ($data['history'] as $i => [$status, $note]) {
                    $history = ReportStatusHistory::create([
                        'report_id' => $report->id,
                        'status' => $status,
                        'note' => $note,
                    ]);
                    $history->created_at = $data['created_at']->copy()->addHours($i * 5 + 1);
                    $history->updated_at = $history->created_at;
                    $history->save();
                }

                $dibuat++;
            }
        });

        $this->command->info("{$dibuat} laporan demo dibuat (total demo: ".Report::where('is_demo', true)->count().').');
    }

    /** Salin foto demo ke storage dengan nama acak (seperti foto laporan asli). */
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

        $path = 'reports/'.Str::random(40).'.jpg';

        // H12-M18: nilai kembali put() DIPERIKSA — disk penuh
        // sebelumnya membuat seeder tetap menulis path foto yang
        // tidak ada di disk.
        if (! Storage::disk('foto')->put($path, $konten)) {
            throw new \RuntimeException("Gagal menyimpan foto demo ke storage: {$path}");
        }

        return $path;
    }

    /** Daftar 8 laporan contoh sesuai brief §7 (+ 4 tambahan 2026-12-05). */
    private function demoReports(): array
    {
        return [
            [
                'code' => 'LC-DEMO0001',
                'title' => 'Jembatan Gantung Membutuhkan Perbaikan',
                'description' => 'Jembatan gantung penghubung dua dusun sudah banyak papan lantainya yang lapuk dan beberapa kabel penahan mulai berkarat. Warga, termasuk anak sekolah, tetap harus melintasinya setiap hari karena tidak ada jalan lain. Mohon segera diperbaiki sebelum ada yang celaka.',
                'kronologi' => 'Jembatan ini dibangun belasan tahun lalu sebagai satu-satunya penghubung dua dusun. Sejak dua tahun terakhir papan lantainya mulai lapuk satu per satu; warga menambalnya sendiri dengan papan seadanya. Bulan lalu salah satu kabel penahan terlihat berkarat dan kendur, lalu warga melapor karena khawatir jembatan ambruk saat dilewati ramai-ramai.',
                'dampak' => 'Setiap hari puluhan anak sekolah dan warga menyeberang jembatan ini untuk ke sekolah, ke sawah, dan ke pasar. Bila jembatan putus, warga harus memutar jauh melewati jalan lain dan anak-anak bisa putus sekolah. Warga yang sudah tua dan ibu hamil paling takut melintas, terutama saat hujan karena lantainya licin.',
                'aspirasi' => 'Warga meminta jembatan segera diperbaiki secara menyeluruh — papan lantai diganti dengan bahan yang lebih kuat dan kabel penahan diperiksa — supaya anak-anak bisa berangkat sekolah dengan aman.',
                'category' => 'infrastruktur',
                'district' => 'Way Bungur',
                'village' => 'Toto Mulyo',
                'address' => 'RT 03 RW 02, jembatan gantung penghubung dusun',
                'latitude' => -4.9470,
                'longitude' => 105.8470,
                'photo' => 'demo-jembatan-gantung.jpg',
                'reporter' => 'Demo Warga 1',
                'wa' => '081200000001',
                'status' => Report::STATUS_TERUSKAN,
                'urgency' => Report::URGENSI_TINGGI,
                'forwarded' => true,
                'created_at' => now()->subDays(8),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                    [Report::STATUS_ADMIN, 'Disetujui admin'],
                    [Report::STATUS_TERUSKAN, 'Diteruskan ke Dinas PUPR'],
                ],
            ],
            [
                'code' => 'LC-DEMO0002',
                // Judul + lokasi diubah r8 (2026-12-05): HARUS persis
                // popup referensi final ("Jalan Desa Rusak", Way
                // Bungur, Lampung Timur) — judul lama "Jalan Desa
                // Mengalami Kerusakan" di Sukadana TIDAK sama dengan
                // referensi. Status (baru_masuk) dan kategori tetap.
                'title' => 'Jalan Desa Rusak',
                'description' => 'Kondisi jalan mengalami kerusakan cukup parah. Aspal jalan desa retak dan berlubang di banyak titik, lubangnya makin membesar setiap hujan. Jalan ini dilintasi warga setiap hari untuk ke sawah dan ke pasar.',
                'kronologi' => 'Jalan ini terakhir diaspal beberapa tahun lalu. Retakan kecil pertama muncul sesudah musim hujan dua tahun lalu, lalu kendaraan berat yang lewat setiap hari membuat retakan melebar menjadi lubang. Setiap hujan lubang terisi air sehingga tidak terlihat dalamnya, dan sudah ada warga yang jatuh dari motor.',
                'dampak' => 'Warga yang membawa hasil panen ke pasar harus pelan-pelan dan sering memutar lewat jalan lain yang lebih jauh. Biaya perbaikan motor warga membengkak, dan anak sekolah yang dibonceng orang tuanya sering terlambat. Saat malam, lubang yang tergenang air hampir tidak terlihat dan sangat berbahaya.',
                'aspirasi' => 'Warga berharap jalan ini ditambal dan diaspal ulang di titik-titik yang berlubang, serta ada saluran air di tepi jalan supaya aspal tidak cepat rusak lagi saat hujan.',
                'category' => 'infrastruktur',
                'district' => 'Way Bungur',
                'village' => 'Tanjung Tirto',
                'address' => 'RT 02 RW 03, ruas jalan desa Way Bungur',
                'latitude' => -4.9680,
                'longitude' => 105.8230,
                'photo' => 'demo-jalan-rusak.jpg',
                'reporter' => 'Demo Warga 2',
                'wa' => '081200000002',
                'status' => Report::STATUS_BARU,
                'urgency' => Report::URGENSI_TINGGI,
                'forwarded' => false,
                // B6: dibuat HARI INI (bukan 5 hari lalu) supaya angka
                // hero "Laporan Baru Hari Ini" tidak 0 — 2 dari 8
                // laporan demo dibuat hari ini; status/urgensi tidak
                // diubah, total tetap 8.
                'created_at' => now(),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                ],
            ],
            [
                'code' => 'LC-DEMO0003',
                'title' => 'Keterbatasan Akses Menuju Sekolah',
                'description' => 'Anak-anak desa harus berjalan kaki berkilo-kilo meter melewati jalan tanah untuk sampai ke sekolah, tanpa angkutan umum. Saat hujan jalan jadi becek dan licin, banyak anak yang terlambat atau terpaksa tidak masuk sekolah. Mohon ada perhatian untuk akses pendidikan anak-anak kami.',
                'kronologi' => 'Sejak dulu anak-anak desa ini berjalan kaki ke sekolah karena tidak ada angkutan umum yang masuk ke dusun. Jaraknya berkilo-kilo meter melewati jalan tanah. Saat musim hujan jalan berubah menjadi becek dan licin; beberapa anak pernah terpeleset dan bajunya kotor sebelum sampai sekolah.',
                'dampak' => 'Anak-anak berangkat sebelum subuh dan pulang sore dalam keadaan lelah, sehingga waktu belajar di rumah berkurang. Saat hujan deras banyak anak memilih tidak masuk sekolah. Orang tua khawatir setiap hari, terutama untuk anak yang masih kecil dan harus berjalan sendiri.',
                'aspirasi' => 'Warga berharap ada angkutan sekolah atau jalan menuju sekolah diperbaiki dan diberi pengerasan, supaya anak-anak bisa berangkat sekolah dengan aman dan tidak lagi takut hujan.',
                'category' => 'pendidikan',
                'district' => 'Purbolinggo',
                'village' => 'Tegal Gondo',
                'address' => 'RT 05 RW 02, jalan menuju sekolah dasar',
                'latitude' => -5.0520,
                'longitude' => 105.7530,
                'photo' => 'demo-akses-sekolah.jpg',
                'reporter' => 'Demo Warga 3',
                'wa' => '081200000003',
                'status' => Report::STATUS_AI,
                'urgency' => Report::URGENSI_SEDANG,
                'forwarded' => false,
                'created_at' => now()->subDays(2),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                ],
            ],
            [
                'code' => 'LC-DEMO0004',
                'title' => 'Drainase Tidak Berfungsi',
                'description' => 'Selokan di depan pasar desa sudah lama tidak dibersihkan, penuh sampah plastik dan lumpur. Setiap hujan deras air meluap ke jalan dan halaman rumah warga. Perangkat desa bersama warga sudah membersihkannya secara gotong royong dan aliran air kembali lancar.',
                'kronologi' => 'Selokan di depan pasar sudah lama tidak dikeruk. Sampah plastik dari pasar dan lumpur menumpuk sedikit demi sedikit sampai aliran air tersumbat. Setiap hujan deras air meluap ke jalan. Akhirnya perangkat desa mengajak warga kerja bakti membersihkan selokan sampai alirannya kembali lancar.',
                'dampak' => 'Genangan air membuat jalan depan pasar licin dan becek, pedagang sulit berjualan dan pembeli enggan datang. Air yang menggenang juga menjadi sarang nyamuk dan menimbulkan bau tidak sedap bagi rumah-rumah di sekitar pasar.',
                'aspirasi' => 'Warga berharap selokan dibersihkan secara berkala dan ada tempat sampah di area pasar supaya sampah tidak lagi dibuang ke selokan.',
                'category' => 'kebersihan-lingkungan',
                'district' => 'Labuhan Maringgai',
                'village' => 'Margasari',
                'address' => 'RT 01 RW 02, depan pasar desa',
                'latitude' => -5.3480,
                'longitude' => 105.8300,
                'photo' => 'demo-drainase.jpg',
                'reporter' => 'Demo Warga 4',
                'wa' => '081200000004',
                'status' => Report::STATUS_SELESAI,
                'urgency' => Report::URGENSI_SEDANG,
                'forwarded' => true,
                'created_at' => now()->subDays(10),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                    [Report::STATUS_ADMIN, 'Disetujui admin'],
                    [Report::STATUS_TERUSKAN, 'Diteruskan ke Dinas Lingkungan Hidup'],
                    [Report::STATUS_SELESAI, 'Sudah dibersihkan perangkat desa bersama warga'],
                ],
            ],
            [
                'code' => 'LC-DEMO0005',
                'title' => 'Air Sumur Keruh dan Berbau',
                'description' => 'Air sumur warga di RT 04 RW 01 sudah beberapa minggu terakhir keruh dan berbau tidak sedap, tidak layak dipakai untuk memasak maupun mandi. Warga terpaksa membeli air bersih dari desa tetangga. Mohon ada pemeriksaan kualitas air dan bantuan air bersih sementara.',
                'kronologi' => 'Air sumur ini sudah dipakai warga bertahun-tahun tanpa masalah. Sekitar sebulan lalu, sesudah hujan deras berturut-turut, air sumur mulai keruh dan berbau lumpur. Warga sudah mencoba menguras sumur, tetapi air yang naik tetap keruh dan baunya tidak hilang.',
                'dampak' => 'Puluhan keluarga tidak bisa memakai air sumur untuk memasak, minum, dan mandi. Warga harus membeli air galon dan air tangki yang harganya memberatkan, terutama bagi keluarga yang penghasilannya pas-pasan. Anak-anak sempat mengeluh gatal sesudah mandi dengan air sumur yang keruh.',
                'aspirasi' => 'Warga meminta petugas memeriksa kualitas air sumur dan membantu mencari penyebabnya, serta ada bantuan air bersih sementara sampai air sumur kembali jernih dan aman dipakai.',
                'category' => 'air-listrik',
                'district' => 'Sukadana',
                'village' => 'Bumi Ayu',
                'address' => 'RT 04 RW 01, sekitar sumur warga',
                'latitude' => -5.0280,
                'longitude' => 105.5750,
                'photo' => 'demo-air-keruh.jpg',
                'reporter' => 'Demo Warga 5',
                'wa' => '081200000005',
                'status' => Report::STATUS_BARU,
                'urgency' => Report::URGENSI_SEDANG,
                'forwarded' => false,
                // B6: dibuat HARI INI (bukan kemarin) supaya angka hero
                // "Laporan Baru Hari Ini" tidak 0 — 2 dari 8 laporan
                // demo dibuat hari ini; status/urgensi tidak diubah,
                // total tetap 8.
                'created_at' => now(),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                ],
            ],
            [
                'code' => 'LC-DEMO0006',
                'title' => 'Puskesmas Pembantu Rusak',
                'description' => 'Bangunan puskesmas pembantu di desa sudah rusak: atap bocor di beberapa titik, plafon mengelupas, dan sebagian dinding retak. Pelayanan kesehatan warga terganggu, terutama saat hujan karena ruangan becek. Mohon segera diperbaiki supaya warga bisa berobat dengan nyaman.',
                'kronologi' => 'Puskesmas pembantu ini dibangun belasan tahun lalu dan jarang mendapat perawatan. Atap mulai bocor sejak musim hujan tahun lalu; plafon yang basah terus-menerus akhirnya mengelupas dan jatuh di beberapa titik. Dinding bagian belakang juga retak, dan warga melapor karena khawatir bangunan makin rusak.',
                'dampak' => 'Warga yang berobat harus menunggu di ruangan yang becek saat hujan, dan sebagian peralatan medis terpaksa dipindahkan supaya tidak kena air. Ibu hamil dan lansia yang datang untuk pemeriksaan menjadi tidak nyaman, dan ada warga yang memilih berobat jauh ke puskesmas kecamatan.',
                'aspirasi' => 'Warga meminta bangunan puskesmas pembantu segera diperbaiki — atap dan plafon diganti, dinding yang retak ditambal — supaya pelayanan kesehatan di desa bisa berjalan normal lagi.',
                'category' => 'kesehatan',
                'district' => 'Batanghari',
                'village' => 'Adi Warno',
                'address' => 'RT 02 RW 01, Puskesmas Pembantu',
                'latitude' => -5.1480,
                'longitude' => 105.7050,
                'photo' => 'demo-fasilitas-rusak.jpg',
                'reporter' => 'Demo Warga 6',
                'wa' => '081200000006',
                'status' => Report::STATUS_TERUSKAN,
                'urgency' => Report::URGENSI_TINGGI,
                'forwarded' => true,
                'created_at' => now()->subDays(3),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                    [Report::STATUS_ADMIN, 'Disetujui admin'],
                    [Report::STATUS_TERUSKAN, 'Diteruskan ke Dinas Kesehatan'],
                ],
            ],
            [
                'code' => 'LC-DEMO0007',
                'title' => 'Lampu Jalan Mati Berbulan-bulan',
                'description' => 'Lampu jalan di ruas jalan utama desa sudah mati berbulan-bulan dan tidak pernah diperbaiki. Jalan menjadi gelap gulita setiap malam, warga takut lewat karena rawan kecelakaan dan tindak kejahatan. Mohon lampu jalan segera diganti dan menyala kembali.',
                'kronologi' => 'Lampu-lampu jalan di ruas utama desa ini dipasang beberapa tahun lalu. Satu per satu lampunya mati sejak beberapa bulan lalu; warga sudah melapor ke perangkat desa, tetapi sampai sekarang belum ada yang datang memperbaiki. Kini hampir seluruh ruas jalan gelap saat malam hari.',
                'dampak' => 'Warga yang pulang kerja atau dari pasar saat malam harus berjalan dalam gelap dan beberapa kali hampir tertabrak karena pengendara tidak melihat pejalan kaki. Orang tua melarang anaknya keluar malam, dan pedagang keliling enggan masuk desa karena jalan yang gelap terasa tidak aman.',
                'aspirasi' => 'Warga meminta lampu jalan yang mati segera diganti dan menyala kembali, serta ada jadwal pemeriksaan berkala supaya lampu tidak dibiarkan mati berbulan-bulan lagi.',
                'category' => 'infrastruktur',
                'district' => 'Sekampung',
                'village' => 'Girikarto',
                'address' => 'RT 01 RW 03, ruas jalan utama desa',
                'latitude' => -5.0980,
                'longitude' => 105.6550,
                'photo' => 'demo-lampu-jalan.jpg',
                'reporter' => 'Demo Warga 7',
                'wa' => '081200000007',
                'status' => Report::STATUS_AI,
                'urgency' => Report::URGENSI_SEDANG,
                'forwarded' => false,
                'created_at' => now()->subDays(4),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                ],
            ],
            [
                'code' => 'LC-DEMO0008',
                'title' => 'Pohon Tumbang Menutup Jalan',
                'description' => 'Sebuah pohon besar tumbang saat hujan deras dan angin kencang, menutup seluruh badan jalan penghubung desa. Kendaraan tidak bisa lewat sama sekali dan warga harus memutar jauh. Perangkat desa bersama warga sudah membersihkan pohonnya dan jalan kembali bisa dilalui.',
                'kronologi' => 'Hujan deras disertai angin kencang melanda desa enam hari lalu. Sebuah pohon besar di tepi jalan tumbang dan menutup seluruh badan jalan penghubung desa. Warga melapor keesokan paginya, lalu perangkat desa mengajak warga bergotong royong memotong dan membersihkan pohon sampai jalan kembali terbuka.',
                'dampak' => 'Selama jalan tertutup, kendaraan roda empat tidak bisa lewat dan warga yang hendak ke pasar atau ke puskesmas harus memutar jauh melewati jalan lain. Anak sekolah terlambat karena jalan memutarnya lebih jauh dan becek, dan hasil panen warga tertahan sehari sebelum bisa diangkut.',
                'aspirasi' => 'Warga berharap pohon-pohon besar di tepi jalan diperiksa secara berkala dan yang sudah lapuk ditebang sebelum tumbang, supaya jalan penghubung desa tidak tertutup lagi saat hujan dan angin kencang.',
                'category' => 'infrastruktur',
                'district' => 'Raman Utara',
                'village' => 'Kota Raman',
                'address' => 'RT 03 RW 02, jalan penghubung desa',
                'latitude' => -4.9480,
                'longitude' => 105.6550,
                'photo' => 'demo-pohon-tumbang.jpg',
                'reporter' => 'Demo Warga 8',
                'wa' => '081200000008',
                'status' => Report::STATUS_SELESAI,
                'urgency' => Report::URGENSI_TINGGI,
                'forwarded' => true,
                'created_at' => now()->subDays(6),
                'history' => [
                    [Report::STATUS_BARU, 'Laporan diterima'],
                    [Report::STATUS_AI, 'Diverifikasi awal, menunggu persetujuan admin'],
                    [Report::STATUS_ADMIN, 'Disetujui admin'],
                    [Report::STATUS_TERUSKAN, 'Diteruskan ke Dinas PUPR'],
                    [Report::STATUS_SELESAI, 'Pohon sudah dibersihkan perangkat desa bersama warga'],
                ],
            ],
        ];
    }
}
