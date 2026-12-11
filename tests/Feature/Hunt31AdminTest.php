<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt Putaran 31 area AdminController (ZIP #119):
 * SEDANG3/C-S2/B-r11 kode hasil analisis hilang dari cache =
 * tidak terkonfirmasi; B-r10 analisis sesudah aksi tidak membaca
 * 'ok' dari ai_analyzed_at lama; A-r06/B-r12 + C-r01 ekspor CSV
 * peran + filter eksplisit diterapkan ulang per potongan;
 * B-r04 retry cetak token sesudah laporan terhapus; B-r07 batas
 * target audit penolakan kuota ganti email; B-r08 konstanta
 * batas penanda peta admin.
 */
class Hunt31AdminTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
        config(['otp.timing_delay_ms' => 0]);
    }

    private function loginStaf(string $peran = User::PERAN_ADMIN): User
    {
        $staf = new User([
            'name' => 'Staf Hunt31 '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'hunt31-'.$peran.'-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    private function panggilAdmin(string $metode, array $argumen = []): mixed
    {
        $ref = new ReflectionMethod(AdminController::class, $metode);
        $ref->setAccessible(true);

        return $ref->invokeArgs(app(AdminController::class), $argumen);
    }

    private function pasangLayananPalsu(callable $perilaku): void
    {
        $layanan = new class($perilaku) extends AiAgentService
        {
            public function __construct(private $perilaku) {}

            public function analyzeDenganHasil(Report $report): string
            {
                return ($this->perilaku)($report);
            }
        };
        $this->app->instance(AiAgentService::class, $layanan);
    }

    /** Cache store yang menelan titipan kode hasil analisis
     * (Cache::put job hilang sesaat) — kunci lain normal. */
    private function pasangCachePenelanKodeHasil(): void
    {
        Cache::extend('hunt31-penelan-hasil', function () {
            return new Repository(new class extends ArrayStore
            {
                public function put($key, $value, $seconds)
                {
                    if (str_starts_with((string) $key, 'analisis-hasil:')) {
                        return true; // seolah tersimpan, sebenarnya hilang
                    }

                    return parent::put($key, $value, $seconds);
                }
            });
        });
        config([
            'cache.stores.hunt31-penelan-hasil' => ['driver' => 'hunt31-penelan-hasil'],
            'cache.default' => 'hunt31-penelan-hasil',
        ]);
    }

    // ---------- SEDANG3/C-S2/B-r11: kode hasil hilang = tidak terkonfirmasi ----------

    public function test_reanalyze_kode_hasil_hilang_dari_cache_tidak_terkonfirmasi_bukan_gagal_pasti(): void
    {
        $admin = $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->pasangCachePenelanKodeHasil();

        // Analisis permintaan ini BENAR-BENAR berhasil + tersimpan
        // (versi naik), tetapi kode hasilnya hilang dari cache.
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill([
                'ai_version' => (int) ($r->ai_version ?? 0) + 1,
                'ai_analyzed_at' => now(),
                'ai_mode' => 'aturan',
            ])->save();

            return AiAgentService::HASIL_OK;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('warning')
            ->assertSessionMissing('error')
            ->assertSessionMissing('success');

        $flash = (string) session('warning');
        $this->assertStringContainsString('tidak terkonfirmasi', $flash);
        $this->assertStringContainsString('hasil mungkin sudah tersimpan', $flash);
        $this->assertStringContainsString('Muat ulang halaman untuk memastikan', $flash);
        $this->assertStringContainsString('slot kuota tetap terhitung', $flash);
        $this->assertStringNotContainsString('proses lain', $flash);
        $this->assertStringNotContainsString('Silakan coba lagi', $flash);

        // Slot tidak direfund (tidak terkonfirmasi).
        $this->assertSame(1, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));

        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('tidak terkonfirmasi', $audit->detail);
        $this->assertStringContainsString('hasil mungkin sudah tersimpan', $audit->detail);
        $this->assertStringNotContainsString('tidak menghasilkan analisis baru', $audit->detail);
        $this->assertStringNotContainsString('berasal dari proses lain', $audit->detail);
    }

    public function test_reanalyze_status_berubah_yang_kodenya_hilang_ikut_tidak_terkonfirmasi_tanpa_refund(): void
    {
        $admin = $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->pasangCachePenelanKodeHasil();

        // Cabang HASIL_STATUS_BERUBAH (seharusnya refund + redaksi
        // status berubah) yang kodenya hilang: tidak boleh dibaca
        // gagal pasti, dan slot tidak direfund karena server tidak
        // tahu cabang mana yang sebenarnya terjadi.
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

            return AiAgentService::HASIL_STATUS_BERUBAH;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('warning')
            ->assertSessionMissing('error');

        $this->assertStringContainsString('tidak terkonfirmasi', (string) session('warning'));
        $this->assertSame(1, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));

        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('tidak terkonfirmasi', $audit->detail);
        $this->assertStringContainsString('mungkin tidak berjalan karena status berubah', $audit->detail);
        $this->assertStringNotContainsString('proses lain', $audit->detail);
    }

    // ---------- B-r10: 'ok' sesudah aksi hanya dari hasil yang benar-benar baru ----------

    public function test_analisis_sesudah_aksi_gagal_tidak_ok_dari_ai_analyzed_at_lama(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_AI]);
        // Hasil analisis LAMA sudah ada sebelum dispatch.
        $report->forceFill([
            'ai_version' => 3,
            'ai_analyzed_at' => now()->subDay(),
            'ai_mode' => 'aturan',
        ])->save();

        // Analisis permintaan ini gagal; admin lain memajukan status
        // ke menunggu_admin manual tanpa analisis baru.
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill(['status' => Report::STATUS_ADMIN])->save();

            return AiAgentService::HASIL_GAGAL;
        });

        $sisa = null;
        $ref = new ReflectionMethod(AdminController::class, 'jalankanAnalisisSesudahAksi');
        $ref->setAccessible(true);
        $argumen = [$report->fresh(), 'kembalikan laporan', &$sisa];
        $hasil = $ref->invokeArgs(app(AdminController::class), $argumen);

        $this->assertSame('gagal_tanpa_analisis', $hasil);
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringNotContainsString('— berhasil', $audit->detail);
    }

    public function test_analisis_sesudah_aksi_ok_bila_versi_benar_benar_naik(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_AI]);
        $report->forceFill([
            'ai_version' => 3,
            'ai_analyzed_at' => now()->subDay(),
            'ai_mode' => 'aturan',
        ])->save();

        // Permintaan ini kalah balapan, tetapi pemenangnya menulis
        // hasil BARU (versi naik) — tujuan tercapai, 'ok' sah.
        $this->pasangLayananPalsu(function (Report $r) {
            $r->forceFill([
                'status' => Report::STATUS_ADMIN,
                'ai_version' => 4,
                'ai_analyzed_at' => now(),
            ])->save();

            return AiAgentService::HASIL_GAGAL;
        });

        $sisa = null;
        $ref = new ReflectionMethod(AdminController::class, 'jalankanAnalisisSesudahAksi');
        $ref->setAccessible(true);
        $argumen = [$report->fresh(), 'kembalikan laporan', &$sisa];
        $hasil = $ref->invokeArgs(app(AdminController::class), $argumen);

        $this->assertSame('ok', $hasil);
    }

    // ---------- A-r06/B-r12 + C-r01: ekspor peran + filter per potongan ----------

    public function test_ekspor_filter_eksplisit_diterapkan_ulang_per_potongan(): void
    {
        $this->loginStaf();

        // Status eksplisit: berubah ke status lain yang masih di
        // cakupan default Admin tetap gugur dari filter.
        $tetap = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $keluarStatus = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $respons = $this->post('/admin/laporan/ekspor', [
            'current_password' => self::SANDI,
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $keluarStatus->forceFill(['status' => Report::STATUS_SELESAI])->save();
        $isi = (string) $respons->assertOk()->streamedContent();
        $this->assertStringContainsString($tetap->public_id, $isi);
        $this->assertStringNotContainsString($keluarStatus->public_id, $isi);

        // Kategori eksplisit.
        $tetapKategori = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $keluarKategori = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $respons = $this->post('/admin/laporan/ekspor', [
            'current_password' => self::SANDI,
            'category_id' => $this->category->id,
        ]);
        $keluarKategori->forceFill(['category_id' => $this->otherCategory->id])->save();
        $isi = (string) $respons->assertOk()->streamedContent();
        $this->assertStringContainsString($tetapKategori->public_id, $isi);
        $this->assertStringNotContainsString($keluarKategori->public_id, $isi);

        // Kecamatan eksplisit.
        $tetapKecamatan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $keluarKecamatan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $respons = $this->post('/admin/laporan/ekspor', [
            'current_password' => self::SANDI,
            'district_id' => $this->district->id,
        ]);
        $keluarKecamatan->forceFill([
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
        ])->save();
        $isi = (string) $respons->assertOk()->streamedContent();
        $this->assertStringContainsString($tetapKecamatan->public_id, $isi);
        $this->assertStringNotContainsString($keluarKecamatan->public_id, $isi);

        // Pencarian eksplisit: judul/deskripsi berubah keluar kata kunci.
        $tetapCari = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'KataUnikHunt31 tetap',
            'description' => 'Deskripsi biasa tanpa kata kunci khusus.',
        ]);
        $keluarCari = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'KataUnikHunt31 berubah',
            'description' => 'Deskripsi biasa tanpa kata kunci khusus.',
        ]);
        $respons = $this->post('/admin/laporan/ekspor', [
            'current_password' => self::SANDI,
            'q' => 'KataUnikHunt31',
        ]);
        $keluarCari->forceFill(['title' => 'Judul sudah diganti total'])->save();
        $isi = (string) $respons->assertOk()->streamedContent();
        $this->assertStringContainsString($tetapCari->public_id, $isi);
        $this->assertStringNotContainsString($keluarCari->public_id, $isi);
    }

    public function test_ekspor_peran_dicabut_sebelum_stream_menghentikan_dan_audit_terputus(): void
    {
        $moderator = $this->loginStaf(User::PERAN_MODERATOR);
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        // Admin Utama menurunkan peran di tengah unduhan:
        // laporan.ekspor hilang sebelum potongan pertama terkirim.
        $moderator->forceFill(['peran' => User::PERAN_PETUGAS])->save();

        $levelBuffer = ob_get_level();
        try {
            $respons->streamedContent();
            $this->fail('Stream ekspor seharusnya dihentikan sesudah peran dicabut.');
        } catch (\RuntimeException $e) {
            while (ob_get_level() > $levelBuffer) {
                ob_end_clean();
            }
            $this->assertStringContainsString('akses ekspor', $e->getMessage());
        }

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('GAGAL/terputus sesudah 0 baris', $audit->detail);
        $this->assertStringContainsString('akses ekspor akun sudah tidak berlaku', $audit->detail);
        // Belum ada baris data terkirim: slot kuota kembali (aturan
        // refund Hunt 29/30 tidak berubah).
        $this->assertSame(0, RateLimiter::attempts('ekspor-laporan:'.$moderator->id));
    }

    public function test_ekspor_cakupan_menyempit_admin_ke_moderator_menghentikan_stream(): void
    {
        $admin = $this->loginStaf();
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        // Masih punya laporan.ekspor, tetapi cakupan menyempit di
        // bawah cakupan snapshot Admin.
        $admin->forceFill(['peran' => User::PERAN_MODERATOR])->save();

        $levelBuffer = ob_get_level();
        try {
            $respons->streamedContent();
            $this->fail('Stream ekspor seharusnya dihentikan sesudah cakupan menyempit.');
        } catch (\RuntimeException $e) {
            while (ob_get_level() > $levelBuffer) {
                ob_end_clean();
            }
            $this->assertStringContainsString('menyempit', $e->getMessage());
        }

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('cakupan peran akun menyempit', $audit->detail);
    }

    public function test_ekspor_peran_dicabut_di_tengah_stream_berhenti_di_potongan_berikutnya(): void
    {
        $moderator = $this->loginStaf(User::PERAN_MODERATOR);
        $contoh = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        // 101 baris: peran dicabut sesudah query potongan pertama;
        // Hunt 32 A-r02: cek akses kini per 10 baris di tengah
        // potongan, jadi stream berhenti sesudah 10 baris.
        $baris = $contoh->getAttributes();
        unset($baris['id']);
        for ($i = 0; $i < 100; $i++) {
            $salinan = $baris;
            $salinan['public_id'] = str_pad(dechex($i + 1), 16, '0', STR_PAD_LEFT);
            $salinan['tracking_code'] = 'LC-H31-'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            DB::table('reports')->insert($salinan);
        }

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        // Cabut peran tepat sesudah query potongan pertama selesai.
        $sudahDicabut = false;
        DB::listen(function ($query) use ($moderator, &$sudahDicabut) {
            if ($sudahDicabut) {
                return;
            }
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "reports"') && str_contains($sql, '"reports"."id" in')) {
                $sudahDicabut = true;
                DB::table('users')->where('id', $moderator->id)
                    ->update(['peran' => User::PERAN_PETUGAS]);
            }
        });

        $levelBuffer = ob_get_level();
        try {
            $respons->streamedContent();
            $this->fail('Stream ekspor seharusnya berhenti sesudah pencabutan peran.');
        } catch (\RuntimeException $e) {
            while (ob_get_level() > $levelBuffer) {
                ob_end_clean();
            }
            $this->assertStringContainsString('akses ekspor', $e->getMessage());
        }

        $this->assertTrue($sudahDicabut);
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('GAGAL/terputus sesudah 10 baris', $audit->detail);
        $this->assertStringContainsString('akses ekspor akun sudah tidak berlaku', $audit->detail);
        // Sudah ada baris terkirim: slot tidak direfund.
        $this->assertSame(1, RateLimiter::attempts('ekspor-laporan:'.$moderator->id));
    }

    // ---------- B-r04: retry cetak sesudah laporan terhapus ----------

    public function test_cetak_retry_token_sesudah_laporan_terhapus_sudah_tercatat(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $token = '99999999-8888-4777-8666-555555555555';
        $url = '/admin/laporan/'.$report->id.'/surat-pengantar/cetak';

        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()
            ->assertJson(['ok' => true, 'cetak_ulang' => false, 'sudah_tercatat' => false]);

        // Respons pertama hilang, lalu laporan dihapus admin lain:
        // retry token sama dijawab dari bukti audit, bukan 422/404.
        DB::table('reports')->where('id', $report->id)->delete();

        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => $token])
            ->assertOk()
            ->assertJson(['ok' => true, 'cetak_ulang' => true, 'sudah_tercatat' => true]);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        // Token baru untuk laporan yang sudah terhapus: tetap 422
        // jujur, tidak ada catatan dibuat.
        $this->postJson($url, [
            'konfirmasi_cetak' => 1,
            'token_percobaan_cetak' => '77777777-6666-4555-8444-333333333333',
        ])->assertStatus(422)->assertJson(['ok' => false]);

        // Token rusak sesudah laporan terhapus: tetap 422
        // fail-closed (bukan sudah_tercatat tebakan).
        $this->postJson($url, ['konfirmasi_cetak' => 1, 'token_percobaan_cetak' => 'rusak!'])
            ->assertStatus(422)->assertJson(['ok' => false]);

        $this->assertSame(1, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());
    }

    // ---------- B-r07: batas target audit penolakan ganti email ----------

    public function test_audit_penolakan_ganti_email_dibatasi_target_per_jendela(): void
    {
        $admin = $this->loginStaf();

        // 15 alamat tujuan berbeda dalam satu jendela: maks. 10
        // baris per alamat + 1 baris ringkasan.
        for ($i = 1; $i <= 15; $i++) {
            $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
                $admin->id, 'habis', 600, $admin->email, 'tujuan-'.$i.'@contoh.id',
            ]);
        }

        $audit = AdminAuditLog::where('aksi', 'minta_ganti_email')->get();
        $this->assertSame(11, $audit->count());
        $this->assertSame(1, $audit->filter(
            fn ($baris) => str_contains((string) $baris->detail, 'diringkas dalam baris ini')
        )->count());
        // Alamat ke-11 dst. tidak dicatat satu per satu.
        $this->assertSame(0, $audit->filter(
            fn ($baris) => str_contains((string) $baris->detail, 'tujuan-15@contoh.id')
        )->count());

        // Himpunan dedup satu entri cache + terbatas 10 hash.
        $keadaan = Cache::get('ganti-email-penolakan-audit-himpunan:'.$admin->id.':habis');
        $this->assertIsArray($keadaan);
        $this->assertCount(10, $keadaan['hash']);

        // Pengulangan target lama maupun target baru sesudah batas
        // tidak menambah baris.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $admin->id, 'habis', 600, $admin->email, 'tujuan-1@contoh.id',
        ]);
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $admin->id, 'habis', 600, $admin->email, 'tujuan-baru@contoh.id',
        ]);
        $this->assertSame(11, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());

        // Jenis lain (sibuk) jendelanya sendiri: tetap tercatat.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $admin->id, 'sibuk', 60, $admin->email, 'tujuan-1@contoh.id',
        ]);
        $this->assertSame(12, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());
    }

    // ---------- B-r08: tidak ada hardcode 500 marker peta admin ----------

    public function test_marker_peta_admin_tanpa_hardcode_500(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $awal = strpos($sumber, 'function ambilMarkerAdminTerbatas');
        $this->assertNotFalse($awal);
        $badan = substr($sumber, $awal, strpos($sumber, "\n    }", $awal) - $awal);

        $this->assertStringNotContainsString('500', $badan);
        $this->assertGreaterThanOrEqual(3, substr_count($badan, 'MapController::BATAS_PENANDA_PETA'));
    }
}
