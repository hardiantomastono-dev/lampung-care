<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class ReportSubmissionTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_submit_valid_redirect_ke_lapor_dan_tersimpan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Sejak 2026-12-06: sesudah lapor, pengguna TETAP di halaman
        // Lapor (bukan dialihkan ke /lacak); kode lacak dibawa lewat
        // session dan ditampilkan di atas form Lapor.
        $response = $this->post('/lapor', $this->validPayload());

        $response->assertStatus(302);
        $report = Report::first();
        $this->assertNotNull($report);
        // ZIP #95: sesudah terkirim redirect ke halaman sukses terpisah;
        // kode hanya di session pengirim (laporan_berhasil), bukan URL.
        $response->assertRedirectContains('/lapor/berhasil');
        $response->assertSessionHas('laporan_berhasil', fn ($data) => (array_values($data)[0]['tracking_code'] ?? null) === $report->tracking_code);
        $this->assertMatchesRegularExpression('/^LC-[A-Z0-9]{8}$/', $report->tracking_code);
        // Agen AI Tahap 2 (Langkah 4): analisis jalan sinkron sesudah
        // laporan tersimpan, jadi status langsung menunggu_admin
        // (bukan baru_masuk) dengan 2 riwayat: diterima + dianalisis.
        $this->assertSame('menunggu_admin', $report->status);
        $riwayat = $report->statusHistories()->orderBy('created_at')->get();
        $this->assertCount(2, $riwayat);
        $this->assertSame('baru_masuk', $riwayat[0]->status);
        $this->assertSame('Laporan diterima', $riwayat[0]->note);
        $this->assertSame('menunggu_admin', $riwayat[1]->status);
        $this->assertSame('Diverifikasi awal, menunggu persetujuan admin', $riwayat[1]->note);
    }

    public function test_submit_valid_foto_tersimpan_dengan_nama_hash(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload());

        $report = Report::first();
        // Nama file hash 40 karakter (hashName), bukan nama asli 'bukti.jpg'.
        $this->assertMatchesRegularExpression('#^reports/[A-Za-z0-9]{40}\.(jpg|jpeg|png|webp)$#', $report->photo_path);
        $this->assertStringNotContainsString('bukti.jpg', $report->photo_path);
        // H20-r06: foto laporan di disk privat 'foto', bukan public.
        Storage::disk('foto')->assertExists($report->photo_path);
        Storage::disk('public')->assertMissing($report->photo_path);
    }

    public function test_submit_valid_dengan_foto_jpeg_asli_kecil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->post('/lapor', $this->validPayload(['photo' => $this->realSmallJpeg()]));

        $response->assertStatus(302);
        $this->assertDatabaseCount('reports', 1);
        Storage::disk('foto')->assertExists(Report::first()->photo_path);
    }

    public function test_tracking_code_unik_untuk_dua_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload());
        $this->post('/lapor', $this->validPayload(['title' => 'Laporan kedua yang berbeda']));

        $this->assertDatabaseCount('reports', 2);
        $codes = Report::pluck('tracking_code')->all();
        $this->assertCount(2, array_unique($codes));
    }

    public function test_submit_gagal_judul_terlalu_pendek(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['title' => 'Pendek']))
            ->assertSessionHasErrors('title');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_deskripsi_terlalu_pendek(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['description' => 'Terlalu pendek']))
            ->assertSessionHasErrors('description');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_kategori_tidak_ada(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['category_id' => 99999]))
            ->assertSessionHasErrors('category_id');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_desa_beda_kecamatan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Desa milik kecamatan lain, dipasangkan dengan kecamatan pertama.
        $this->post('/lapor', $this->validPayload(['village_id' => $this->otherVillage->id]))
            ->assertStatus(422)
            ->assertSessionHasErrors('village_id');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_file_teks_berekstensi_jpg(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $fake = UploadedFile::fake()->create('palsu.jpg', 10, 'text/plain');

        $this->post('/lapor', $this->validPayload(['photo' => $fake]))
            ->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_foto_lebih_dari_5mb(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $besar = UploadedFile::fake()->create('besar.jpg', 5121, 'image/jpeg');

        $this->post('/lapor', $this->validPayload(['photo' => $besar]))
            ->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_wa_salah_format(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // +62 kini VALID (bukan format salah) — lihat
        // test_submit_valid_wa_plus62_diterima di bawah.
        foreach (['12345', '08123abcde', '62812', '08 1234 5678'] as $wa) {
            $this->post('/lapor', $this->validPayload(['reporter_wa' => $wa]))
                ->assertSessionHasErrors('reporter_wa');
        }
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_valid_wa_plus62_diterima(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['reporter_wa' => '+628123456789']))
            ->assertStatus(302);

        $this->assertDatabaseCount('reports', 1);
        $this->assertSame('+628123456789', Report::first()->reporter_wa);
    }

    public function test_submit_gagal_tanpa_foto(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $payload = $this->validPayload();
        unset($payload['photo']);

        $this->post('/lapor', $payload)->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_gagal_tanpa_wa_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // WA WAJIB (keputusan user 5 Des 2026): laporan tanpa nomor
        // WhatsApp — dihapus dari payload maupun dikirim kosong —
        // ditolak dengan pesan wajib, bukan tersimpan.
        foreach (['tanpa_kolom' => null, 'string_kosong' => ''] as $kasus => $wa) {
            $payload = $this->validPayload();

            if ($kasus === 'tanpa_kolom') {
                unset($payload['reporter_wa']);
            } else {
                $payload['reporter_wa'] = $wa;
            }

            $this->post('/lapor', $payload)
                ->assertSessionHasErrors([
                    'reporter_wa' => 'Nomor WhatsApp wajib diisi sebagai kunci verifikasi Riwayat Saya.',
                ]);
        }

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_submit_berhasil_tanpa_nama_tapi_wa_terisi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Nama pelapor TETAP opsional (brief Bab 8): laporan tanpa nama
        // tapi WA terisi harus tersimpan; nama null, WA tersimpan utuh.
        $payload = $this->validPayload();
        unset($payload['reporter_name']);

        $this->post('/lapor', $payload)->assertStatus(302);
        $report = Report::first();
        $this->assertNull($report->reporter_name);
        $this->assertSame('081234567890', $report->reporter_wa);
    }

    public function test_submit_gagal_tanpa_detail_alamat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $payload = $this->validPayload();
        unset($payload['address_detail']);

        $this->post('/lapor', $payload)->assertSessionHasErrors('address_detail');
        $this->assertDatabaseCount('reports', 0);
    }

    /** Perbaikan publik (2026-12-05): form berjudul "Lapor Masalah",
     * urutan field persis preview, toggle Laporan Darurat, dan pemilih
     * foto "Pilih Foto". */
    public function test_form_lapor_sesuai_preview(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $html = $this->get('/lapor')->assertOk()->getContent();

        $this->assertStringContainsString('Lapor Masalah', $html);
        $this->assertStringContainsString('Laporan Darurat', $html);
        $this->assertStringContainsString('name="is_darurat"', $html);
        $this->assertStringContainsString('Pilih Foto', $html);
        $this->assertStringContainsString('Kirim Laporan', $html);

        // Urutan field: Nama -> WA -> Kecamatan -> Desa -> Jenis
        // masalah -> Laporan Darurat -> Judul -> Ceritakan -> Foto.
        $pos = [];
        foreach (['reporter_name', 'reporter_wa', 'district_id', 'village_id', 'category_id', 'is_darurat', 'title', 'description', 'photo'] as $field) {
            // ZIP #125: <head> kini punya meta name="description";
            // field form dicari lewat id+name supaya tidak tertukar meta.
            $pos[$field] = $field === 'description'
                ? strpos($html, 'id="description" name="description"')
                : strpos($html, 'name="' . $field . '"');
            $this->assertNotFalse($pos[$field], "Field {$field} harus ada di form.");
        }
        $this->assertLessThan($pos['reporter_wa'], $pos['reporter_name']);
        $this->assertLessThan($pos['district_id'], $pos['reporter_wa']);
        $this->assertLessThan($pos['village_id'], $pos['district_id']);
        $this->assertLessThan($pos['category_id'], $pos['village_id']);
        $this->assertLessThan($pos['is_darurat'], $pos['category_id']);
        $this->assertLessThan($pos['title'], $pos['is_darurat']);
        $this->assertLessThan($pos['description'], $pos['title']);
        $this->assertLessThan($pos['photo'], $pos['description']);
    }
}
