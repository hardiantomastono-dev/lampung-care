<?php

namespace Tests\Feature;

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
 * Ekspor laporan (CSV) untuk dinas — ZIP #72.
 *
 * Aturan keras yang dijaga tes ini: nama pelapor TIDAK ADA di CSV dan
 * nomor WA mentah TIDAK PERNAH muncul — kolom WhatsApp hanya berisi
 * hasil Report::waTersamar().
 */
class AdminExportReportsTest extends TestCase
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
        // EnsureAdmin menolak sesi admin tanpa stempel login
        // (admin_login_at) — actingAs tidak mengisinya.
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

    public function test_admin_bisa_unduh_csv_dengan_isi_benar(): void
    {
        $this->loginAdmin();

        $instansi = Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas Pekerjaan Umum',
        ]);
        $report = $this->createReport([
            'title' => 'Jalan rusak parah',
            'description' => 'Jalan rusak, membahayakan warga.',
            'status' => 'diteruskan',
            'urgency' => 'tinggi',
            'institution_id' => $instansi->id,
        ]);
        $report->forceFill(['ai_category_id' => $this->otherCategory->id])->save();

        // H20-M2: ekspor POST + konfirmasi kata sandi.
        $response = $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123']);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertHeader(
            'Content-Disposition',
            'attachment; filename="lampung-care-laporan-'.today()->format('Y-m-d').'.csv"'
        );

        $content = $response->streamedContent();
        $rows = $this->parseCsv($content);

        $this->assertSame([
            'ID Publik',
            'Kategori',
            'Status',
            'Kecamatan',
            'Desa',
            'Alamat',
            'Deskripsi',
            'Tanggal Lapor',
            'Instansi Tujuan',
            'Urgensi',
            'Saran Kategori (Analisis)',
            'WhatsApp',
        ], $rows[0]);

        $this->assertCount(2, $rows, 'Satu baris data + header.');
        $this->assertSame([
            $report->public_id,
            $this->category->name,
            'Diteruskan',
            $this->district->name,
            $this->village->name,
            'RT 03 RW 01, dekat balai desa',
            'Jalan rusak, membahayakan warga.',
            $report->created_at->format('Y-m-d H:i'),
            'Dinas Pekerjaan Umum',
            'Tinggi',
            $this->otherCategory->name,
            $report->waTersamar(),
        ], $rows[1]);

        // ATURAN KERAS: nama pelapor + WA mentah tidak boleh ada di CSV.
        $this->assertStringNotContainsString('Budi Santoso', $content);
        $this->assertStringNotContainsString('081234567890', $content);
        $this->assertStringContainsString($report->waTersamar(), $content);
    }

    public function test_tamu_dan_warga_tidak_bisa_unduh_csv(): void
    {
        $this->createReport();

        $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123'])->assertRedirect('/admin/login');
    }

    public function test_filter_status_diteruskan_ke_ekspor(): void
    {
        $this->loginAdmin();

        $baru = $this->createReport(['status' => 'baru_masuk']);
        $selesai = $this->createReport(['status' => 'selesai']);

        $content = $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123', 'status' => 'selesai'])->assertOk()->streamedContent();
        $rows = $this->parseCsv($content);

        $this->assertCount(2, $rows);
        $this->assertSame($selesai->public_id, $rows[1][0]);
        $this->assertStringNotContainsString($baru->public_id, $content);
    }

    public function test_filter_kategori_diteruskan_ke_ekspor(): void
    {
        $this->loginAdmin();

        $satu = $this->createReport(['category_id' => $this->category->id, 'status' => 'diteruskan']);
        $lain = $this->createReport(['category_id' => $this->otherCategory->id, 'status' => 'diteruskan']);

        $content = $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123', 'category_id' => $this->otherCategory->id])
            ->assertOk()->streamedContent();
        $rows = $this->parseCsv($content);

        $this->assertCount(2, $rows);
        $this->assertSame($lain->public_id, $rows[1][0]);
        $this->assertSame($this->otherCategory->name, $rows[1][1]);
        $this->assertStringNotContainsString($satu->public_id, $content);
    }

    public function test_filter_pencarian_diteruskan_ke_ekspor(): void
    {
        $this->loginAdmin();

        $cocok = $this->createReport(['title' => 'Jembatan Ambruk Total', 'status' => 'diteruskan']);
        $tidak = $this->createReport(['title' => 'Lampu Jalan Mati', 'status' => 'diteruskan']);

        $content = $this->post('/admin/laporan/ekspor', ['current_password' => 'admin123', 'q' => 'Jembatan'])->assertOk()->streamedContent();
        $rows = $this->parseCsv($content);

        $this->assertCount(2, $rows);
        $this->assertSame($cocok->public_id, $rows[1][0]);
        $this->assertStringNotContainsString($tidak->public_id, $content);
    }

    public function test_koma_petik_dan_baris_baru_di_escaping_dengan_benar(): void
    {
        $this->loginAdmin();

        $report = $this->createReport([
            'description' => "Jalan \"rusak\", parah\nsampai dua baris.",
            'address_detail' => 'RT 03, RW 01',
            'status' => 'diteruskan',
        ]);

        $rows = $this->parseCsv($this->post('/admin/laporan/ekspor', ['current_password' => 'admin123'])->assertOk()->streamedContent());

        $this->assertCount(2, $rows);
        $this->assertSame("Jalan \"rusak\", parah\nsampai dua baris.", $rows[1][6]);
        $this->assertSame('RT 03, RW 01', $rows[1][5]);
        $this->assertSame($report->public_id, $rows[1][0]);
    }

    public function test_saran_kategori_ai_kosong_bila_tidak_ada(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'diteruskan']);

        $rows = $this->parseCsv($this->post('/admin/laporan/ekspor', ['current_password' => 'admin123'])->assertOk()->streamedContent());

        $this->assertCount(2, $rows);
        $this->assertSame('', $rows[1][10]);
        $this->assertSame($report->public_id, $rows[1][0]);
    }

    public function test_tombol_unduh_csv_di_daftar_membawa_filter_saat_ini(): void
    {
        $this->loginAdmin();

        // H20-M2: form ekspor POST membawa filter + kata sandi.
        $this->get('/admin/laporan?status=selesai')
            ->assertOk()
            ->assertSee('action="'.route('admin.reports.export').'"', false)
            ->assertSee('name="status" value="selesai"', false)
            ->assertSee('name="current_password"', false);
    }
}
