<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Institution;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Perbaikan Hunt Putaran 15 (ZIP #80).
 *
 * Mengunci: netralisasi formula injection CSV (H15-M1), gate status
 * surat pengantar (H15-M2), laporan demo keluar dari CSV (H15-M4),
 * urutan instansi surat = urutan penerusan (H15-M5), flash reanalyze
 * sadar-mode (H15-M9), teks kartu SLA inklusif (H15-r05), peringatan
 * QR di deploy:check (H15-r08).
 */
class Hunt15FixesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    protected function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    /** Parse isi CSV (BOM dihapus dulu) jadi larik baris fgetcsv. */
    protected function parseCsv(string $content): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content, 'CSV harus diawali BOM UTF-8.');

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, substr($content, 3));
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    protected function unduhCsv(array $query = []): array
    {
        // H20-M2: ekspor POST + konfirmasi kata sandi.
        return $this->parseCsv(
            $this->post('/admin/laporan/ekspor', array_merge(['current_password' => 'admin123'], $query))
                ->assertOk()->streamedContent()
        );
    }

    // ------------------------------------------------------------------
    // H15-M1 — formula injection CSV
    // ------------------------------------------------------------------

    public function test_csv_menetralisasi_formula_injection(): void
    {
        $this->loginAdmin();

        $katRumus = Category::create(['name' => '=KATEGORI', 'slug' => 'kat-rumus']);
        $dinasRumus = Institution::create([
            'category_id' => $this->category->id,
            'name' => '-Dinas Rumus',
        ]);
        $katAi = Category::create(['name' => '+Kategori AI', 'slug' => 'kat-ai']);

        $report = $this->createReport([
            'description' => '=2+5',
            'address_detail' => '@alamat-rumus',
            'institution_id' => $dinasRumus->id,
            'status' => 'diteruskan',
        ]);
        $report->forceFill(['ai_category_id' => $katAi->id])->save();

        $reportSpasi = $this->createReport([
            'description' => ' =2+5',
            'category_id' => $katRumus->id,
            'status' => 'diteruskan',
        ]);

        $rows = $this->unduhCsv();

        // Baris diurutkan "mendesak dulu" — cari per public_id.
        $baris = [];
        foreach (array_slice($rows, 1) as $row) {
            $baris[$row[0]] = $row;
        }

        // Header kolom pertama jujur (H15-M6): ID Publik, bukan Kode Lacak.
        $this->assertSame('ID Publik', $rows[0][0]);

        $this->assertSame("'=2+5", $baris[$report->public_id][6], 'Deskripsi =... harus diawali apostrof.');
        $this->assertSame("'@alamat-rumus", $baris[$report->public_id][5], 'Alamat @... harus diawali apostrof.');
        $this->assertSame("'-Dinas Rumus", $baris[$report->public_id][8], 'Nama instansi -... harus diawali apostrof.');
        $this->assertSame("'+Kategori AI", $baris[$report->public_id][10], 'Saran kategori AI +... harus diawali apostrof.');
        $this->assertSame("'=2+5", $baris[$reportSpasi->public_id][6], 'Rumus sesudah spasi di depan ikut dinetralisasi.');
        $this->assertSame("'=KATEGORI", $baris[$reportSpasi->public_id][1], 'Nama kategori =... harus diawali apostrof.');
    }

    public function test_csv_nilai_normal_tetap_utuh_tanpa_apostrof(): void
    {
        $this->loginAdmin();

        $report = $this->createReport([
            'description' => 'Jalan rusak, membahayakan warga.',
            'status' => 'diteruskan',
        ]);

        $rows = $this->unduhCsv();

        $this->assertCount(2, $rows);
        $this->assertSame('Jalan rusak, membahayakan warga.', $rows[1][6]);
        $this->assertSame('RT 03 RW 01, dekat balai desa', $rows[1][5]);
        $this->assertStringNotContainsString("'", $rows[1][6]);
    }

    // ------------------------------------------------------------------
    // H15-M2 — gate status surat pengantar
    // ------------------------------------------------------------------

    public function test_surat_ditolak_untuk_laporan_belum_diteruskan(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'baru_masuk']);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertRedirect()
            ->assertSessionHas('error', 'Surat pengantar hanya bisa dibuat untuk laporan yang sudah diteruskan — laporan '.$report->tracking_code.' masih berstatus "Baru Masuk".');
    }

    public function test_surat_ditolak_untuk_laporan_demo_meski_diteruskan(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'diteruskan', 'is_demo' => true]);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertRedirect()
            ->assertSessionHas('error', 'Surat pengantar tidak bisa dibuat untuk laporan demo.');
    }

    public function test_surat_boleh_untuk_laporan_diteruskan(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'diteruskan']);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')->assertOk();
    }

    // ------------------------------------------------------------------
    // H15-M4 — laporan demo keluar dari CSV
    // ------------------------------------------------------------------

    public function test_csv_tidak_memuat_laporan_demo(): void
    {
        $this->loginAdmin();

        $asli = $this->createReport(['status' => 'diteruskan']);
        $demo = $this->createReport(['status' => 'diteruskan', 'is_demo' => true]);

        $content = $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123'])->assertOk()->streamedContent();
        $rows = $this->parseCsv($content);

        $this->assertCount(2, $rows, 'Hanya 1 baris data (laporan asli) + header.');
        $this->assertSame($asli->public_id, $rows[1][0]);
        $this->assertStringNotContainsString($demo->public_id, $content);
    }

    // ------------------------------------------------------------------
    // H15-M5 — DIBALIK H19-M6: pilihan manual/ditetapkan menang
    // atas saran AI (surat tidak boleh menimpa koreksi admin).
    // ------------------------------------------------------------------

    public function test_surat_memakai_dinas_manual_lebih_dulu_daripada_saran_ai(): void
    {
        $this->loginAdmin();

        Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas AI',
        ]);
        $manual = Institution::create([
            'category_id' => $this->otherCategory->id,
            'name' => 'Dinas Manual',
        ]);
        $report = $this->createReport([
            'status' => 'diteruskan',
            'institution_id' => $manual->id,
        ]);
        $report->forceFill(['ai_category_id' => $this->category->id])->save();

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Manual', $content);
        $this->assertStringNotContainsString('Dinas AI', $content);
    }

    // ------------------------------------------------------------------
    // H15-M9 — flash reanalyze sadar-mode
    // ------------------------------------------------------------------

    public function test_reanalyze_mode_aturan_flash_menyebut_mode_aturan(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => Report::STATUS_BARU]);

        $this->post(route('admin.reports.reanalyze', ['report' => $report->id]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Analisis (Mode Aturan) berhasil dijalankan ulang untuk laporan '.$report->tracking_code.'.');

        $this->assertSame('aturan', $report->fresh()->ai_mode);
    }

    // ------------------------------------------------------------------
    // H15-r05 — teks kartu SLA inklusif
    // ------------------------------------------------------------------

    public function test_kartu_sla_menulis_7_hari_atau_lebih(): void
    {
        $report = $this->createReport(['status' => 'baru_masuk']);
        $report->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->loginAdmin();

        $this->get('/admin')->assertOk()
            ->assertSee('biasa 7 hari atau lebih, darurat 3 hari atau lebih')
            ->assertDontSee('lebih dari 7 hari');
    }

    // ------------------------------------------------------------------
    // H15-r08 — peringatan QR di deploy:check
    // ------------------------------------------------------------------

    public function test_deploy_check_memperingatkan_qr_bila_app_url_localhost(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'http://localhost:8000',
        ]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('kode QR kode lacak')
            ->assertExitCode(1);
    }
}
