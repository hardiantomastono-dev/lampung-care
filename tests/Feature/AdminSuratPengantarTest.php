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
 * Surat pengantar ke dinas (ZIP #73): halaman HTML ramah-cetak
 * (GET /admin/laporan/{report}/surat-pengantar).
 *
 * Aturan keras yang dijaga tes ini: nama pelapor TIDAK ADA di surat
 * dan nomor WA TIDAK PERNAH muncul — mentah MAUPUN tersamar
 * (surat ini tentang laporannya, bukan orangnya).
 *
 * Instansi tujuan efektif = Report::dinasEfektif() (H19-M6):
 * pilihan manual/dinas yang sudah ditetapkan > saran AI
 * (instansi kategori saran AI) > instansi otomatis kategori.
 *
 * H15-M2: surat HANYA untuk laporan diteruskan/selesai (bukan demo)
 * — laporan yang belum disetujui ditolak dengan pesan jelas.
 */
class AdminSuratPengantarTest extends TestCase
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

    protected function nomorSurat(Report $report): string
    {
        // R-5 (Hunt 17): nomor surat memakai public_id, bukan
        // tracking_code (kode lacak rahasia — tidak boleh bocor ke
        // dinas lewat surat yang dicetak).
        return 'SP-LC/'.$report->public_id.'/'.$report->created_at->format('m/Y');
    }

    public function test_admin_bisa_buka_surat_dengan_isi_benar_tanpa_data_pelapor(): void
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
            'institution_id' => $instansi->id,
        ]);

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        // Isi surat: kop + nomor + ringkasan laporan + dinas tujuan.
        $this->assertStringContainsString('Lampung Care', $content);
        $this->assertStringContainsString($this->nomorSurat($report), $content);
        // R-5 (Hunt 17): kode lacak TIDAK BOLEH ada di surat —
        // nomor surat (public_id) yang menjadi rujukan ke dinas.
        $this->assertStringNotContainsString($report->tracking_code, $content);
        $this->assertStringContainsString($this->category->name, $content);
        $this->assertStringContainsString($this->district->name, $content);
        $this->assertStringContainsString($this->village->name, $content);
        $this->assertStringContainsString('RT 03 RW 01, dekat balai desa', $content);
        $this->assertStringContainsString('Jalan rusak, membahayakan warga.', $content);
        $this->assertStringContainsString('Dinas Pekerjaan Umum', $content);
        // Tombol cetak + perintah print ada (cetak ke PDF via browser).
        $this->assertStringContainsString('Cetak Surat', $content);
        $this->assertStringContainsString('window.print()', $content);

        // ATURAN KERAS: tanpa nama pelapor, tanpa WA mentah/tersamar.
        $this->assertStringNotContainsString('Budi Santoso', $content);
        $this->assertStringNotContainsString('081234567890', $content);
        $this->assertStringNotContainsString($report->waTersamar(), $content);
    }

    public function test_tamu_tidak_bisa_buka_surat(): void
    {
        $report = $this->createReport();

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertRedirect('/admin/login');
    }

    public function test_instansi_dari_kategori_bila_belum_ditetapkan(): void
    {
        $this->loginAdmin();

        Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas Kesehatan',
        ]);
        // Tanpa institution_id: surat memakai instansi otomatis kategori.
        $report = $this->createReport(['status' => 'diteruskan']);

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Kesehatan', $content);
    }

    public function test_instansi_manual_menang_atas_instansi_kategori(): void
    {
        $this->loginAdmin();

        Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas Kesehatan',
        ]);
        $manual = Institution::create([
            'category_id' => $this->otherCategory->id,
            'name' => 'Dinas Sosial',
        ]);
        $report = $this->createReport([
            'status' => 'diteruskan',
            'institution_id' => $manual->id,
        ]);

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Sosial', $content);
        $this->assertStringNotContainsString('Dinas Kesehatan', $content);
    }

    public function test_saran_ai_dipakai_bila_kategori_tanpa_instansi(): void
    {
        $this->loginAdmin();

        // Kategori laporan (otherCategory) tanpa instansi; saran AI
        // menunjuk kategori pertama yang punya instansi.
        Institution::create([
            'category_id' => $this->category->id,
            'name' => 'Dinas Pekerjaan Umum',
        ]);
        $report = $this->createReport([
            'category_id' => $this->otherCategory->id,
            'status' => 'diteruskan',
        ]);
        $report->forceFill(['ai_category_id' => $this->category->id])->save();

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas Pekerjaan Umum', $content);
    }

    public function test_tanpa_instansi_sama_sekali_tetap_tampil(): void
    {
        $this->loginAdmin();

        // Tidak ada instansi di mana pun: surat tetap 200 dengan
        // penanda dinas belum ditentukan (bukan 404).
        $report = $this->createReport(['status' => 'diteruskan']);

        $content = $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Dinas tujuan belum ditentukan', $content);
        // R-5 (Hunt 17): kode lacak tidak ada di surat.
        $this->assertStringNotContainsString($report->tracking_code, $content);
    }

    public function test_tombol_surat_pengantar_ada_di_halaman_detail(): void
    {
        $this->loginAdmin();

        // H20-M1: tombol hanya untuk Admin + status diteruskan/selesai.
        $report = $this->createReport(['status' => 'diteruskan']);

        $content = $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            '/admin/laporan/'.$report->id.'/surat-pengantar',
            $content
        );
        $this->assertStringContainsString('Surat Pengantar', $content);
    }
}
