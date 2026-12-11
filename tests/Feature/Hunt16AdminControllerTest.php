<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\Category;
use App\Models\Institution;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Story;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Perbaikan Hunt 16 — bagian AdminController + routes (ZIP #81).
 *
 * Mengunci: gate status ekspor (M1), analisis sesudah edit ke
 * diperiksa_ai (M2), tren tanpa demo (M3), hapus permanen wajib kata
 * sandi + throttle 10/menit (M4), netralisasi CSV (r01), cabut sesi
 * saat email berubah (r05), badge/notifikasi tanpa demo (r11),
 * badge "Lainnya" tanpa saran AI (r14), maks 5 pengumuman aktif
 * (r19), teks sadar-mode + catatan riwayat jujur (M7/C1/M6),
 * label dinas + wajib-pilih saran AI di detail (r13/r38).
 */
class Hunt16AdminControllerTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        $this->seedLookupData();

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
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
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    /** Buat laporan lalu atur created_at-nya ke waktu tertentu. */
    private function laporanPada(string $waktu, array $overrides = []): Report
    {
        $report = $this->createReport($overrides);
        $report->forceFill([
            'created_at' => Carbon::parse($waktu),
            'updated_at' => Carbon::parse($waktu),
        ])->save();

        return $report->fresh();
    }

    // ------------------------------------------------------------------
    // H16-M1 — gate status ekspor
    // ------------------------------------------------------------------

    public function test_m1_ekspor_default_mengecualikan_laporan_belum_disetujui(): void
    {
        $this->loginAdmin();

        $baru = $this->createReport(['status' => 'baru_masuk']);
        $diperiksa = $this->createReport(['status' => 'diperiksa_ai']);
        $menunggu = $this->createReport(['status' => 'menunggu_admin']);
        $teruskan = $this->createReport(['status' => 'diteruskan']);

        $rows = $this->parseCsv($this->post(route('admin.reports.export'), ['current_password' => 'admin123'])->assertOk()->streamedContent());

        // Header + SATU baris (yang diteruskan) — dan header saran
        // sudah sadar-mode (H16-M7).
        $this->assertSame('Saran Kategori (Analisis)', $rows[0][10]);
        $this->assertCount(2, $rows, 'Ekspor default hanya memuat laporan yang sudah disetujui/diteruskan.');
        $this->assertSame($teruskan->public_id, $rows[1][0]);
        $this->assertNotContains($baru->public_id, array_column($rows, 0));
        $this->assertNotContains($diperiksa->public_id, array_column($rows, 0));
        $this->assertNotContains($menunggu->public_id, array_column($rows, 0));
    }

    public function test_m1_ekspor_filter_status_eksplisit_dihormati(): void
    {
        $this->loginAdmin();

        $baru = $this->createReport(['status' => 'baru_masuk']);
        $this->createReport(['status' => 'diteruskan']);

        $rows = $this->parseCsv(
            $this->post(route('admin.reports.export'), ['current_password' => 'admin123', 'status' => 'baru_masuk'])->assertOk()->streamedContent()
        );

        $this->assertCount(2, $rows, 'Filter status eksplisit tetap mengembalikan laporan berstatus itu.');
        $this->assertSame($baru->public_id, $rows[1][0]);
    }

    // ------------------------------------------------------------------
    // H16-M2 — edit ke diperiksa_ai menjalankan analisis
    // ------------------------------------------------------------------

    public function test_m2_edit_ke_diperiksa_ai_menjalankan_analisis(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'baru_masuk']);

        $this->put(route('admin.reports.update', $report), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => 'diperiksa_ai',
            'urgency' => 'sedang',
        ])->assertRedirect(route('admin.dashboard'));

        $segar = $report->fresh();
        // Analisis Mode Aturan (tanpa kunci Gemini di tes) selesai:
        // status maju ke menunggu_admin + jejak analisis terisi.
        $this->assertSame('menunggu_admin', $segar->status);
        $this->assertNotNull($segar->ai_analyzed_at);
        $this->assertSame('aturan', $segar->ai_mode);
        $this->assertGreaterThanOrEqual(1, (int) $segar->ai_version);
    }

    public function test_m2_edit_tanpa_pindah_status_tidak_menganalisis_ulang(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'diperiksa_ai']);
        $report->forceFill([
            'ai_version' => 3,
            'ai_analyzed_at' => now()->subHour(),
            'ai_mode' => 'aturan',
        ])->save();

        $this->put(route('admin.reports.update', $report), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => 'diperiksa_ai',
            'urgency' => 'sedang',
            'kronologi' => 'Kronologi diubah admin.',
        ])->assertRedirect(route('admin.dashboard'));

        $segar = $report->fresh();
        $this->assertSame('diperiksa_ai', $segar->status);
        $this->assertSame(3, (int) $segar->ai_version, 'Edit narasi tidak boleh menganalisis ulang.');
        $this->assertSame('Kronologi diubah admin.', $segar->kronologi);
    }

    // H17-M1 arah (a): edit baru_masuk → menunggu_admin DITOLAK —
    // laporan baru wajib lewat diperiksa_ai (analisis) dulu. Tes
    // lama ("tidak menganalisis") meng-assert celah yang kini
    // ditutup arah (a).
    public function test_m2_edit_ke_menunggu_admin_tidak_menganalisis(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'baru_masuk']);

        $this->put(route('admin.reports.update', $report), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => 'menunggu_admin',
            'urgency' => 'sedang',
        ])->assertSessionHasErrors('status');

        $segar = $report->fresh();
        $this->assertSame('baru_masuk', $segar->status);
        $this->assertNull($segar->ai_analyzed_at, 'Laporan yang ditolak maju ke menunggu_admin tidak dianalisis.');
    }

    // ------------------------------------------------------------------
    // H16-M3 — tren tanpa demo
    // ------------------------------------------------------------------

    public function test_m3_tren_mengecualikan_demo(): void
    {
        // Selasa 8 Des 2026 — minggu berjalan 7–13 Des 2026.
        $this->travelTo(Carbon::create(2026, 12, 8, 10, 0, 0));

        $this->laporanPada('2026-12-08 09:00:00', ['category_id' => $this->category->id]);
        $this->laporanPada('2026-12-08 09:30:00', ['category_id' => $this->category->id, 'is_demo' => true]);

        $this->loginAdmin();

        $tren = $this->get(route('admin.dashboard'))->assertOk()->viewData('tren');

        $this->assertSame(1, $tren['total'], 'Hanya laporan nyata yang dihitung tren.');
        $this->assertSame(1, $tren['mingguan'][11]['jumlah']);
        $this->assertSame(1, count($tren['perKategori']));
    }

    // ------------------------------------------------------------------
    // H16-M4 — hapus permanen wajib kata sandi + throttle 10/menit
    // ------------------------------------------------------------------

    public function test_m4_hapus_laporan_tanpa_kata_sandi_ditolak(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'menunggu_admin']);

        // Hunt 30 C-r12: penolakan tampil sebagai flash saja,
        // tanpa error bag current_password.
        $this->delete(route('admin.reports.destroy', $report))
            ->assertSessionDoesntHaveErrors('current_password')
            ->assertSessionHas('error', 'Kata sandi wajib diisi untuk menghapus laporan permanen.');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
        $this->assertDatabaseMissing('admin_audit_logs', ['aksi' => 'hapus_laporan']);
    }

    public function test_m4_hapus_laporan_kata_sandi_salah_ditolak(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->delete(route('admin.reports.destroy', $report), [
            'current_password' => 'salah-salah',
        ])->assertSessionDoesntHaveErrors('current_password')
            ->assertSessionHas('error', 'Kata sandi salah — laporan tidak dihapus.');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
    }

    public function test_m4_hapus_laporan_kata_sandi_benar_berhasil(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->delete(route('admin.reports.destroy', $report), [
            'current_password' => 'admin123',
        ])->assertRedirect(route('admin.reports.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('reports', ['id' => $report->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'hapus_laporan']);
    }

    public function test_m4_hapus_cerita_wajib_kata_sandi(): void
    {
        $this->loginAdmin();

        $story = Story::create([
            'title' => 'Cerita Hapus Tes',
            'body' => str_repeat('Isi cerita yang cukup panjang untuk lolos validasi minimal. ', 3),
        ]);

        $this->delete(route('admin.stories.destroy', $story))
            ->assertSessionHasErrors('current_password');
        $this->assertNotNull(Story::find($story->id));

        $this->delete(route('admin.stories.destroy', $story), [
            'current_password' => 'admin123',
        ])->assertRedirect(route('admin.stories.index'));

        $this->assertNull(Story::find($story->id));
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'hapus_cerita']);
    }

    public function test_m4_throttle_hapus_maks_10_per_menit(): void
    {
        $this->loginAdmin();

        $reports = [];
        for ($i = 0; $i < 11; $i++) {
            $reports[] = $this->createReport(['status' => 'menunggu_admin']);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->delete(route('admin.reports.destroy', $reports[$i]), [
                'current_password' => 'admin123',
            ])->assertRedirect(route('admin.reports.index'));
        }

        // Hapus ke-11 dalam menit yang sama: throttle 10,1 menolak.
        $this->delete(route('admin.reports.destroy', $reports[10]), [
            'current_password' => 'admin123',
        ])->assertStatus(429);
        $this->assertDatabaseHas('reports', ['id' => $reports[10]->id]);
    }

    public function test_m4_form_detail_memuat_field_kata_sandi_hapus(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertSee('name="current_password"', false)
            ->assertSee('hapus_current_password', false);
    }

    // ------------------------------------------------------------------
    // H16-r01 — netralisasi formula CSV diperlebar
    // ------------------------------------------------------------------

    public function test_r01_amankan_sel_csv_menetralisasi_starter_baru_dan_whitespace_unicode(): void
    {
        $method = new \ReflectionMethod(AdminController::class, 'amankanSelCsv');
        $method->setAccessible(true);
        $controller = app(AdminController::class);

        $netral = fn (string $nilai): string => $method->invoke($controller, $nilai);

        // Starter baru OWASP + whitespace pelebar trim.
        $this->assertSame("'|cmd", $netral('|cmd'));
        $this->assertSame("'%cmd", $netral('%cmd'));
        $this->assertSame("'=2+2", $netral("\u{00A0}=2+2"), 'NBSP di depan tidak boleh lolos.');
        $this->assertSame("'=2+2", $netral("\u{2003}=2+2"), 'Spasi em di depan tidak boleh lolos.');
        $this->assertSame("'=cmd", $netral("\x0B=cmd"), 'Vertical tab di depan tidak boleh lolos.');
        $this->assertSame("'+cmd", $netral("\x0C+cmd"), 'Form feed di depan tidak boleh lolos.');
        // Perilaku lama tetap.
        $this->assertSame("'=cmd", $netral('  =cmd'));
        $this->assertSame('Jalan rusak parah', $netral('Jalan rusak parah'));
        $this->assertSame('', $netral(''));
    }

    public function test_r01_ekspor_menetralisasi_deskripsi_diawali_nbsp_dan_rumus(): void
    {
        $this->loginAdmin();

        $report = $this->createReport([
            'status' => 'diteruskan',
            'description' => "\u{00A0}=2+2+cmd",
        ]);

        $rows = $this->parseCsv($this->post(route('admin.reports.export'), ['current_password' => 'admin123'])->assertOk()->streamedContent());

        $this->assertCount(2, $rows);
        $this->assertSame("'=2+2+cmd", $rows[1][6]);
    }

    // ------------------------------------------------------------------
    // H16-r05 — ubah email mencabut sesi admin lain
    // ------------------------------------------------------------------

    /**
     * Kunci guard di payload sesi, seperti yang ditulis framework:
     * 'login_{guard}_{sha1(SessionGuard::class)}'.
     */
    private function kunciLogin(string $guard): string
    {
        return 'login_'.$guard.'_'.sha1(SessionGuard::class);
    }

    /** Enkode atribut sesi PERSIS seperti produksi (JSON → encrypt → base64). */
    private function enkodePayload(array $atribut): string
    {
        return base64_encode(app('encrypter')->encrypt(json_encode($atribut)));
    }

    /** Sesi guard admin milik $adminId di "perangkat lain". */
    private function sisipkanSesiAdmin(string $id, int $adminId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'perangkat-lain',
            'payload' => $this->enkodePayload([
                '_token' => Str::random(40),
                $this->kunciLogin('admin') => $adminId,
                'sesi_admin' => true,
            ]),
            'last_activity' => now()->timestamp,
        ]);
    }

    public function test_r05_ubah_email_mencabut_sesi_admin_lain_dan_sesi_sendiri_tetap_hidup(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Driver sesi database seperti produksi — tanpa ini tidak
        // ada baris sessions yang bisa diperiksa.
        config(['session.driver' => 'database']);

        $admin = User::where('email', 'admin@lampungcare.local')->first();

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'admin123',
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]))->assertRedirect(route('admin.dashboard'));

        // Sesi admin lain di perangkat lain (masih hidup sebelum
        // ganti email).
        $this->sisipkanSesiAdmin('sesi-perangkat-lain-r05', $admin->id);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-perangkat-lain-r05']);

        // S-2 (Hunt 17): POST /pengaturan/email hanya MEMINTA ganti
        // email — email BELUM berubah dan sesi lain BELUM dicabut;
        // pencabutan pindah ke langkah konfirmasi (tautan diklik).
        Mail::fake();

        $this->post(route('admin.settings.email'), [
            'current_password' => 'admin123',
            'email' => 'admin-baru@lampungcare.local',
        ])->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('admin@lampungcare.local', $admin->fresh()->email);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-perangkat-lain-r05']);

        // Klik tautan konfirmasi (bertanda tangan, 60 menit) yang
        // dikirim ke alamat baru — BARU di sini email berubah dan
        // sesi admin lain dicabut.
        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => 'admin@lampungcare.local', 'email_baru' => 'admin-baru@lampungcare.local']
        );

        $this->get($tautan)->assertRedirect(route('admin.settings'))
            ->assertSessionHas('success');

        $this->assertSame('admin-baru@lampungcare.local', $admin->fresh()->email);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-perangkat-lain-r05']);

        // Sesi perangkat ini tetap hidup (admin_login_at disegarkan
        // sesudah pencabutan — pola updatePassword/H12-M6).
        $this->get(route('admin.dashboard'))->assertOk();
    }

    // ------------------------------------------------------------------
    // H16-r11 — badge/notifikasi tanpa demo
    // ------------------------------------------------------------------

    public function test_r11_badge_dan_notifikasi_mengecualikan_demo(): void
    {
        $this->loginAdmin();

        $this->createReport(['status' => 'baru_masuk', 'is_demo' => true]);
        $this->createReport(['status' => 'baru_masuk', 'is_demo' => true]);
        $nyata = $this->createReport(['status' => 'baru_masuk']);

        $this->assertSame(1, $this->get(route('admin.dashboard'))->assertOk()->viewData('badgeBaru'));

        $notifikasi = $this->getJson(route('admin.notifikasi-baru'))->assertOk()->json();
        $this->assertSame(1, $notifikasi['antrean']);
        $this->assertCount(1, $notifikasi['terbaru']);
        $this->assertSame($nyata->public_id, $notifikasi['terbaru'][0]['public_id']);

        $this->assertSame(1, $this->get(route('admin.reports.today'))->assertOk()->viewData('badgeBaru'));
    }

    // ------------------------------------------------------------------
    // H16-r14 — badge "Lainnya" tanpa saran AI
    // ------------------------------------------------------------------

    public function test_r14_badge_lainnya_mengecualikan_saran_ai_berinstansi(): void
    {
        $this->loginAdmin();

        $lainnya = Category::where('slug', 'lainnya')->firstOrFail();
        $kesehatan = Category::where('slug', 'kesehatan')->firstOrFail();
        $this->assertNotNull($kesehatan->institution, 'Prasyarat tes: Kesehatan punya instansi.');
        $this->assertNull($lainnya->institution, 'Prasyarat tes: Lainnya tanpa instansi.');

        // Saran AI menunjuk Kesehatan (ada Dinkes) — bisa diteruskan
        // otomatis, jadi TIDAK menunggu pilihan manual.
        $denganSaran = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $lainnya->id]);
        $denganSaran->forceFill(['ai_category_id' => $kesehatan->id])->save();

        // Tanpa saran AI — benar-benar menunggu pilihan manual.
        $this->createReport(['status' => 'menunggu_admin', 'category_id' => $lainnya->id]);

        $this->assertSame(1, $this->get(route('admin.dashboard'))->assertOk()->viewData('badgeLainnya'));
    }

    // ------------------------------------------------------------------
    // H16-r19 — maks 5 pengumuman aktif
    // ------------------------------------------------------------------

    public function test_r19_pengumuman_aktif_ke_6_ditolak(): void
    {
        $this->loginAdmin();

        for ($i = 1; $i <= 5; $i++) {
            Pengumuman::create([
                'title' => 'Pengumuman Aktif '.$i,
                'body' => 'Isi pengumuman aktif.',
                'is_active' => true,
            ]);
        }

        // Buat aktif ke-6 → ditolak dengan pesan jelas.
        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Pengumuman Keenam',
            'body' => 'Isi pengumuman keenam.',
            'is_active' => '1',
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('pengumuman', ['title' => 'Pengumuman Keenam']);

        // Aktivasi yang tidak aktif ke-6 → ditolak juga.
        $keenam = Pengumuman::create([
            'title' => 'Pengumuman Draf',
            'body' => 'Isi pengumuman draf.',
            'is_active' => false,
        ]);
        $this->post(route('admin.pengumuman.activate', $keenam))
            ->assertSessionHas('error');
        $this->assertFalse((bool) $keenam->fresh()->is_active);

        // Buat TIDAK aktif tetap boleh (tidak menambah hitungan).
        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Pengumuman Draf Baru',
            'body' => 'Isi pengumuman draf baru.',
            'is_active' => '0',
        ])->assertRedirect(route('admin.pengumuman.index'));
        $this->assertDatabaseHas('pengumuman', ['title' => 'Pengumuman Draf Baru', 'is_active' => false]);
    }

    // ------------------------------------------------------------------
    // H16-M7/C1/M6 — teks sadar-mode + catatan riwayat jujur
    // ------------------------------------------------------------------

    public function test_m7_reanalyze_sukses_sadar_mode_dan_catatan_setujui_selesai_jujur(): void
    {
        $this->loginAdmin();

        $report = $this->createReport(['status' => 'baru_masuk']);

        // Setujui baru_masuk → diperiksa_ai (+ analisis) — catatan
        // riwayat sadar-mode, bukan klaim "AI".
        $this->post(route('admin.reports.approve', $report), ['dari_status' => 'baru_masuk'])
            ->assertSessionHas('success');
        $this->assertSame('menunggu_admin', $report->fresh()->status);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'note' => 'Disetujui admin (diteruskan ke pemeriksaan awal)', // H20-r21 generik publik
        ]);

        // Setujui menunggu_admin → diteruskan — catatan C1 jujur
        // ("siap diteruskan", bukan pengiriman nyata).
        $this->post(route('admin.reports.approve', $report), ['dari_status' => 'menunggu_admin'])
            ->assertSessionHas('success');
        $this->assertSame('diteruskan', $report->fresh()->status);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'note' => 'Disetujui admin, siap diteruskan ke pihak terkait',
        ]);

        // Tandai selesai — catatan M6 jujur (klik admin).
        $this->post(route('admin.reports.complete', $report))
            ->assertSessionHas('success');
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'note' => 'Ditandai selesai oleh Admin Utama',
        ]);

        // Reanalyze laporan lain yang masih baru_masuk, tanpa kunci
        // Gemini → sukses Mode Aturan.
        $lain = $this->createReport(['status' => 'baru_masuk']);
        $this->post(route('admin.reports.reanalyze', $lain))
            ->assertSessionHas('success', 'Analisis (Mode Aturan) berhasil dijalankan ulang untuk laporan '.$lain->tracking_code.'.');
    }

    public function test_m7_konfirmasi_analisis_ulang_tidak_mengklaim_ai_bila_belum_pernah_dianalisis(): void
    {
        $this->loginAdmin();

        // ai_mode null + tanpa kunci Gemini di tes → "Mode Aturan",
        // bukan "AI".
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->assertNull($report->ai_mode);

        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertSee('Jalankan ulang analisis (Mode Aturan)', false)
            ->assertDontSee('Jalankan ulang analisis AI', false);
    }

    // ------------------------------------------------------------------
    // H16-r13/r38 — detail: saran AI + label dinas
    // ------------------------------------------------------------------

    public function test_r13_detail_tidak_mewajibkan_pilih_dinas_bila_saran_ai_tersedia(): void
    {
        $this->loginAdmin();

        $lainnya = Category::where('slug', 'lainnya')->firstOrFail();
        $kesehatan = Category::where('slug', 'kesehatan')->firstOrFail();

        $report = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $lainnya->id]);
        $report->forceFill(['ai_category_id' => $kesehatan->id])->save();

        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertSee('Saran otomatis:', false) // H20-r10: saran sebagai info, default kosong
            ->assertDontSee('wajib dipilih secara manual', false);
    }

    public function test_r13_detail_tetap_mewajibkan_pilih_dinas_tanpa_saran_ai(): void
    {
        $this->loginAdmin();

        $lainnya = Category::where('slug', 'lainnya')->firstOrFail();

        $report = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $lainnya->id]);

        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertSee('wajib dipilih secara manual', false);
    }

    public function test_r38_label_dinas_dinamis_sesuai_dinas_otomatis(): void
    {
        $this->loginAdmin();

        $lainnya = Category::where('slug', 'lainnya')->firstOrFail();

        // Tanpa dinas otomatis: label polos "Dinas Tujuan".
        $tanpaOtomatis = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $lainnya->id]);
        $this->get(route('admin.reports.show', $tanpaOtomatis))->assertOk()
            ->assertSee('Dinas Tujuan</label>', false)
            ->assertDontSee('Terisi Otomatis dari Bidang', false);

        // Dengan dinas otomatis (Infrastruktur → Dinas PUPR):
        // label lengkap tetap tampil.
        $denganOtomatis = $this->createReport(['status' => 'menunggu_admin', 'category_id' => $this->category->id]);
        $this->get(route('admin.reports.show', $denganOtomatis))->assertOk()
            ->assertSee('Dinas Tujuan — Terisi Otomatis dari Bidang', false);
    }

    // ------------------------------------------------------------------
    // H16-r30 — flag petaTerbatas diteruskan ke view
    // ------------------------------------------------------------------

    public function test_r30_peta_tidak_terbatas_bila_di_bawah_500(): void
    {
        $this->loginAdmin();

        $this->createReport(['status' => 'baru_masuk']);

        $this->assertFalse($this->get(route('admin.dashboard'))->assertOk()->viewData('petaTerbatas'));
        $this->assertFalse($this->get(route('admin.map.index'))->assertOk()->viewData('petaTerbatas'));
    }
}
