<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\ReportStatusHistory;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * OWASP #10 + #14 + #11 (ZIP #34, Kelompok D): aksi laporan masuk
 * jejak audit, riwayat status mencatat admin pelaku + IP, halaman
 * riwayat audit bisa dibuka + difilter, prune audit log, dan default
 * konfigurasi logging (daily + warning).
 *
 * Route halaman audit belum ada di routes/web.php (koordinator yang
 * menambahkannya) — tes halaman mendaftarkan route yang sama persis
 * di dalam tes, supaya controller + view teruji tanpa menyentuh
 * routes/web.php.
 */
class AdminAuditLogTest extends TestCase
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
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    /** Route halaman audit — SAMA PERSIS dengan baris yang diminta ke koordinator. */
    private function daftarkanRouteAudit(): void
    {
        Route::middleware(['auth:admin', 'admin'])->prefix('admin')->name('admin.')->group(function () {
            Route::get('/audit-log', [\App\Http\Controllers\AdminController::class, 'auditLog'])->name('audit-log');
        });

        // Route yang didaftarkan di tengah tes tidak masuk daftar nama
        // sebelum refresh (lihat RouteCollection::refreshNameLookups)
        // — tanpa ini route('admin.audit-log') di view gagal.
        app('router')->getRoutes()->refreshNameLookups();
    }

    public function test_setujui_mencatat_audit_log_dan_riwayat_dengan_admin_dan_ip(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'baru_masuk']);

        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'baru_masuk'])->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'setujui_laporan',
        ]);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'diperiksa_ai',
            'admin_id' => $admin->id,
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_tolak_mencatat_audit_log_dan_riwayat_dengan_admin_dan_ip(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'baru_masuk']);

        $this->post('/admin/laporan/'.$report->id.'/tolak', [
            'alasan' => 'Laporan ini di luar kewenangan dinas terkait.',
        ])->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'tolak_laporan',
        ]);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'ditolak',
            'admin_id' => $admin->id,
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_selesai_mencatat_audit_log_dan_riwayat_dengan_admin_dan_ip(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'diteruskan']);

        $this->post('/admin/laporan/'.$report->id.'/selesai')->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'selesai_laporan',
        ]);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'selesai',
            'admin_id' => $admin->id,
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_kembalikan_mencatat_audit_log_dan_riwayat_dengan_admin_dan_ip(): void
    {
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'menunggu_admin']);

        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'kembalikan_laporan',
        ]);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'diperiksa_ai',
            'admin_id' => $admin->id,
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_ubah_laporan_mencatat_audit_log_dan_riwayat_dengan_admin_dan_ip(): void
    {
        $admin = $this->loginAdmin();
        // H17-M1 arah (a): edit baru_masuk → menunggu_admin kini
        // DITOLAK (laporan baru wajib lewat diperiksa_ai dulu), jadi
        // uji audit log edit memakai laporan yang sudah dianalisis
        // (diperiksa_ai → menunggu_admin, transisi normal).
        $report = $this->createReport(['status' => 'diperiksa_ai']);

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'menunggu_admin',
            'urgency' => 'sedang',
            // H20-r09: token versi laporan wajib.
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect();

        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'aksi' => 'ubah_laporan',
        ]);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $report->id,
            'status' => 'menunggu_admin',
            'admin_id' => $admin->id,
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_riwayat_sistem_tanpa_admin_tetap_null(): void
    {
        // Entri "Laporan diterima" dari createReport() dibuat sistem
        // (tanpa admin) — admin_id dan ip_address tetap null.
        $report = $this->createReport();

        $history = ReportStatusHistory::where('report_id', $report->id)
            ->where('status', 'baru_masuk')->firstOrFail();

        $this->assertNull($history->admin_id);
        $this->assertNull($history->ip_address);
    }

    public function test_halaman_audit_log_menampilkan_entri_dan_butuh_login(): void
    {
        $this->daftarkanRouteAudit();
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'baru_masuk']);
        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'baru_masuk'])->assertRedirect();

        // ZIP #59: badge entri memakai label manusia ("Setujui
        // Laporan"), bukan kunci mentah. Kunci mentah hanya boleh
        // ada di atribut value <option> filter — bukan sebagai teks
        // yang terlihat di antara tag.
        $this->get('/admin/audit-log')
            ->assertOk()
            ->assertSee('Setujui Laporan')
            ->assertDontSee('>setujui_laporan<')
            ->assertSee($report->tracking_code)
            ->assertSee($admin->name);
    }

    public function test_halaman_audit_log_tamu_dialihkan_ke_login(): void
    {
        $this->daftarkanRouteAudit();

        $this->get('/admin/audit-log')->assertRedirect('/admin/login');
    }

    public function test_halaman_audit_log_filter_aksi(): void
    {
        $this->daftarkanRouteAudit();
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'menunggu_admin']);
        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect();
        $this->post('/admin/laporan/'.$report->id.'/setujui', ['dari_status' => 'menunggu_admin'])->assertRedirect();

        // Dropdown filter tetap mencantumkan SEMUA aksi sebagai opsi
        // (nilai option = kunci mentah, teksnya label manusia ZIP
        // #59) — jadi 'kembalikan_laporan' wajar muncul di atribut
        // value; yang diuji: daftarnya hanya berisi 1 kartu
        // (kembalikan) dan teks yang terlihat adalah labelnya.
        $response = $this->get('/admin/audit-log?aksi=kembalikan_laporan')
            ->assertOk()
            ->assertSee('Kembalikan Laporan')
            ->assertDontSee('>kembalikan_laporan<')
            ->assertSee('value="kembalikan_laporan"', false);

        $this->assertSame(1, substr_count($response->getContent(), 'lc-report-card'));
    }

    /**
     * ZIP #65: filter audit memakai dropdown KUSTOM .lc-dd (seperti
     * filter dasbor), bukan <select> native — daftar pilihan tampil
     * senada dengan situs. Nilai tetap terkirim lewat hidden input
     * bernama sama, dan form ini MANUAL (tanpa data-autosubmit):
     * memilih opsi tidak langsung mengirim, pengiriman tetap lewat
     * tombol Terapkan Filter.
     */
    public function test_filter_audit_memakai_dropdown_kustom_dan_tombol_terapkan(): void
    {
        $this->daftarkanRouteAudit();
        $admin = $this->loginAdmin();
        $report = $this->createReport(['status' => 'menunggu_admin']);
        $this->post('/admin/laporan/'.$report->id.'/kembalikan')->assertRedirect();

        $response = $this->get('/admin/audit-log')->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-lc-dd', $html);
        $this->assertStringNotContainsString('<select name="aksi"', $html);
        $this->assertStringNotContainsString('<select name="admin_id"', $html);
        $this->assertStringContainsString('<input type="hidden" name="aksi"', $html);
        $this->assertStringContainsString('<input type="hidden" name="admin_id"', $html);
        $this->assertStringContainsString('type="date" name="tanggal"', $html);
        $this->assertStringContainsString('Terapkan Filter', $html);
        // Form manual: tidak ada data-autosubmit di halaman ini.
        $this->assertStringNotContainsString('data-autosubmit', $html);
    }

    /**
     * ZIP #59: semua kunci aksi yang dipakai kode punya label
     * manusia, dan kunci yang belum dikenal diubah jadi kata-kata
     * berhuruf kapital — kunci mentah tidak pernah tampil di layar.
     */
    public function test_label_aksi_memetakan_semua_kunci_dan_fallback_tanpa_kunci_mentah(): void
    {
        $this->assertSame([
            'masuk_admin' => 'Masuk Admin',
            'masuk_demo' => 'Masuk Demo Juri',
            'lockout_login_admin' => 'Lockout Login Admin',
            'kode_masuk_admin_hangus' => 'Tebakan Kode ke Email Admin',
            'keluar_admin' => 'Keluar Admin',
            'bersihkan_riwayat_audit' => 'Bersihkan Riwayat Audit',
            'ganti_email' => 'Ganti Email',
            'ganti_kata_sandi' => 'Ganti Kata Sandi',
            'ubah_nama_admin' => 'Ubah Nama Admin',
            'ubah_foto_profil_admin' => 'Ubah Foto Profil Admin',
            'setujui_laporan' => 'Setujui Laporan',
            'tolak_laporan' => 'Tolak Laporan',
            'selesai_laporan' => 'Selesaikan Laporan',
            'kembalikan_laporan' => 'Kembalikan Laporan',
            'sembunyikan_laporan' => 'Sembunyikan Laporan',
            'tampilkan_laporan' => 'Tampilkan Laporan',
            'ubah_laporan' => 'Ubah Laporan',
            'ganti_foto_laporan' => 'Ganti Foto Laporan',
            'ubah_warna_aksen' => 'Ubah Warna Aksen',
            'ubah_glass_frost' => 'Ubah Glass Frost',
            'ubah_peringatan_pola' => 'Ubah Peringatan Pola',
            'buat_cerita' => 'Buat Cerita',
            'ubah_cerita' => 'Ubah Cerita',
            'hapus_cerita' => 'Hapus Cerita',
            'terbit_cerita' => 'Terbitkan Cerita',
            'tarik_cerita' => 'Tarik Cerita',
            'hapus_laporan' => 'Hapus Laporan',
            'buat_pengumuman' => 'Buat Pengumuman',
            'ubah_pengumuman' => 'Ubah Pengumuman',
            'aktifkan_pengumuman' => 'Aktifkan Pengumuman',
            'nonaktifkan_pengumuman' => 'Nonaktifkan Pengumuman',
            'hapus_pengumuman' => 'Hapus Pengumuman',
            'buat_admin' => 'Buat Admin',
            'hapus_admin' => 'Hapus Admin',
            'ubah_peran_admin' => 'Ubah Peran Admin',
            'koreksi_email_admin' => 'Koreksi Email Admin',
            'konfirmasi_sandi_gagal_beruntun' => 'Konfirmasi Kata Sandi Gagal Beruntun',
            // H20-M1/M2
            'buka_surat_pengantar' => 'Buka Surat Pengantar',
            // Hunt 27 C-r11: label jujur tombol ditekan sebelum dialog.
            'cetak_surat_pengantar' => 'Cetak Surat Pengantar Tercatat',
            'minta_ganti_email' => 'Minta Ganti Email',
            'ekspor_laporan' => 'Ekspor Laporan (CSV)',
            'analisis_ulang_laporan' => 'Analisis Ulang Laporan',
            // ZIP #122: keputusan tanda laporan mirip.
            'abaikan_laporan_mirip' => 'Abaikan Laporan Mirip',
            'gabungkan_laporan_mirip' => 'Gabungkan Laporan Mirip',
        ], AdminAuditLog::LABEL_AKSI);

        foreach (AdminAuditLog::LABEL_AKSI as $kunci => $label) {
            $this->assertSame($label, AdminAuditLog::labelAksi($kunci));
        }

        // Kunci baru yang belum dipetakan: fallback kapitalisasi,
        // bukan kunci mentah.
        $this->assertSame('Aksi Baru Lain', AdminAuditLog::labelAksi('aksi_baru_lain'));
    }

    public function test_prune_audit_log_menghapus_entri_lebih_tua_dari_90_hari(): void
    {
        $admin = $this->loginAdmin();

        $lama = AdminAuditLog::catat($admin->id, 'ubah_laporan', 'entri lama');
        $lama->forceFill(['created_at' => now()->subDays(100)])->save();

        $baru = AdminAuditLog::catat($admin->id, 'ubah_laporan', 'entri baru');

        $this->artisan('audit-log:prune')
            ->expectsOutputToContain('Berhasil menghapus 1 entri audit')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('admin_audit_logs', ['id' => $lama->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['id' => $baru->id]);
    }

    public function test_prune_audit_log_menolak_days_kurang_dari_satu(): void
    {
        $this->artisan('audit-log:prune', ['--days' => 0])->assertExitCode(1);
    }

    /**
     * Default konfigurasi logging (OWASP #11): kanal bawaan 'daily'
     * dengan level 'warning' dan retensi 14 hari — dibaca langsung
     * dari file config dengan env LOG_* dikosongkan, karena .env
     * workspace masih berisi nilai lama (stack/debug) dan nilai itu
     * sengaja TIDAK diubah di sini (tugas pekerja E + .env produksi).
     */
    public function test_default_config_logging_adalah_daily_dengan_level_warning(): void
    {
        $keys = ['LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'LOG_SLACK_WEBHOOK_URL', 'LOG_SLACK_LEVEL', 'LOG_DAILY_DAYS'];
        $saved = [];

        foreach ($keys as $key) {
            $saved[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }

        try {
            $config = require base_path('config/logging.php');

            $this->assertSame('daily', $config['default']);
            $this->assertSame(['daily'], $config['channels']['stack']['channels']);
            $this->assertSame('warning', $config['channels']['daily']['level']);
            $this->assertSame(14, $config['channels']['daily']['max_files']);
            // Tanpa LOG_SLACK_WEBHOOK_URL di .env, channel slack tidak
            // punya URL — tidak ada URL contoh/palsu yang dikarang.
            $this->assertNull($config['channels']['slack']['url']);
            $this->assertSame('critical', $config['channels']['slack']['level']);
        } finally {
            foreach ($keys as $key) {
                if ($saved[$key]['getenv'] !== false) {
                    putenv($key.'='.$saved[$key]['getenv']);
                }
                if ($saved[$key]['env'] !== null) {
                    $_ENV[$key] = $saved[$key]['env'];
                }
                if ($saved[$key]['server'] !== null) {
                    $_SERVER[$key] = $saved[$key]['server'];
                }
            }
        }
    }
}
