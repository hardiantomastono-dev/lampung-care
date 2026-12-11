<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\AdminAuditLog;
use App\Models\Category;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 12 — area AKSI STATUS ADMIN + RACE.
 *
 * Bagian sekuensial menguji perbaikan H12-M1/M3/M4/M11/M18/r05/r20/
 * r23/r27/r28/r36; bagian akhir menguji race DUA PROSES (H12-M12,
 * pola Zip35B1SqliteRaceTest + tests/Support/concurrent_worker.php)
 * untuk approveReport, completeReport, klik-ganda hide/unhide, dan
 * terbit cerita.
 *
 * CATATAN: uji paralel butuh PHP CLI (PHP_BINARY) + proc_open.
 * Bila tidak tersedia, keduanya di-skip — JANGAN dianggap lolos.
 */
class Hunt12AdminRaceTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        Storage::fake('public');
        // Cache statis Setting tidak ikut ter-reset RefreshDatabase —
        // kosongkan supaya flag r17 satu tes tidak bocor ke tes lain.
        Setting::flushCache();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        // H12-M6 (agen lain): EnsureAdmin menolak sesi admin tanpa
        // stempel login (admin_login_at) bila password_changed_at
        // terisi — login via form menulis stempel itu, actingAs tidak.
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function kategori(string $slug): Category
    {
        return Category::where('slug', $slug)->firstOrFail();
    }

    /** Laporan "Lainnya" (tanpa dinas otomatis) yang AI-nya menyarankan Kesehatan. */
    private function laporanLainnyaSaranKesehatan(): Report
    {
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $this->kategori('lainnya')->id,
        ]);
        $this->assertNull($report->category->institution);
        $this->assertNull($report->institution_id);

        $report->tulisKolomInternal([
            'ai_category_id' => $this->kategori('kesehatan')->id,
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now(),
        ]);

        return $report->fresh();
    }

    // ------------------------------------------------------------------
    // H12-M1 — guard dari_status (sekuensial, via HTTP)
    // ------------------------------------------------------------------

    public function test_m1_setujui_dari_status_basi_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Laporan '.$report->tracking_code.' sudah berubah — muat ulang halaman dan coba lagi.');

        $this->assertSame(Report::STATUS_BARU, $report->fresh()->status);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'setujui_laporan')->count());
    }

    public function test_m1_setujui_dari_status_tidak_dikenal_ditolak_validasi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => 'tidak_dikenal',
        ])->assertSessionHasErrors('dari_status');

        $this->assertSame(Report::STATUS_BARU, $report->fresh()->status);
    }

    public function test_m1_setujui_tanpa_dari_status_ditolak_validasi(): void
    {
        // H18-r02: pengecualian "pemanggil lama" DICABUT —
        // dari_status WAJIB. Tanpa status pembanding, dua POST
        // bersamaan bisa memajukan dua tahap sekaligus (guard
        // idempotensi tidak punya yang dibandingkan). Kedua form
        // Setujui di UI selalu mengirim dari_status, jadi penolakan
        // ini hanya kena request hasil rakitan.
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->post(route('admin.reports.approve', ['report' => $report->id]))
            ->assertSessionHasErrors('dari_status');

        $this->assertSame(Report::STATUS_BARU, $report->fresh()->status);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'setujui_laporan')->count());
    }

    // ------------------------------------------------------------------
    // H12-M3 — approve BARU → AI + returnReport memicu analisis
    // ------------------------------------------------------------------

    public function test_m3_setujui_dari_diperiksa_ai_tidak_mengulang_analisis(): void
    {
        // Hanya transisi BARU → AI yang memicu analisis; AI → ADMIN
        // tidak memanggil analyze() lagi (ai_analyzed_at tetap).
        $report = $this->createReport(['status' => Report::STATUS_AI]);
        $report->tulisKolomInternal([
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now()->subHour(),
        ]);
        $lama = $report->fresh()->ai_analyzed_at;
        $this->loginAdmin();

        $this->post(route('admin.reports.approve', ['report' => $report->id]), [
            'dari_status' => Report::STATUS_AI,
        ])->assertRedirect()
            ->assertSessionHas('success');

        $segar = $report->fresh();
        $this->assertSame(Report::STATUS_ADMIN, $segar->status);
        $this->assertTrue($segar->ai_analyzed_at->equalTo($lama));
    }

    // ------------------------------------------------------------------
    // H12-M4 — baris kiriman batas per IP (batas 19/20, ZIP #71:
    // jendela geser 24 jam — sebelumnya counter agregat harian)
    // ------------------------------------------------------------------

    private function hashIpLapor(): string
    {
        return hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));
    }

    private function hitunganKuotaIp(): int
    {
        return (int) DB::table('laporan_ip')
            ->where('ip_hash', $this->hashIpLapor())
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    public function test_m4_batas_ip_dua_puluh_ditegakkan_dari_tabel_kiriman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 19 sudah terpakai: kiriman ke-20 lolos (19 baris + 1),
        // kiriman ke-21 ditolak 429 dan hitungan tetap 20.
        for ($i = 0; $i < 19; $i++) {
            DB::table('laporan_ip')->insert([
                'ip_hash' => $this->hashIpLapor(),
                'created_at' => now(),
            ]);
        }

        $this->post('/lapor', $this->validPayload(['reporter_wa' => '081211111111']))
            ->assertStatus(302);
        $this->assertSame(20, $this->hitunganKuotaIp());

        $this->post('/lapor', $this->validPayload(['reporter_wa' => '081222222222']))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');
        $this->assertSame(20, $this->hitunganKuotaIp());
    }

    // ------------------------------------------------------------------
    // H12-M11 — catat() menelan kegagalan tulis audit
    // ------------------------------------------------------------------

    public function test_m11_catat_gagal_tidak_melempar(): void
    {
        // admin_id tak ada → pelanggaran FK; catat() harus
        // mengembalikan null (dan Log::critical), bukan melempar.
        $this->assertNull(AdminAuditLog::catat(999999, 'uji_gagal'));
        $this->assertSame(0, AdminAuditLog::where('aksi', 'uji_gagal')->count());
    }

    // ------------------------------------------------------------------
    // H12-r05 — fallback institusi: updateReport == approveReport
    // ------------------------------------------------------------------

    public function test_r05_update_dan_setujui_sama_sama_memakai_saran_ai(): void
    {
        $dinkes = $this->kategori('kesehatan')->institution;
        $this->assertNotNull($dinkes);

        // Jalur edit: teruskan tanpa dinas manual — lolos karena
        // saran AI (Kesehatan) mengisi dinas tujuan.
        $viaEdit = $this->laporanLainnyaSaranKesehatan();
        $this->loginAdmin();
        $this->put(route('admin.reports.update', ['report' => $viaEdit->id]), [
            'versi_laporan' => AdminController::versiLaporan($viaEdit->fresh()),
            'status' => Report::STATUS_TERUSKAN,
            'urgency' => 'sedang',
        ])->assertRedirect();
        $this->assertSame(Report::STATUS_TERUSKAN, $viaEdit->fresh()->status);
        // H20-r10: saran tidak dibekukan di kedua jalur.
        $this->assertNull($viaEdit->fresh()->institution_id);
        $this->assertSame($dinkes->id, $viaEdit->fresh()->dinasEfektif()?->id);

        // Jalur tombol Setujui: hasil yang sama.
        $viaSetujui = $this->laporanLainnyaSaranKesehatan();
        $this->post(route('admin.reports.approve', ['report' => $viaSetujui->id]), [
            'dari_status' => Report::STATUS_ADMIN,
        ])->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(Report::STATUS_TERUSKAN, $viaSetujui->fresh()->status);
        $this->assertNull($viaSetujui->fresh()->institution_id);
        $this->assertSame($dinkes->id, $viaSetujui->fresh()->dinasEfektif()?->id);
    }

    // ------------------------------------------------------------------
    // H12-r23 — laporan final tidak boleh diubah narasi/urgensi
    // ------------------------------------------------------------------

    public function test_r23_ubah_narasi_laporan_final_ditolak(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'kronologi' => 'Kronologi awal yang sudah final.',
        ]);
        $this->loginAdmin();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
            'kronologi' => 'Kronologi diubah admin sesudah final.',
        ])->assertSessionHasErrors('status');

        $this->assertSame('Kronologi awal yang sudah final.', $report->fresh()->kronologi);
    }

    public function test_r23_ubah_urgensi_laporan_ditolak_juga_ditolak(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TOLAK]);
        $this->loginAdmin();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_TOLAK,
            'urgency' => 'tinggi',
            'note' => 'Alasan penolakan yang cukup panjang.',
        ])->assertSessionHasErrors('status');

        $this->assertSame(Report::STATUS_TOLAK, $report->fresh()->status);
    }

    public function test_r23_submit_ulang_tanpa_perubahan_pada_laporan_final_boleh(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
        ]);
        $this->loginAdmin();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
        ])->assertRedirect();

        $this->assertSame(Report::STATUS_SELESAI, $report->fresh()->status);
    }

    // ------------------------------------------------------------------
    // H12-r27 — update tanpa perubahan: tanpa audit, tanpa riwayat
    // ------------------------------------------------------------------

    public function test_r27_update_tanpa_perubahan_tidak_menulis_audit_atau_riwayat(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_BARU,
            'urgency' => 'sedang',
        ])->assertRedirect();

        $this->assertSame(0, AdminAuditLog::where('aksi', 'ubah_laporan')->count());
        $this->assertSame(1, ReportStatusHistory::where('report_id', $report->id)->count());
    }

    public function test_r27_update_dengan_perubahan_tetap_menulis_audit(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginAdmin();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_BARU,
            'urgency' => 'tinggi',
        ])->assertRedirect();

        $this->assertSame(1, AdminAuditLog::where('aksi', 'ubah_laporan')->count());
        $this->assertSame('tinggi', $report->fresh()->urgency);
    }

    // ------------------------------------------------------------------
    // H12-r36 — double-submit ganti kata sandi / email: satu audit
    // ------------------------------------------------------------------

    public function test_r36_dua_submit_ganti_kata_sandi_hanya_satu_audit(): void
    {
        $this->loginAdmin();

        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertRedirect()->assertSessionHas('success');

        // Submit kedua dengan kata sandi lama: H13-M10 (refresh
        // guard user sebelum logoutOtherDevices) membuat guard
        // memegang hash BARU sesudah submit pertama — validasi
        // current_password kini memakai hash segar (sama seperti
        // produksi: request kedua memuat user segar dari DB), jadi
        // submit kedua ditolak validasi "Kata sandi lama salah"
        // dan TIDAK menulis audit kedua. Sebelum M10, guard
        // memegang user basi di memori sehingga validasi lolos
        // dan guard idempotensi r36 yang bekerja — itu artefak tes,
        // bukan perilaku produksi.
        $this->withSession(['admin_login_at' => now()->timestamp]);
        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertRedirect()->assertSessionHasErrors('current_password');

        $this->assertSame(1, AdminAuditLog::where('aksi', 'ganti_kata_sandi')->count());
        $this->assertTrue(Hash::check('BaruKuat123!x', User::where('email', 'admin@lampungcare.local')->first()->password));
    }

    public function test_r36_dua_submit_ganti_email_hanya_satu_audit(): void
    {
        $this->loginAdmin();

        $this->post(route('admin.settings.email'), [
            'current_password' => 'admin123',
            'email' => 'admin.baru@lampungcare.local',
        ])->assertRedirect()->assertSessionHas('success');

        // S-2 (Hunt 17): guard idempotensi pindah ke langkah konfirmasi —
        // dua klik tautan yang sama hanya menerapkan ganti email sekali.
        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin.baru@lampungcare.local']
        );

        // Klik pertama: email berubah, tepat satu audit 'ganti_email'.
        $this->get($tautan)->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ganti_email')->count());
        $this->assertSame('admin.baru@lampungcare.local', User::where('email', 'admin.baru@lampungcare.local')->first()->email);

        // Klik kedua (tautan sama): no-op — email lama sudah tidak cocok,
        // tidak ada audit kedua, email tetap.
        $this->get($tautan)->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ganti_email')->count());
        $this->assertSame('admin.baru@lampungcare.local', User::where('email', 'admin.baru@lampungcare.local')->first()->email);
    }

    // ------------------------------------------------------------------
    // H12-r17 — wajib-ganti kata sandi admin
    // ------------------------------------------------------------------

    public function test_r17_flag_wajib_ganti_kata_sandi_mengarahkan_ke_pengaturan(): void
    {
        // H20-r03: flag per-user (flag global dipensiunkan).
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->must_change_password = true;
        $admin->save();
        $this->loginAdmin();

        // Halaman admin lain dialihkan ke Pengaturan.
        $this->get(route('admin.reports.index'))
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error', 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');

        // Halaman Pengaturan sendiri boleh dibuka.
        $this->get(route('admin.settings'))->assertOk();

        // Ganti kata sandi berhasil membersihkan flag.
        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertFalse((bool) $admin->fresh()->must_change_password);

        // Sesudah flag bersih, dasbor boleh dibuka lagi.
        $this->get(route('admin.reports.index'))->assertOk();
    }

    public function test_r17_ganti_ke_kata_sandi_yang_sama_tidak_membersihkan_flag(): void
    {
        // No-op idempotensi r36: "ganti" ke kata sandi yang sama
        // dengan yang lama bukan ganti — flag wajib-ganti tetap menyala.
        // Kata sandi awal dibuat kuat dulu supaya lolos
        // Password::defaults() (kata sandi setUp 'admin123' tidak).
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('KuatAwal123!x')]);

        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->must_change_password = true;
        $admin->save();
        $this->loginAdmin();

        $this->post(route('admin.settings.password'), [
            'current_password' => 'KuatAwal123!x',
            'password' => 'KuatAwal123!x',
            'password_confirmation' => 'KuatAwal123!x',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertTrue((bool) $admin->fresh()->must_change_password);
    }

    // ------------------------------------------------------------------
    // Tindak lanjut H12-M6 — sesi pengganti kata sandi tetap hidup
    // ------------------------------------------------------------------

    public function test_m6_sesi_pengganti_kata_sandi_tetap_hidup(): void
    {
        // Simulasi sesi NYATA (kunci login_admin_* + stempel login):
        // stempel 2 detik lalu, penanda ganti kata sandi 1 jam lalu —
        // POST lolos EnsureAdmin (stempel lebih baru dari penanda),
        // tapi tanpa penyegaran stempel di updatePassword, GET berikut
        // DITOLAK (penanda baru lebih muda dari stempel lama).
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->forceFill(['password_changed_at' => now()->subHour()])->save();

        $this->actingAs($admin, 'admin');
        $this->withSession([
            'login_admin_x' => $admin->id,
            'admin_login_at' => now()->subSeconds(2)->timestamp,
        ]);

        $this->post(route('admin.settings.password'), [
            'current_password' => 'admin123',
            'password' => 'BaruKuat123!x',
            'password_confirmation' => 'BaruKuat123!x',
        ])->assertRedirect()->assertSessionHas('success');

        // Sesi pengganti tetap hidup tanpa login ulang.
        $this->get(route('admin.reports.index'))->assertOk();
    }

    // ------------------------------------------------------------------
    // H12-r20 — urutan daftar admin deterministik (tiebreaker id)
    // ------------------------------------------------------------------

    public function test_r20_daftar_admin_terbaru_dulu_dengan_tiebreaker_id(): void
    {
        $a = $this->createReport(['status' => Report::STATUS_BARU, 'title' => 'Laporan urutan A']);
        $b = $this->createReport(['status' => Report::STATUS_BARU, 'title' => 'Laporan urutan B']);
        $c = $this->createReport(['status' => Report::STATUS_BARU, 'title' => 'Laporan urutan C']);
        $this->loginAdmin();

        $html = $this->get(route('admin.reports.index'))->assertOk()->getContent();

        $posA = strpos($html, $a->tracking_code);
        $posB = strpos($html, $b->tracking_code);
        $posC = strpos($html, $c->tracking_code);
        $this->assertNotFalse($posA);
        $this->assertNotFalse($posB);
        $this->assertNotFalse($posC);
        // Ketiganya dibuat dalam detik yang sama — tanpa tiebreaker
        // id, urutan C/B/A antar-refresh tidak dijamin.
        $this->assertLessThan($posB, $posC, 'C (id terbesar) harus di atas B');
        $this->assertLessThan($posA, $posB, 'B harus di atas A');
    }

    // ------------------------------------------------------------------
    // H12-M12 — uji race dua-proses (butuh PHP CLI + proc_open)
    // ------------------------------------------------------------------

    public function test_m12_setujui_paralel_dua_proses_hanya_satu_berhasil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('h12-setujui');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-admin']);
            $reportId = (int) $setup['REPORT_BARU_ID'];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-approve', '--report-id='.$reportId],
                ['--mode=run-approve', '--report-id='.$reportId],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['basi', 'ok'], $hasil,
                'Dua setujui paralel (dari_status sama) harus menghasilkan tepat satu ok + satu basi, dapat: '.json_encode($hasil));

            $status = $this->jalankanWorker($db, ['--mode=status-report', '--report-id='.$reportId]);
            $this->assertSame('menunggu_admin', $status['STATUS']);
            $audit = $this->jalankanWorker($db, ['--mode=count-audit', '--aksi=setujui_laporan']);
            $this->assertSame('1', $audit['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    public function test_m12_selesai_paralel_dua_proses_hanya_satu_berhasil(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('h12-selesai');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-admin']);
            $reportId = (int) $setup['REPORT_TERUSKAN_ID'];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-complete', '--report-id='.$reportId],
                ['--mode=run-complete', '--report-id='.$reportId],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ditolak', 'ok'], $hasil,
                'Dua tandai-selesai paralel harus menghasilkan tepat satu ok + satu ditolak, dapat: '.json_encode($hasil));

            $status = $this->jalankanWorker($db, ['--mode=status-report', '--report-id='.$reportId]);
            $this->assertSame('selesai', $status['STATUS']);
            $audit = $this->jalankanWorker($db, ['--mode=count-audit', '--aksi=selesai_laporan']);
            $this->assertSame('1', $audit['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    public function test_m12_sembunyikan_paralel_dua_proses_hanya_satu_audit(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('h12-sembunyi');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-admin']);
            $reportId = (int) $setup['REPORT_SELESAI_ID'];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-hide', '--report-id='.$reportId],
                ['--mode=run-hide', '--report-id='.$reportId],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ok', 'sudah'], $hasil,
                'Dua sembunyikan paralel harus menghasilkan tepat satu ok + satu sudah, dapat: '.json_encode($hasil));

            $hidden = $this->jalankanWorker($db, ['--mode=hidden-report', '--report-id='.$reportId]);
            $this->assertSame('1', $hidden['HIDDEN']);
            $audit = $this->jalankanWorker($db, ['--mode=count-audit', '--aksi=sembunyikan_laporan']);
            $this->assertSame('1', $audit['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    public function test_m12_tampilkan_paralel_dua_proses_hanya_satu_audit(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('h12-tampil');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-admin']);
            $reportId = (int) $setup['REPORT_TERSEMBUNYI_ID'];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-unhide', '--report-id='.$reportId],
                ['--mode=run-unhide', '--report-id='.$reportId],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ok', 'sudah'], $hasil,
                'Dua tampilkan-lagi paralel harus menghasilkan tepat satu ok + satu sudah, dapat: '.json_encode($hasil));

            $hidden = $this->jalankanWorker($db, ['--mode=hidden-report', '--report-id='.$reportId]);
            $this->assertSame('0', $hidden['HIDDEN']);
            $audit = $this->jalankanWorker($db, ['--mode=count-audit', '--aksi=tampilkan_laporan']);
            $this->assertSame('1', $audit['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    public function test_m12_terbit_cerita_paralel_dua_proses_hanya_satu_audit(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->butuhProsesParalel();

        $db = $this->dbSementara('h12-terbit');

        try {
            $setup = $this->jalankanWorker($db, ['--mode=setup-admin']);
            $storyId = (int) $setup['STORY_ID'];

            [$hasil1, $hasil2] = $this->duaWorkerParalel($db,
                ['--mode=run-publish-story', '--story-id='.$storyId],
                ['--mode=run-publish-story', '--story-id='.$storyId],
            );

            $hasil = [$hasil1['RESULT'], $hasil2['RESULT']];
            sort($hasil);
            $this->assertSame(['ok', 'sudah'], $hasil,
                'Dua terbitkan-cerita paralel harus menghasilkan tepat satu ok + satu sudah, dapat: '.json_encode($hasil));

            $terbit = $this->jalankanWorker($db, ['--mode=story-published', '--story-id='.$storyId]);
            $this->assertSame('1', $terbit['PUBLISHED']);
            $audit = $this->jalankanWorker($db, ['--mode=count-audit', '--aksi=terbit_cerita']);
            $this->assertSame('1', $audit['COUNT']);
        } finally {
            $this->bersihkanDb($db);
        }
    }

    // ------------------------------------------------------------------
    // Pembantu proses worker (pola Zip35B1SqliteRaceTest)
    // ------------------------------------------------------------------

    private function butuhProsesParalel(): void
    {
        if ($this->phpBiner() === '' || ! function_exists('proc_open')) {
            $this->markTestSkipped('Uji konkurensi butuh PHP CLI + proc_open.');
        }
    }

    private function phpBiner(): string
    {
        $dariEnv = getenv('LC_TEST_PHP');

        if (is_string($dariEnv) && $dariEnv !== '') {
            return $dariEnv;
        }

        return PHP_BINARY ?: 'php';
    }

    private function jalurWorker(): string
    {
        return dirname(__DIR__).'/Support/concurrent_worker.php';
    }

    /** File sqlite sementara (harus SUDAH ADA sebelum konektor membukanya). */
    private function dbSementara(string $nama): string
    {
        $db = sys_get_temp_dir().'/lc-h12-'.$nama.'-'.uniqid().'.sqlite';
        touch($db);

        return $db;
    }

    private function bersihkanDb(string $db): void
    {
        foreach ([$db, $db.'-wal', $db.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Env subprocess: sama seperti phpunit.xml, tapi DB menunjuk file test. */
    private function envWorker(string $db): array
    {
        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'BCRYPT_ROUNDS' => '4',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $db,
            'DB_URL' => '',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];
    }

    private function prosesWorker(string $db, array $args, int $timeout = 120): Process
    {
        return new Process(
            array_merge([$this->phpBiner(), $this->jalurWorker()], $args),
            null,
            $this->envWorker($db),
            null,
            $timeout,
        );
    }

    /** Jalankan satu worker sampai selesai; kembalikan baris KEY=VALUE. */
    private function jalankanWorker(string $db, array $args, int $timeout = 120): array
    {
        $proses = $this->prosesWorker($db, $args, $timeout);
        $proses->run();

        $this->assertTrue($proses->isSuccessful(),
            'Worker gagal ('.implode(' ', $args).'): '.$proses->getOutput().$proses->getErrorOutput());

        return $this->parseOutput($proses->getOutput());
    }

    /** Jalankan dua worker PARALEL; kembalikan hasil masing-masing. */
    private function duaWorkerParalel(string $db, array $args1, array $args2): array
    {
        $proses1 = $this->prosesWorker($db, $args1, 60);
        $proses2 = $this->prosesWorker($db, $args2, 60);
        $proses1->start();
        $proses2->start();
        $proses1->wait();
        $proses2->wait();

        foreach ([$proses1, $proses2] as $i => $proses) {
            $this->assertTrue($proses->isSuccessful(),
                'Worker paralel '.($i + 1).' gagal: '.$proses->getOutput().$proses->getErrorOutput());
        }

        return [$this->parseOutput($proses1->getOutput()), $this->parseOutput($proses2->getOutput())];
    }

    /** "KUNCI=nilai" per baris -> array asosiatif. */
    private function parseOutput(string $output): array
    {
        $hasil = [];

        foreach (explode("\n", trim($output)) as $baris) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', $baris, $m)) {
                $hasil[$m[1]] = $m[2];
            }
        }

        return $hasil;
    }
}
