<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportSupport;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 11 — KELOMPOK A "Alur publik": H11-01, H11-06,
 * H11-07, R11-07, R11-17, R11-18, R11-20.
 */
class Hunt11PublicFlowTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function beriDukungan(Report $report, int $jumlah): void
    {
        $ipHash = hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));

        for ($i = 0; $i < $jumlah; $i++) {
            ReportSupport::create([
                'report_id' => $report->id,
                'token_hash' => hash_hmac('sha256', 'token-'.$report->id.'-'.$i, (string) config('app.key')),
                'ip_hash' => $ipHash,
            ]);
        }
    }

    private function buatLaporanBernarasi(array $overrides = []): Report
    {
        return $this->createReport(array_merge([
            'kronologi' => 'KRONOLOGI-UNIK-111: jalan mulai rusak sejak hujan deras bulan lalu.',
            'dampak' => 'DAMPAK-UNIK-111: anak sekolah harus memutar jauh.',
            'aspirasi' => 'ASPIRASI-UNIK-111: mohon segera diperbaiki.',
        ], $overrides));
    }

    // ------------------------------------------------------------------
    // H11-01 — judul laporan belum disetujui TIDAK boleh dicari
    // (oracle kata-per-kata, pola yang sama dengan H10-01 deskripsi).
    // ------------------------------------------------------------------

    public function test_h11_01_pencarian_tidak_mencocokkan_judul_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jalan Rusak ZEBRAKATA Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);
        $this->createReport([
            'title' => 'Jalan Rusak ZEBRAKATA Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_AI,
        ]);

        $this->get('/permasalahan?q='.urlencode('ZEBRAKATA'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');
    }

    public function test_h11_01_pencarian_judul_laporan_disetujui_tetap_jalan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jalan Rusak ZEBRAKATA Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->get('/permasalahan?q='.urlencode('ZEBRAKATA'))
            ->assertOk()
            ->assertDontSee('Belum ada laporan.')
            ->assertSee('Jalan Rusak ZEBRAKATA Di Sukadana');
    }

    // ------------------------------------------------------------------
    // H11-06 — QueryException tidak boleh menulis binding SQL polos
    // ke log (judul, deskripsi, alamat, narasi).
    // ------------------------------------------------------------------

    public function test_h11_06_masking_binding_aktif_di_config_sqlite(): void
    {
        $this->assertTrue(
            (bool) config('database.connections.sqlite.mask_bindings_in_exception_messages'),
            'mask_bindings_in_exception_messages harus true di koneksi sqlite.'
        );
    }

    public function test_h11_06_pesan_query_exception_tidak_memuat_isi_laporan(): void
    {
        // Skenario pemicu realistis: race tracking_code unik — dua
        // INSERT dengan tracking_code yang sama; yang kedua melempar
        // QueryException. Pesan exception itulah yang ditulis Laravel
        // ke laravel.log, jadi pesan ini adalah bukti log-nya aman.
        $pertama = $this->createReport(['tracking_code' => 'LC-DUPLIKAT1']);

        $judulRahasia = 'JUDUL-RAHASIA-UNIK-666';
        $deskripsiRahasia = 'DESKRIPSI-RAHASIA-UNIK-666';
        $alamatRahasia = 'ALAMAT-RAHASIA-UNIK-666';

        try {
            DB::table('reports')->insert([
                'tracking_code' => 'LC-DUPLIKAT1',
                'public_id' => 'DuplikatPublic01',
                'title' => $judulRahasia,
                'description' => $deskripsiRahasia,
                'category_id' => $this->category->id,
                'district_id' => $this->district->id,
                'village_id' => $this->village->id,
                'address_detail' => $alamatRahasia,
                'photo_path' => 'reports/contoh.jpg',
                'reporter_name' => 'Nama Rahasia 666',
                'reporter_wa' => '081200000666',
                'status' => Report::STATUS_BARU,
                'kronologi' => 'KRONOLOGI-RAHASIA-UNIK-666',
                'dampak' => 'DAMPAK-RAHASIA-UNIK-666',
                'aspirasi' => 'ASPIRASI-RAHASIA-UNIK-666',
            ]);
            $this->fail('INSERT tracking_code duplikat seharusnya melempar QueryException.');
        } catch (QueryException $e) {
            $pesan = $e->getMessage();
            $this->assertStringNotContainsString($judulRahasia, $pesan);
            $this->assertStringNotContainsString($deskripsiRahasia, $pesan);
            $this->assertStringNotContainsString($alamatRahasia, $pesan);
            $this->assertStringNotContainsString('KRONOLOGI-RAHASIA-UNIK-666', $pesan);
            $this->assertStringNotContainsString('DAMPAK-RAHASIA-UNIK-666', $pesan);
            $this->assertStringNotContainsString('ASPIRASI-RAHASIA-UNIK-666', $pesan);
            $this->assertStringNotContainsString('Nama Rahasia 666', $pesan);
            $this->assertStringNotContainsString('081200000666', $pesan);
            // SQL-nya tetap ada (berguna untuk debug), tapi nilainya
            // termasking sebagai placeholder '?'.
            $this->assertStringContainsString('SQL:', $pesan);
            $this->assertStringContainsString('?', $pesan);
        }

        $this->assertSame($pertama->id, Report::where('tracking_code', 'LC-DUPLIKAT1')->value('id'));
    }

    // ------------------------------------------------------------------
    // H11-07 — tiap route ber-throttle punya ember sendiri: browsing
    // normal tidak boleh membuat POST verifikasi Riwayat kena 429,
    // tapi ember verifikasi sendiri tetap ditegakkan (10/menit).
    // ------------------------------------------------------------------

    public function test_h11_07_browsing_normal_tidak_mengunci_verifikasi_riwayat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 10 hit GET ke halaman publik ber-throttle — sebelum H11-07
        // semuanya berbagi satu ember dengan POST /riwayat (10/menit),
        // jadi POST verifikasi berikutnya langsung 429.
        foreach (['/', '/permasalahan', '/cerita', '/lacak', '/lapor'] as $url) { // ZIP #104
            $this->get($url)->assertOk($url);
            $this->get($url)->assertOk($url);
        }

        $this->post('/riwayat', [
            'kode' => 'LC-TIDAKAD1',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])
            // Bukan 429: verifikasi berjalan (kode tidak ada → kembali
            // dengan pesan generik "tidak cocok").
            ->assertStatus(302)
            ->assertSessionHasErrors(['kode' => 'Kode lacak atau nomor WhatsApp tidak cocok.']);
    }

    public function test_h11_07_ember_verifikasi_riwayat_sendiri_tetap_ditegakkan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 10 verifikasi (kode berbeda tiap kali supaya lockout
        // per-kode+IP tidak ikut bekerja) lolos throttle ...
        for ($i = 0; $i < 10; $i++) {
            $this->post('/riwayat', [
                'kode' => 'LC-TIDAK'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'wa' => '081234567890',
                'captcha' => $this->captchaJawaban('/riwayat'),
            ])->assertStatus(302);
        }

        // ... ke-11 ditolak 429 oleh embernya sendiri.
        $this->post('/riwayat', [
            'kode' => 'LC-TIDAK999',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // R11-07 — urutan marker peta netral (terbaru dulu), bukan
    // berbasis isi judul.
    // ------------------------------------------------------------------

    public function test_r11_07_urutan_marker_peta_terbaru_dulu_bukan_judul_jalan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Laporan "Jalan ..." yang LEBIH TUA + laporan tanpa "Jalan"
        // yang LEBIH BARU. Urutan lama (Jalan didahulukan) menaruh
        // laporan tua di depan — sekaligus menjadi oracle apakah
        // judul tersembunyi mengandung "Jalan".
        $tua = $this->createReport([
            'title' => 'Jalan Rusak Parah Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);
        // created_at bukan fillable — set lewat forceFill sesudah buat.
        $tua->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
        $baru = $this->createReport([
            'title' => 'Drainase Tersumbat Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));

        $this->assertSame(
            [$baru->public_id, $tua->public_id],
            $markers->pluck('public_id')->all()
        );
    }

    // ------------------------------------------------------------------
    // R11-17 — dukungan hanya untuk laporan yang SUDAH disetujui.
    // ------------------------------------------------------------------

    public function test_r11_17_dukungan_ditolak_untuk_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Opsi 1 (2026-12-07, 18:26): menunggu_admin ikut diblokir —
        // kontennya belum tampil publik, jadi dukungannya voting buta.
        foreach ([Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN] as $status) {
            $report = $this->createReport([
                'title' => 'Jalan Rusak Di Sukadana',
                'description' => 'Deskripsi biasa yang cukup panjang.',
                'status' => $status,
            ]);

            $this->post('/permasalahan/'.$report->public_id.'/dukung')
                ->assertRedirect()
                ->assertSessionHas('support_error', 'Laporan ini masih menunggu verifikasi, sehingga belum dapat didukung.');

            $this->assertDatabaseCount('report_supports', 0);
        }
    }

    public function test_r11_17_dukungan_tetap_jalan_untuk_laporan_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertRedirect()
            ->assertSessionHas('support_success', 'Terima kasih — dukungan Anda sudah tercatat.');

        $this->assertDatabaseCount('report_supports', 1);
    }

    public function test_r11_17_tombol_dukung_nonaktif_dengan_penjelasan_bila_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertSee('Dukungan dibuka setelah laporan disetujui untuk diteruskan.')
            // Tidak ada form dukung (tombolnya nonaktif, bukan form).
            ->assertDontSee(route('reports.support', ['public_id' => $report->public_id]));
    }

    public function test_r11_17_laporan_belum_disetujui_tidak_masuk_juga_banyak_didukung(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $tersembunyi = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);
        $this->beriDukungan($tersembunyi, 2);

        $utama = $this->createReport([
            'title' => 'Jembatan Ambruk Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_SELESAI,
        ]);

        $this->get('/permasalahan/'.$utama->public_id)
            ->assertOk()
            ->assertDontSee(route('reports.show', ['public_id' => $tersembunyi->public_id]));
    }

    // ------------------------------------------------------------------
    // R11-18 — kronologi / dampak / aspirasi tampil di lacak + Riwayat
    // bila laporan SUDAH disetujui; tetap disembunyikan bila belum.
    // ------------------------------------------------------------------

    public function test_r11_18_lacak_tampilkan_narasi_bila_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanBernarasi(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('KRONOLOGI-UNIK-111')
            ->assertSee('DAMPAK-UNIK-111')
            ->assertSee('ASPIRASI-UNIK-111');
    }

    public function test_r11_18_lacak_sembunyikan_narasi_bila_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanBernarasi(['status' => Report::STATUS_BARU]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('KRONOLOGI-UNIK-111')
            ->assertDontSee('DAMPAK-UNIK-111')
            ->assertDontSee('ASPIRASI-UNIK-111')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    public function test_r11_18_riwayat_pemilik_terverifikasi_melihat_narasi_bila_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->buatLaporanBernarasi(['status' => Report::STATUS_TERUSKAN]);

        $this->withSession([
            'riwayat_verified:'.$report->tracking_code => true,
            'riwayat_verified_at:'.$report->tracking_code => now()->timestamp,
        ])->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('KRONOLOGI-UNIK-111')
            ->assertSee('DAMPAK-UNIK-111')
            ->assertSee('ASPIRASI-UNIK-111');
    }

    public function test_r11_18_riwayat_pemilik_melihat_narasi_sendiri_bila_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Keputusan user 2026-12-07: "pemilik bisa lihat sendiri,
        // only pemilik ya" — pemilik terverifikasi melihat narasi
        // laporannya sendiri walau belum disetujui (sama seperti
        // foto + deskripsi). Publik tetap tidak melihat.
        $report = $this->buatLaporanBernarasi(['status' => Report::STATUS_BARU]);

        $this->withSession([
            'riwayat_verified:'.$report->tracking_code => true,
            'riwayat_verified_at:'.$report->tracking_code => now()->timestamp,
        ])->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee('KRONOLOGI-UNIK-111')
            ->assertSee('DAMPAK-UNIK-111')
            ->assertSee('ASPIRASI-UNIK-111');
    }

    // ------------------------------------------------------------------
    // R11-20 — judul halaman publik memakai <h1>.
    // ------------------------------------------------------------------

    public function test_r11_20_judul_halaman_publik_memakai_h1(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->get('/lapor')->assertOk()->assertSee('<h1>Lapor Masalah</h1>', false);
        $this->get('/permasalahan')->assertOk()->assertSee('<h1>Permasalahan</h1>', false);
        $this->get('/permasalahan/'.$report->public_id)->assertOk()->assertSee('<h1>Jalan Rusak Di Sukadana</h1>', false);
        $this->get('/tentang')->assertOk()->assertSee('<h1>Tentang Lampung Care</h1>', false);
        $this->get('/darurat')->assertOk()->assertSee('<h1>Nomor Darurat</h1>', false);
    }
}
