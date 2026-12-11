<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\ReportDuplicateMark;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #122: deteksi laporan ganda.
 *
 * - Agen menandai laporan mirip (kecamatan/desa + kategori +
 *   kemiripan isi teks) saat analisis, Mode Aturan tanpa kunci.
 * - Panel admin: tautan laporan mirip + alasan bahasa manusia;
 *   admin memutuskan abaikan/gabungkan (human-in-the-loop,
 *   tercatat + audit; gabungkan tidak menghapus/mengubah status).
 * - Publik tidak melihat tanda/kata AI; data pelapor tidak bocor;
 *   Pengamat read-only, Petugas hanya pasangan diteruskan/selesai.
 * - Laporan lama jujur bila pemeriksaan belum pernah jalan.
 */
class Zip122DeteksiLaporanGandaTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'staf-'.$peran.'@lampungcare.local',
            'password' => Hash::make('admin123'),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        return $staf;
    }

    /** Laporan lama yang mirip persis isi+lokasi+kategori default. */
    private function loginSebagai(User $user): void
    {
        // Ganti staf di tengah tes: sesi lama membawa hash kata
        // sandi staf sebelumnya (AuthenticateSession menendang).
        $this->flushSession();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function laporanLamaMirip(array $overrides = []): Report
    {
        return $this->createReport(array_merge([
            'status' => Report::STATUS_ADMIN,
            'reporter_name' => 'Sari Rahasia',
            'reporter_wa' => '089988877766',
        ], $overrides));
    }

    private function analisisBaru(array $overrides = []): Report
    {
        $report = $this->createReport(array_merge(['status' => Report::STATUS_BARU], $overrides));

        $this->assertTrue(app(AiAgentService::class)->analyze($report));

        return $report->fresh();
    }

    public function test_agen_menandai_laporan_mirip_mode_aturan_dengan_alasan(): void
    {
        $lama = $this->laporanLamaMirip();
        $baru = $this->analisisBaru();

        $this->assertSame('aturan', $baru->ai_mode);
        $tanda = ReportDuplicateMark::where('report_id', $baru->id)->sole();
        $this->assertSame($lama->id, $tanda->duplicate_report_id);
        $this->assertSame(ReportDuplicateMark::STATUS_DITANDAI, $tanda->status);
        $this->assertStringContainsString('Kecamatan sama', $tanda->alasan);
        $this->assertStringContainsString('desa sama', $tanda->alasan);
        $this->assertStringContainsString('kategori sama', $tanda->alasan);
        $this->assertStringContainsString('kata kunci sama', $tanda->alasan);
        // Data pelapor tidak pernah masuk alasan/jejak.
        $this->assertStringNotContainsString('Sari Rahasia', $tanda->alasan);
        $this->assertStringNotContainsString('089988877766', $tanda->alasan);

        // Langkah jejak duplikat tercatat berurutan.
        $langkah = $baru->ai_trace['langkah'];
        $this->assertSame(
            ['klasifikasi', 'kelengkapan', 'urgensi', 'duplikat', 'rekomendasi', 'gemini'],
            array_column($langkah, 'tool')
        );
        $this->assertStringContainsString('Ditemukan 1 laporan mirip', $langkah[3]['hasil']);

        // Analisis tidak memutuskan apa pun sendiri.
        $this->assertSame(Report::STATUS_ADMIN, $baru->status);
        $this->assertSame(Report::STATUS_ADMIN, $lama->fresh()->status);
    }

    public function test_tidak_menandai_beda_kecamatan_beda_isi_atau_demo(): void
    {
        // Teks sama persis tetapi kecamatan+desa lain.
        $this->laporanLamaMirip([
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
        ]);
        // Sekecamatan+sedesa+sekategori tetapi isi sama sekali beda.
        $this->laporanLamaMirip([
            'title' => 'Lampu penerangan padam total',
            'description' => 'Penerangan jalan lingkungan mati sejak kemarin malam sehingga gelap gulita.',
        ]);
        // Mirip persis tetapi laporan demo vs laporan sungguhan.
        $this->laporanLamaMirip(['is_demo' => true]);

        $baru = $this->analisisBaru();

        $this->assertSame(0, ReportDuplicateMark::where('report_id', $baru->id)->count());
        $this->assertStringContainsString(
            'Tidak ditemukan laporan mirip',
            $baru->ai_trace['langkah'][3]['hasil']
        );
    }

    public function test_panel_admin_tautan_alasan_dan_tombol_keputusan(): void
    {
        $lama = $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $this->loginAdmin();

        $this->get(route('admin.reports.show', ['report' => $baru->id]))
            ->assertOk()
            ->assertSee('Laporan Mirip (kemungkinan ganda)')
            ->assertSee($lama->title)
            ->assertSee(route('admin.reports.show', ['report' => $lama->id]), false)
            ->assertSee('Alasan mirip: Kecamatan sama')
            ->assertSee('Bukan Duplikat (Abaikan)')
            ->assertSee('Gabungkan (Laporan yang Sama)')
            // Data pelapor pasangan tidak bocor lewat panel.
            ->assertDontSee('Sari Rahasia')
            ->assertDontSee('089988877766');
    }

    public function test_abaikan_tercatat_audit_dan_tidak_ditandai_ulang(): void
    {
        $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $tanda = ReportDuplicateMark::sole();
        $admin = $this->loginAdmin();

        $this->post(route('admin.reports.duplicate-decision', ['report' => $baru->id, 'mark' => $tanda->id]), [
            'keputusan' => 'abaikan',
        ])->assertRedirect()->assertSessionHas('success');

        $tanda->refresh();
        $this->assertSame(ReportDuplicateMark::STATUS_DIABAIKAN, $tanda->status);
        $this->assertSame($admin->id, $tanda->decided_by);
        $this->assertNotNull($tanda->decided_at);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'abaikan_laporan_mirip')->count());

        // Analisis ulang tidak menghidupkan tanda yang diabaikan.
        $this->assertTrue(app(AiAgentService::class)->analyze($baru->fresh()));
        $this->assertSame(ReportDuplicateMark::STATUS_DIABAIKAN, $tanda->fresh()->status);
        $this->assertSame(1, ReportDuplicateMark::count());
    }

    public function test_gabungkan_tercatat_tanpa_menghapus_atau_mengubah_status(): void
    {
        $lama = $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $tanda = ReportDuplicateMark::sole();
        $this->loginAdmin();

        $this->post(route('admin.reports.duplicate-decision', ['report' => $baru->id, 'mark' => $tanda->id]), [
            'keputusan' => 'gabungkan',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(ReportDuplicateMark::STATUS_DIGABUNGKAN, $tanda->fresh()->status);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'gabungkan_laporan_mirip')->count());
        // Kedua laporan utuh, status tidak berubah otomatis.
        $this->assertNotNull(Report::find($lama->id));
        $this->assertNotNull(Report::find($baru->id));
        $this->assertSame(Report::STATUS_ADMIN, $lama->fresh()->status);
        $this->assertSame(Report::STATUS_ADMIN, $baru->fresh()->status);

        // Klik kedua idempoten: tanpa audit ganda, keputusan utuh.
        $this->post(route('admin.reports.duplicate-decision', ['report' => $baru->id, 'mark' => $tanda->id]), [
            'keputusan' => 'abaikan',
        ])->assertRedirect();
        $this->assertSame(ReportDuplicateMark::STATUS_DIGABUNGKAN, $tanda->fresh()->status);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'abaikan_laporan_mirip')->count());
    }

    public function test_pengamat_hanya_melihat_dan_petugas_tidak_bocor(): void
    {
        $lama = $this->laporanLamaMirip(['title' => 'Judul pasangan rahasia petugas']);
        $baru = $this->analisisBaru();
        $tanda = ReportDuplicateMark::sole();

        // Pengamat: melihat panel, tanpa tombol, POST 403.
        $this->loginSebagai($this->buatStaf(User::PERAN_PENGAMAT));
        $this->get(route('admin.reports.show', ['report' => $baru->id]))
            ->assertOk()
            ->assertSee('Laporan Mirip (kemungkinan ganda)')
            ->assertDontSee('Bukan Duplikat (Abaikan)')
            ->assertDontSee('Gabungkan (Laporan yang Sama)');
        $this->post(route('admin.reports.duplicate-decision', ['report' => $baru->id, 'mark' => $tanda->id]), [
            'keputusan' => 'abaikan',
        ])->assertForbidden();

        // Petugas: laporan ini diteruskan (boleh dibuka), pasangan
        // masih menunggu admin (di luar cakupan) — judul/tautan/
        // alasan pasangan tidak bocor, POST 403.
        $baru->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $this->loginSebagai($this->buatStaf(User::PERAN_PETUGAS));
        $this->get(route('admin.reports.show', ['report' => $baru->id]))
            ->assertOk()
            ->assertSee('di luar cakupan peran Anda')
            ->assertDontSee('Judul pasangan rahasia petugas')
            ->assertDontSee('Alasan mirip:');
        $this->post(route('admin.reports.duplicate-decision', ['report' => $baru->id, 'mark' => $tanda->id]), [
            'keputusan' => 'gabungkan',
        ])->assertForbidden();

        $this->assertSame(ReportDuplicateMark::STATUS_DITANDAI, $tanda->fresh()->status);
        $this->assertSame($lama->id, $tanda->duplicate_report_id);
    }

    public function test_publik_tidak_melihat_tanda_mirip(): void
    {
        $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $this->assertSame(1, ReportDuplicateMark::count());
        // Alasan tidak ikut terserialisasi.
        $this->assertArrayNotHasKey('alasan', ReportDuplicateMark::sole()->toArray());

        $this->masukSebagaiWarga();
        foreach ([
            route('track.show', ['kode' => $baru->tracking_code]),
            route('reports.show', ['public_id' => $baru->public_id]),
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('Laporan Mirip')
                ->assertDontSee('kemungkinan ganda')
                ->assertDontSee('Alasan mirip')
                ->assertDontSee('Pemeriksaan laporan mirip');
        }
    }

    public function test_laporan_lama_jujur_dan_tanda_masuk_tetap_tampil(): void
    {
        // Analisis lama sebelum deteksi dicatat: jujur belum tersedia,
        // bukan klaim "tidak ditemukan".
        $lama = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
            'title' => 'Penerangan lingkungan padam',
            'description' => 'Lampu lingkungan mati total sejak kemarin sehingga jalan gelap gulita.',
        ]);
        $lama->tulisKolomInternal([
            'ai_mode' => 'aturan',
            'ai_urgency' => 'sedang',
            'ai_analyzed_at' => now()->subDays(3),
            'ai_trace' => null,
        ]);
        $this->loginAdmin();
        $this->get(route('admin.reports.show', ['report' => $lama->id]))
            ->assertOk()
            ->assertSee('Pemeriksaan laporan mirip belum tersedia untuk analisis lama')
            ->assertDontSee('Tidak ditemukan laporan mirip pada analisis terakhir');

        // Laporan belum dianalisis tetapi ditandai dari analisis
        // pasangannya: panel tetap tampil di laporan itu.
        $pasangan = $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $this->assertSame($pasangan->id, ReportDuplicateMark::sole()->duplicate_report_id);
        $this->assertNull($pasangan->fresh()->ai_analyzed_at);

        $this->get(route('admin.reports.show', ['report' => $pasangan->id]))
            ->assertOk()
            ->assertSee('Laporan Mirip (kemungkinan ganda)')
            ->assertSee(route('admin.reports.show', ['report' => $baru->id]), false);
    }

    public function test_tanda_milik_laporan_lain_404(): void
    {
        $this->laporanLamaMirip();
        $baru = $this->analisisBaru();
        $tanda = ReportDuplicateMark::sole();
        $asing = $this->createReport([
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
            'title' => 'Laporan asing sama sekali',
            'description' => 'Isi laporan asing yang tidak berhubungan dengan pasangan mana pun.',
        ]);
        $this->loginAdmin();

        $this->post(route('admin.reports.duplicate-decision', ['report' => $asing->id, 'mark' => $tanda->id]), [
            'keputusan' => 'abaikan',
        ])->assertNotFound();
        $this->assertSame(ReportDuplicateMark::STATUS_DITANDAI, $tanda->fresh()->status);
        $this->assertSame($baru->id, $tanda->report_id);
    }
}
