<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Institution;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\ReportSupport;
use App\Models\Story;
use App\Models\User;
use App\Services\SupportService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Perbaikan Hunt 19 yang bisa langsung dikerjakan (ZIP #91):
 * M1, M3, M6, M8 + r01–r05, r08 (dicatat), r09–r12, r14–r16.
 * Item keputusan user (M2, M4, M5, M7, M9, r06, r07, r13)
 * TIDAK termasuk ZIP ini.
 */
class Hunt19FixesTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI_ADMIN = 'admin123';

    private const SANDI_BARU = 'AdminBaru#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make(self::SANDI_ADMIN)]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function buatAdminBiasa(string $email = 'biasa@lampungcare.local', string $nama = 'Admin Biasa'): User
    {
        $admin = new User([
            'name' => $nama,
            'email' => $email,
            'password' => Hash::make(self::SANDI_BARU),
        ]);
        $admin->role = 'admin';
        // H20-r01: peran null kini fail-closed (Pengamat); admin
        // biasa yang dimaksud tes ini berperan Admin eksplisit.
        $admin->peran = User::PERAN_ADMIN;
        $admin->is_super_admin = false;
        $admin->email_verified_at = now();
        $admin->save();

        return $admin;
    }

    private function loginSebagai(User $user): void
    {
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // H19-M1 -------------------------------------------------------

    public function test_m1_buat_admin_wajib_kata_sandi_admin_utama(): void
    {
        $this->loginSebagai($this->adminUtama());

        $payload = [
            'name' => 'Budi Santoso',
            'email' => 'budi@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
        ];

        // Tanpa konfirmasi: ditolak, akun tidak dibuat.
        $this->post(route('admin.admins.store'), $payload)
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'budi@contoh.id']);

        // Kata sandi konfirmasi salah: ditolak.
        $this->post(route('admin.admins.store'), $payload + ['current_password' => 'salah-total'])
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'budi@contoh.id']);
    }

    public function test_m1_hapus_admin_wajib_kata_sandi_dan_lockout(): void
    {
        $biasa = $this->buatAdminBiasa();
        $this->loginSebagai($this->adminUtama());

        $this->delete(route('admin.admins.destroy', ['user' => $biasa->id]))
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['id' => $biasa->id]);

        // 5x salah beruntun mengunci: percobaan ke-6 dengan kata
        // sandi BENAR pun ditolak lockout + tercatat di audit.
        for ($i = 0; $i < 5; $i++) {
            $this->delete(route('admin.admins.destroy', ['user' => $biasa->id]), [
                'current_password' => 'salah-'.$i,
            ])->assertSessionHasErrors('current_password');
        }

        $this->delete(route('admin.admins.destroy', ['user' => $biasa->id]), [
            'current_password' => self::SANDI_ADMIN,
        ])->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('users', ['id' => $biasa->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'konfirmasi_sandi_gagal_beruntun']);
    }

    // H19-M3 -------------------------------------------------------

    public function test_m3_hapus_admin_tidak_menganonimkan_audit_dan_riwayat(): void
    {
        $biasa = $this->buatAdminBiasa('pelaku@lampungcare.local', 'Pelaku Uji');
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        AdminAuditLog::catat($biasa->id, 'setujui_laporan', $report->tracking_code);
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_ADMIN,
            'note' => 'Disetujui admin',
            'admin_id' => $biasa->id,
        ]);
        // Baris lama tanpa snapshot (insert langsung) — harus
        // di-backfill destroyAdmin sebelum akun hilang.
        DB::table('admin_audit_logs')->insert([
            'admin_id' => $biasa->id,
            'aksi' => 'tolak_laporan',
            'detail' => 'baris lama',
            'created_at' => now(),
        ]);

        $this->loginSebagai($this->adminUtama());
        $this->delete(route('admin.admins.destroy', ['user' => $biasa->id]), [
            'current_password' => self::SANDI_ADMIN,
        ])->assertSessionHas('success');
        $this->assertDatabaseMissing('users', ['id' => $biasa->id]);

        $audit = AdminAuditLog::where('aksi', 'setujui_laporan')->first();
        $this->assertNull($audit->admin_id);
        $this->assertSame('Pelaku Uji', $audit->admin_name);
        $this->assertSame('pelaku@lampungcare.local', $audit->admin_email);
        $this->assertSame('Pelaku Uji', $audit->namaPelaku());

        $lama = AdminAuditLog::where('detail', 'baris lama')->first();
        $this->assertSame('Pelaku Uji', $lama->admin_name);

        $riwayat = ReportStatusHistory::where('note', 'Disetujui admin')->first();
        $this->assertNull($riwayat->admin_id);
        $this->assertSame('Pelaku Uji', $riwayat->namaPelaku());

        // Halaman audit menampilkan nama snapshot, bukan anonim.
        $this->get(route('admin.audit-log'))
            ->assertOk()
            ->assertSee('Pelaku Uji')
            ->assertSee('pelaku@lampungcare.local');
    }

    // H19-M6 -------------------------------------------------------

    public function test_m6_dinas_efektif_manual_menang_atas_saran_ai_di_semua_tempat(): void
    {
        Institution::create(['category_id' => $this->category->id, 'name' => 'Dinas Saran AI']);
        $manual = Institution::create(['category_id' => $this->otherCategory->id, 'name' => 'Dinas Manual']);
        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'institution_id' => $manual->id,
        ]);
        $report->forceFill(['ai_category_id' => $this->category->id])->save();

        $this->assertSame('Dinas Manual', $report->fresh()->dinasEfektif()?->name);

        $this->loginSebagai($this->adminUtama());

        // Kotak detail + preselect dropdown: dinas manual terpilih.
        $html = $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Dinas Manual', $html);
        $this->assertMatchesRegularExpression(
            '/<option value="'.$manual->id.'"[^>]*selected[^>]*>Dinas Manual<\/option>/',
            $html
        );

        // CSV memakai dinas yang sama (bukan saran AI).
        $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $csv = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI_ADMIN])->assertOk()->streamedContent();
        $this->assertStringContainsString('Dinas Manual', $csv);
        $this->assertStringNotContainsString('Dinas Saran AI', $csv);
    }

    public function test_m6_dinas_efektif_jatuh_ke_saran_ai_lalu_kategori(): void
    {
        $dinasKategori = Institution::create(['category_id' => $this->category->id, 'name' => 'Dinas Kategori']);
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Tanpa manual + tanpa saran AI: instansi kategori.
        $this->assertSame('Dinas Kategori', $report->fresh()->dinasEfektif()?->name);

        // Saran AI (kategori lain berinstansi) menang atas kategori.
        Institution::create(['category_id' => $this->otherCategory->id, 'name' => 'Dinas Saran']);
        $report->forceFill(['ai_category_id' => $this->otherCategory->id])->save();
        $this->assertSame('Dinas Saran', $report->fresh()->dinasEfektif()?->name);
        $this->assertNotNull($dinasKategori);
    }

    // H19-M8 + r14 + r15 teks --------------------------------------

    public function test_m8_r14_r15_teks_tersembunyi_csv_dan_hapus_jujur(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TOLAK]);
        $report->forceFill(['is_hidden' => true])->save();
        $this->loginSebagai($this->adminUtama());

        $this->get(route('admin.reports.index', ['hidden' => 1]))
            ->assertOk()
            ->assertSee('tampilan publik tidak berubah')
            ->assertSee('jejak audit tetap tersimpan')
            ->assertSee('tanpa DATA DEMO')
            ->assertDontSee('tetap tampil penuh di halaman publik')
            ->assertDontSee('hilang dari mana-mana');

        $this->get(route('admin.reports.show', ['report' => $report->id]))
            ->assertOk()
            ->assertSee('tampilan publik tidak berubah');
    }

    // H19-r02 ------------------------------------------------------

    public function test_r02_hapus_pengumuman_wajib_kata_sandi(): void
    {
        $pengumuman = Pengumuman::create([
            'title' => 'Pengumuman Uji',
            'body' => 'Isi pengumuman uji.',
            'is_active' => true,
        ]);
        $this->loginSebagai($this->adminUtama());

        $this->delete(route('admin.pengumuman.destroy', $pengumuman))
            ->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('pengumuman', ['id' => $pengumuman->id]);

        $this->delete(route('admin.pengumuman.destroy', $pengumuman), [
            'current_password' => 'salah-total',
        ])->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('pengumuman', ['id' => $pengumuman->id]);
    }

    // H19-r03 ------------------------------------------------------

    public function test_r03_hapus_laporan_lockout_per_akun_dan_audit_kegagalan(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $this->loginSebagai($this->adminUtama());

        for ($i = 0; $i < 5; $i++) {
            $this->delete(route('admin.reports.destroy', ['report' => $report->id]), [
                'current_password' => 'salah-'.$i,
            ])->assertSessionHas('error');
        }

        // Ke-6 dengan kata sandi benar: tetap terkunci.
        $this->delete(route('admin.reports.destroy', ['report' => $report->id]), [
            'current_password' => self::SANDI_ADMIN,
        ])->assertSessionHas('error', 'Terlalu banyak percobaan konfirmasi kata sandi yang gagal, termasuk kemungkinan dari form konfirmasi lain pada akun ini. Coba lagi setelah ±15 menit.');

        $this->assertDatabaseHas('reports', ['id' => $report->id]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'konfirmasi_sandi_gagal_beruntun',
        ]);
    }

    // H19-r04 ------------------------------------------------------

    public function test_r04_nama_admin_baru_mengikuti_regex_update_name(): void
    {
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.admins.store'), [
            'name' => 'Budi123 <script>',
            'email' => 'budi@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => self::SANDI_ADMIN,
        ])->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users', ['email' => 'budi@contoh.id']);
    }

    // H19-r05 ------------------------------------------------------

    /** Nilai env asli sebelum tes seeder mengubahnya. */
    private ?array $envAsliSeeder = null;

    private function setEnvSeeder(string $email): void
    {
        if ($this->envAsliSeeder === null) {
            $this->envAsliSeeder = [
                'ADMIN_EMAIL' => [$_ENV['ADMIN_EMAIL'] ?? null, $_SERVER['ADMIN_EMAIL'] ?? null, getenv('ADMIN_EMAIL')],
                'ADMIN_PASSWORD' => [$_ENV['ADMIN_PASSWORD'] ?? null, $_SERVER['ADMIN_PASSWORD'] ?? null, getenv('ADMIN_PASSWORD')],
            ];
        }

        $_ENV['ADMIN_EMAIL'] = $email;
        $_SERVER['ADMIN_EMAIL'] = $email;
        putenv('ADMIN_EMAIL='.$email);
        $_ENV['ADMIN_PASSWORD'] = 'Kuat-Sekali-99!';
        $_SERVER['ADMIN_PASSWORD'] = 'Kuat-Sekali-99!';
        putenv('ADMIN_PASSWORD=Kuat-Sekali-99!');
    }

    protected function tearDown(): void
    {
        // Pulihkan env asli persis (ADMIN_PASSWORD dari perintah
        // phpunit dipakai tes lain dalam proses yang sama).
        foreach ($this->envAsliSeeder ?? [] as $kunci => [$env, $server, $getenv]) {
            if ($env === null) {
                unset($_ENV[$kunci]);
            } else {
                $_ENV[$kunci] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$kunci]);
            } else {
                $_SERVER[$kunci] = $server;
            }
            if ($getenv === false) {
                putenv($kunci);
            } else {
                putenv($kunci.'='.$getenv);
            }
        }

        parent::tearDown();
    }

    public function test_r05_seeder_tidak_menaikkan_warga_cocok_email(): void
    {
        $warga = User::factory()->create(['email' => 'warga@contoh.id']);
        $this->setEnvSeeder('Warga@Contoh.id');

        try {
            $this->seed(AdminSeeder::class);
            $this->fail('Seeder harus gagal fail-closed untuk warga cocok-email.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('akun warga', $e->getMessage());
        }

        $this->assertFalse($warga->fresh()->isAdmin());
        $this->assertFalse((bool) $warga->fresh()->is_super_admin);
    }

    public function test_r05_seeder_tidak_menciptakan_admin_utama_kedua_dan_email_kapital_dinormalisasi(): void
    {
        $biasa = $this->buatAdminBiasa('biasa@contoh.id');

        // ADMIN_EMAIL menunjuk admin biasa: tidak boleh jadi utama kedua.
        $this->setEnvSeeder('biasa@contoh.id');
        $this->seed(AdminSeeder::class);
        $this->assertFalse((bool) $biasa->fresh()->is_super_admin);
        $this->assertSame(1, User::where('is_super_admin', true)->count());

        // Kapitalisasi berbeda menemukan akun utama yang sama,
        // bukan membuat akun baru / utama kedua.
        $this->setEnvSeeder('Admin@LampungCare.local');
        $this->seed(AdminSeeder::class);
        $this->assertSame(1, User::where('is_super_admin', true)->count());
        $this->assertSame(2, User::where('role', 'admin')->count());
    }

    // H19-r09 ------------------------------------------------------

    public function test_r09_dukungan_membaca_ulang_status_di_dalam_transaksi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        // Simulasikan lomba: status berubah jadi ditolak SESUDAH
        // cek awal SupportController, sebelum transaksi dukungan
        // (alreadySupported dipanggil di antara keduanya).
        $service = new class extends SupportService
        {
            public ?Report $laporan = null;

            public function alreadySupported(Report $report, Request $request, ?int $userId = null): bool
            {
                $this->laporan?->forceFill(['status' => Report::STATUS_TOLAK])->save();

                return false;
            }
        };
        $service->laporan = $report;
        $this->app->instance(SupportService::class, $service);

        $this->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan ini sudah tidak dapat didukung lagi.');
        $this->assertSame(0, ReportSupport::where('report_id', $report->id)->count());
    }

    // H19-r10 ------------------------------------------------------

    public function test_r10_catatan_tanpa_perubahan_tidak_dibuang_diam_diam(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU]);
        $this->loginSebagai($this->adminUtama());
        $riwayatSebelum = ReportStatusHistory::where('report_id', $report->id)->count();

        $this->put(route('admin.reports.update', ['report' => $report->id]), [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
            'status' => Report::STATUS_BARU,
            'urgency' => 'sedang',
            'note' => 'Catatan penting admin.',
        ])->assertSessionHas('error', 'Tidak ada perubahan pada laporan '.$report->tracking_code.' — catatan tidak disimpan. Catatan hanya tercatat bila disertai perubahan status/isi laporan.');

        $this->assertSame($riwayatSebelum, ReportStatusHistory::where('report_id', $report->id)->count());
        $this->assertSame(0, AdminAuditLog::where('aksi', 'ubah_laporan')->count());
    }

    // H19-r11 ------------------------------------------------------

    public function test_r11_edit_cerita_basi_tidak_menimpa_edit_admin_lain(): void
    {
        $story = Story::create([
            'title' => 'Cerita Awal',
            'body' => str_repeat('Isi cerita awal yang cukup panjang. ', 3),
            'published_at' => now(),
        ]);
        $tokenBasi = AdminController::versiCerita($story);

        // Admin lain menyimpan duluan.
        $story->update(['title' => 'Cerita Hasil Admin Lain']);

        $this->loginSebagai($this->adminUtama());
        $this->put(route('admin.stories.update', ['story' => $story->id]), [
            'title' => 'Cerita Timpaan Basi',
            'body' => str_repeat('Isi cerita timpaan yang cukup panjang. ', 3),
            'published' => '1',
            'versi_cerita' => $tokenBasi,
        ])->assertSessionHas('error');

        $this->assertSame('Cerita Hasil Admin Lain', $story->fresh()->title);
    }

    // H19-r12 + r16 ------------------------------------------------

    public function test_r12_label_peran_pengaturan_dinamis_dan_r16_teks_akun(): void
    {
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('<dd>Admin Utama</dd>', false);

        $this->get(route('admin.admins.index'))
            ->assertOk()
            ->assertSee('akun itu tidak bisa dipakai masuk lagi')
            ->assertDontSee('email itu tidak bisa dipakai masuk lagi');

    }

    public function test_r12_admin_biasa_melihat_peran_admin_bukan_admin_utama(): void
    {
        $biasa = $this->buatAdminBiasa();
        $this->loginSebagai($biasa);

        $this->get(route('admin.settings'))
            ->assertOk()
            ->assertSee('<dd>Admin</dd>', false)
            ->assertDontSee('<dd>Admin Utama</dd>', false);
    }
}
