<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Services\AiAgent\ReportClassifier;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 26 (ZIP #114): 2 SEDANG + 18 RINGAN [LANGSUNG]. */
class Hunt26Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function loginAdmin(string $peran = User::PERAN_ADMIN): User
    {
        $admin = User::factory()->create([
            'email' => 'admin-uji-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => $peran,
        ]);
        $this->actingAs($admin->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin->fresh();
    }

    // SEDANG 1 (C-S1): form edit — name="note" utuh + checkbox darurat
    // value="1" tercentang; simpan edit tidak mencabut tanda darurat;
    // menolak lewat form edit dengan catatan berhasil.
    public function test_form_edit_note_dan_checkbox_darurat_utuh(): void
    {
        $this->loginAdmin();
        $laporan = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'is_darurat' => true,
            'title' => 'Laporan Darurat Uji Edit',
        ]);

        $isi = $this->get('/admin/laporan/'.$laporan->id.'/ubah')->assertOk()->getContent();
        $this->assertStringContainsString('name="note"', $isi);
        $this->assertStringNotContainsString('name="note ', $isi);
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" id="is_darurat" name="is_darurat" value="1"[^>]*checked/',
            $isi
        );
        $this->assertStringContainsString('Laporan Darurat', $isi);

        // Menolak lewat form edit: catatan terkirim dan tercatat.
        $this->put('/admin/laporan/'.$laporan->id, [
            'status' => Report::STATUS_TOLAK,
            'urgency' => $laporan->urgencyOrDefault(),
            'is_darurat' => '1',
            'note' => 'Laporan duplikat dari laporan sebelumnya.',
            'versi_laporan' => AdminController::versiLaporan($laporan->fresh()),
        ])->assertSessionHas('success');
        $segar = $laporan->fresh();
        $this->assertSame(Report::STATUS_TOLAK, $segar->status);
        $this->assertTrue((bool) $segar->is_darurat);
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $laporan->id,
            'note' => 'Laporan duplikat dari laporan sebelumnya.',
        ]);
    }

    // SEDANG 2 (A-S1/B-S1): kuota analisis bersama — siklus Kembalikan
    // ikut kuota tombol; kuota habis = analisis tidak dijalankan,
    // pesan jujur, audit tercatat.
    public function test_kuota_analisis_siklus_kembalikan_ikut_terbatas(): void
    {
        $admin = $this->loginAdmin();
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // Habiskan kuota 5/10 menit per akun+laporan.
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('analisis-ulang:'.$admin->id.':'.$laporan->id, 600);
        }

        $respons = $this->post('/admin/laporan/'.$laporan->id.'/kembalikan');
        $respons->assertSessionHas('error');
        $pesan = session('error');
        $this->assertStringContainsString('kuota analisis 5 kali per 10 menit', $pesan);
        $this->assertStringContainsString('tetap di tahap pemeriksaan', $pesan);
        // Status sudah dikembalikan, analisis TIDAK dijalankan.
        $this->assertSame(Report::STATUS_AI, $laporan->fresh()->status);
        $this->assertNull($laporan->fresh()->ai_analyzed_at);
        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('tidak dijalankan', (string) $audit->detail);
        $this->assertStringContainsString('kembalikan laporan', (string) $audit->detail);

        // Tombol analisis ulang memakai kuota yang sama + waktu sisa.
        $this->post('/admin/laporan/'.$laporan->id.'/analisis-ulang')
            ->assertSessionHas('error');
        $this->assertStringContainsString('Coba lagi setelah ±', (string) session('error'));
    }

    // A-r01: ganti sandi menolak bila kata sandi lama sudah berubah
    // sejak form dibuka (baris segar di dalam lock). Diuji lewat
    // perubahan sandi di DB sesudah login: validasi current_password
    // membaca model sesi lama... model sesi ikut segar di test, jadi
    // jalur ini diperiksa dari sumber + perilaku normal tetap jalan.
    public function test_ganti_sandi_cek_ulang_baris_segar(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        // Hunt 27 A-r10: bcrypt keluar kunci tulis — di dalam
        // transaksi hash segar dibandingkan string dengan hash yang
        // divalidasi current_password (bukti yang sama).
        $this->assertStringContainsString('hash_equals($hashTervalidasi, (string) $segar->password)', $sumber);
        $this->assertStringContainsString('sandi_lama_berubah', $sumber);

        $admin = $this->loginAdmin();
        $this->post('/admin/pengaturan/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'KataSandi-Baru-456!',
            'password_confirmation' => 'KataSandi-Baru-456!',
        ])->assertSessionHas('success');
        $this->assertTrue(Hash::check('KataSandi-Baru-456!', $admin->fresh()->password));
    }

    // B-r1 + C-r05: lockout token — kegagalan tercatat, pesan generik
    // kunci bersama, audit menyebut semua konfirmasi.
    public function test_lockout_konfirmasi_token_dan_pesan_bersama(): void
    {
        $admin = $this->loginAdmin();

        // Kata sandi benar + field lain gagal: tidak mengisi lockout.
        $this->post('/admin/pengaturan/email', [
            'current_password' => self::SANDI,
            'email' => 'bukan-email',
        ])->assertSessionHasErrors('email');
        $this->assertSame(0, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/laporan/ekspor', ['current_password' => 'salah-'.$i])
                ->assertSessionHasErrors('current_password');
        }
        $this->assertSame(5, Cache::get('konfirmasi-sandi:'.$admin->id)['gagal'] ?? 0);

        // Form lain (ganti sandi) ditolak pesan GENERIK kunci bersama,
        // bukan tuduhan percobaan ganti sandi.
        $this->post('/admin/pengaturan/kata-sandi', [
            'current_password' => self::SANDI,
            'password' => 'KataSandi-Baru-456!',
            'password_confirmation' => 'KataSandi-Baru-456!',
        ])->assertSessionHasErrors([
            'current_password' => 'Terlalu banyak percobaan konfirmasi kata sandi yang gagal, termasuk kemungkinan dari form konfirmasi lain pada akun ini. Coba lagi setelah ±15 menit.',
        ]);

        $audit = AdminAuditLog::where('aksi', 'konfirmasi_sandi_gagal_beruntun')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('semua konfirmasi kata sandi akun ini dikunci', (string) $audit->detail);
        // Audit hanya sekali per episode.
        $this->assertSame(1, AdminAuditLog::where('aksi', 'konfirmasi_sandi_gagal_beruntun')->count());
    }

    // B-r2: antrean_ids_terpotong ada di respons polling + JS menekan
    // deteksi selama terpotong.
    public function test_antrean_ids_terpotong_dan_js_menekan_deteksi(): void
    {
        $this->loginAdmin();
        $this->createReport(['status' => Report::STATUS_ADMIN]);
        $data = $this->getJson('/admin/notifikasi-baru')->assertOk()->json();
        $this->assertArrayHasKey('antrean_ids_terpotong', $data);
        $this->assertFalse($data['antrean_ids_terpotong']);

        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString('antrean_ids_terpotong', $js);
        $this->assertStringContainsString('tekanDeteksi', $js);
    }

    // A-r02/B-r3: kata diikuti tanda seru ketemu di pencarian publik.
    public function test_pencarian_kata_diikuti_tanda_seru(): void
    {
        $this->masukSebagaiWarga();
        $this->createReport([
            'title' => 'Banjir! Warga panik mengungsi',
            'description' => 'Air naik cepat di permukiman warga.',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $this->get('/permasalahan?q=banjir')->assertOk()
            ->assertSee('Banjir! Warga panik mengungsi');
    }

    // B-r4: negasi sesudah koma; B-r5: frasa vs kemunculan terpisah.
    public function test_negasi_koma_dan_skor_frasa_terpisah(): void
    {
        $assessor = new UrgencyAssessor;
        $buat = fn (string $deskripsi) => $this->createReport([
            'title' => 'Laporan warga desa',
            'description' => $deskripsi,
        ]);

        $this->assertNotSame('tinggi', $assessor->assess($buat('Banjir, tidak lagi ada di desa kami.'))['urgency']);
        $this->assertNotSame('tinggi', $assessor->assess($buat('Korban jiwa, tidak ada.'))['urgency']);
        $this->assertNotSame('tinggi', $assessor->assess($buat('Banjir, ini hanya simulasi warga.'))['urgency']);
        // Kasus Hunt 25 tetap tertutup.
        $this->assertSame('tinggi', $assessor->assess($buat('Tidak ada korban, banjir besar merendam rumah warga.'))['urgency']);
        $this->assertSame('tinggi', $assessor->assess($buat('Latihan selesai kemarin, banjir sungguhan datang ke desa.'))['urgency']);
        // Banjir nyata tanpa korban tetap tinggi.
        $this->assertSame('tinggi', $assessor->assess($buat('Banjir, tidak ada korban jiwa.'))['urgency']);

        $classifier = new ReportClassifier;
        $multi = $buat('Jembatan retak di desa A. Jembatan di desa B juga perlu diperiksa. Sampah dan limbah menumpuk.');
        $saran = $classifier->suggest($multi);
        $this->assertSame('infrastruktur', $saran['category_slug']);
        // Frasa + kemunculan terpisah sama-sama terhitung (2 kecocokan).
        $this->assertStringContainsString('jembatan retak', $saran['alasan']);
        $this->assertStringContainsString(', jembatan', $saran['alasan']);
        $this->assertSame('tinggi', $saran['confidence']);
    }

    // A-r05/B-r6 sesi lazyById helper; B-r7 audit ekspor Moderator;
    // A-r03/B-r8 prune dedup surat; C-r06 deploy:check pengecualian.
    public function test_sesi_helper_audit_ekspor_moderator_dan_prune_surat(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $this->assertStringContainsString('barisSesiAnonimAktif', $sumber);
        $this->assertStringNotContainsString("whereNull('user_id')->get(['id', 'payload'])", $sumber);

        // Moderator ekspor filter status selesai: audit jujur.
        $this->loginAdmin(User::PERAN_MODERATOR);
        $this->createReport(['status' => Report::STATUS_SELESAI]);
        $respons = $this->post('/admin/laporan/ekspor?status=selesai', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $respons->streamedContent();
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->latest('id')->first();
        $this->assertStringContainsString('moderator-status(selesai)', (string) $audit->detail);

        // Moderator ekspor dari menumpuk: audit cakupan kosong eksplisit.
        $respons = $this->post('/admin/laporan/ekspor?menumpuk=1', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $respons->streamedContent();
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->latest('id')->first();
        $this->assertStringContainsString('moderator-menumpuk(kosong', (string) $audit->detail);

        // Prune: duplikat surat dibersihkan, penanda pertama/terakhir awet.
        $adminId = auth('admin')->id();
        foreach (range(1, 4) as $i) {
            DB::table('admin_audit_logs')->insert(['admin_id' => $adminId, 'aksi' => 'buka_surat_pengantar',
                'detail' => 'Surat SP-LC/x untuk laporan LC-ABCD1234 (status Diteruskan)',
                'created_at' => now()->subDays(100 - $i)]);
        }
        foreach (range(1, 4) as $i) {
            DB::table('admin_audit_logs')->insert(['admin_id' => $adminId, 'aksi' => 'cetak_surat_pengantar',
                'detail' => 'Surat SP-LC/x untuk laporan LC-ABCD1234 (status Diteruskan)',
                'created_at' => now()->subDays(100 - $i)]);
        }
        $this->artisan('audit-log:prune')->assertExitCode(0);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'buka_surat_pengantar')->count());
        $this->assertSame(2, AdminAuditLog::where('aksi', 'cetak_surat_pengantar')->count());

        $deploy = file_get_contents(app_path('Console/Commands/DeployCheck.php'));
        $this->assertStringContainsString("whereNotIn('aksi', ['buka_surat_pengantar', 'cetak_surat_pengantar'])", $deploy);
    }

    // A-r04: hasil Lacak no-store, private.
    public function test_lacak_no_store_private(): void
    {
        $this->masukSebagaiWarga();
        $laporan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $respons = $this->get('/lacak/'.$laporan->tracking_code)->assertOk();
        $this->assertStringContainsString('no-store', (string) $respons->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $respons->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $respons->headers->get('Pragma'));
    }

    // C-r01..C-r04, C-r06..C-r08: teks kejujuran permukaan admin.
    public function test_teks_kejujuran_petugas_antrean_dan_kuota(): void
    {
        // Petugas: dashboard cakupan + kartu Mendesak tanpa klaim 500.
        $this->loginAdmin(User::PERAN_PETUGAS);
        $this->get('/admin')->assertOk()
            ->assertSee('pin laporan terbaru, dibatasi')
            ->assertDontSee('pin maks. 500 terbaru')
            ->assertSee('Lihat Laporan Cakupan Saya')
            ->assertDontSee('Lihat Semua Laporan');
        // Daftar Petugas kosong: pesan menyebut cakupan.
        $this->get('/admin/laporan')->assertOk()
            ->assertSee('Cakupan Anda hanya laporan diteruskan/selesai');

    }

    public function test_teks_antrean_menumpuk_admin(): void
    {
        $this->loginAdmin();
        $isi = $this->get('/admin/laporan?antrean=1')->assertOk()
            ->assertSee('Filter status tidak berlaku di mode antrean')
            ->assertSee('Tampilkan Semua Laporan (selain tersembunyi)')
            ->getContent();
        $this->assertStringNotContainsString('name="status"', $isi);
        $this->get('/admin/laporan?menumpuk=1')->assertOk()
            ->assertSee('Tertua dulu (paling lama menunggu)');

    }

    public function test_teks_csv_moderator_dan_kuota_detail(): void
    {
        $this->loginAdmin(User::PERAN_MODERATOR);
        $this->get('/admin/laporan')->assertOk()
            ->assertSee('CSV Moderator hanya memuat laporan yang sudah disetujui');
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->get('/admin/laporan/'.$laporan->id)->assertOk()
            ->assertSee('Maksimal 5 kali per 10 menit per akun untuk laporan ini')
            ->assertSee('Bila berhasil, hasilnya mengganti analisis sebelumnya');

        // Catatan retensi audit menyebut pengecualian surat.
        $auditView = file_get_contents(resource_path('views/admin/audit-logs/index.blade.php'));
        $this->assertStringContainsString('kecuali penanda buka/cetak surat pengantar', $auditView);
    }
}
