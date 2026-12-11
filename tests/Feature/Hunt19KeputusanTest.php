<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #92 — 8 item keputusan Hunt 19 yang disetujui user
 * 8 Des 18:03 ("GASKANNNN" menyetujui semua rekomendasi):
 * M4 kirim-ulang di halaman kode, M2 wajib ganti kata sandi admin
 * baru, M5 badge vs SLA tersembunyi, M7 alasan return internal,
 * M9 label/definisi statistik beranda, r07 hapus permanen langsung
 * dari detail, r13 hero dasbor hitungan asli, r06 larangan nama
 * sama dengan Admin Utama.
 */
class Hunt19KeputusanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI_BARU = 'AdminBaru#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function loginSebagai(User $user): void
    {
        auth('admin')->logout();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->addMinutes(2)->timestamp]);
    }

    /** Login admin lewat form asli (ganti pengguna di tengah tes). */
    private function loginFormAdmin(string $email, string $password): void
    {
        auth('admin')->logout();
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => $email,
            'password' => $password,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]));
    }

    private function buatAdminBiasa(string $nama = 'Admin Biasa', string $email = 'biasa@lampungcare.local'): User
    {
        $admin = new User(['name' => $nama, 'email' => $email, 'password' => Hash::make(self::SANDI_BARU)]);
        $admin->role = 'admin';
        $admin->is_super_admin = false;
        $admin->email_verified_at = now();
        $admin->save();

        return $admin;
    }

    // ---- M4: pintu kirim-ulang di halaman kode ----

    public function test_m4_halaman_kode_punya_form_kirim_ulang_dan_masuk_tetap_bersih(): void
    {
        $this->get('/email/verifikasi')
            ->assertOk()
            ->assertSee(route('verification.send.guest'), false)
            ->assertSee('Kirim Ulang Kode Verifikasi');

        $this->get('/masuk')
            ->assertOk()
            ->assertDontSee('Kirim Ulang Kode Verifikasi');
    }

    public function test_m4_daftar_redirect_ke_halaman_kode_bukan_masuk(): void
    {
        Mail::fake();

        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru92@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');
    }

    public function test_m4_kirim_ulang_tamu_kembali_ke_halaman_kode(): void
    {
        Mail::fake();
        config(['otp.timing_delay_ms' => 100]);
        User::factory()->unverified()->create(['email' => 'kedaluwarsa@example.com']);

        $this->post('/email/kirim-ulang-verifikasi', ['email' => 'kedaluwarsa@example.com'])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status');
    }

    // ---- M2: admin baru wajib ganti kata sandi ----

    public function test_m2_admin_baru_wajib_ganti_kata_sandi_login_pertama(): void
    {
        $this->loginSebagai($this->adminUtama());
        $this->post(route('admin.admins.store'), [
            'name' => 'Budi Santoso',
            'email' => 'budi92@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => 'admin123',
        ])->assertRedirect(route('admin.admins.index'));

        $baru = User::where('email', 'budi92@contoh.id')->firstOrFail();
        $this->assertTrue((bool) $baru->must_change_password);
        // Admin lama tidak kena.
        $this->assertFalse((bool) $this->adminUtama()->fresh()->must_change_password);

        // Selama belum ganti: halaman admin lain dialihkan ke Pengaturan.
        $this->loginFormAdmin('budi92@contoh.id', self::SANDI_BARU);
        $this->assertAuthenticatedAs($baru, 'admin');
        $this->get('/admin')->assertRedirect(route('admin.settings'));
        $this->get(route('admin.settings'))->assertOk();

        // Ganti kata sandi (benar-benar berubah) mematikan flag.
        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI_BARU,
            'password' => 'SandiSendiri#2026Baru',
            'password_confirmation' => 'SandiSendiri#2026Baru',
        ])->assertSessionHas('success');
        $this->assertFalse((bool) $baru->fresh()->must_change_password);

        $this->get('/admin')->assertOk();
    }

    // ---- M5: badge tidak hitung tersembunyi, SLA tetap ----

    public function test_m5_badge_tidak_menghitung_tersembunyi_sla_tetap(): void
    {
        $this->createReport(['status' => Report::STATUS_BARU]);
        $tersembunyi = $this->createReport(['status' => Report::STATUS_BARU]);
        $tersembunyi->forceFill(['is_hidden' => true, 'created_at' => now()->subDays(9)])->save();

        $this->assertSame(1, Report::hitungBadgeAntrean());

        $this->loginSebagai($this->adminUtama());
        $response = $this->get('/admin')->assertOk();
        // SLA menghitung laporan tersembunyi yang menumpuk.
        $this->assertSame(1, $response->viewData('badgeMenumpuk'));
        $this->assertTrue($response->viewData('laporanMenumpuk')->contains('id', $tersembunyi->id));

        // Daftar prioritas SLA menemukan laporan tersembunyi itu.
        $this->get('/admin/laporan?menumpuk=1')->assertOk()
            ->assertSee($tersembunyi->title);

        // Toast/notifikasi tidak membunyikan tersembunyi.
        $this->getJson(route('admin.notifikasi-baru'))->assertOk()
            ->assertJsonPath('antrean', 1);
    }

    // ---- M7: alasan return internal ----

    public function test_m7_alasan_return_internal_tidak_tampil_ke_warga(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.reports.return', $report), [
            'alasan' => 'Alasan internal rahasia dapur admin',
        ]);

        $history = ReportStatusHistory::where('report_id', $report->id)->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('Alasan internal rahasia', (string) $history->note);
        $this->assertStringNotContainsString('surat pengantar', (string) $history->note);

        // Alasan lengkap tercatat di audit.
        $audit = AdminAuditLog::where('aksi', 'kembalikan_laporan')->latest('id')->firstOrFail();
        $this->assertStringContainsString('Alasan internal rahasia dapur admin', (string) $audit->detail);

        // Baris lama yang masih memuat alasan tidak tampil publik.
        $lama = new ReportStatusHistory([
            'note' => 'Dikembalikan admin dari Diteruskan ke pemeriksaan — surat pengantar mungkin sudah dicetak. Alasan: rahasia lama',
        ]);
        $this->assertStringNotContainsString('rahasia lama', (string) $lama->notePublik());
    }

    // ---- M9: statistik beranda jujur ----

    public function test_m9_statistik_beranda_label_dan_definisi_jujur(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        // Ditolak di kecamatan lain: tidak masuk total/wilayah.
        $this->createReport([
            'status' => Report::STATUS_TOLAK,
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
        ]);

        $response = $this->get('/')->assertOk();
        $stats = $response->viewData('stats');
        $this->assertSame(1, $stats['total']['nilai']);
        $this->assertSame(1, $stats['wilayah']['nilai']);
        $this->assertSame(1, $stats['ditindaklanjuti']['nilai']);
        $response->assertSee('Disetujui/Diteruskan')
            ->assertSee('Permasalahan Aktif')
            ->assertDontSee('Laporan Diteruskan')
            ->assertDontSee('Permasalahan Teridentifikasi');
    }

    // ---- r07: hapus permanen langsung dari detail (tanpa Tersembunyi) ----

    public function test_r07_hapus_permanen_langsung_tanpa_lewat_tersembunyi(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_BARU, 'is_hidden' => false]);
        $this->loginSebagai($this->adminUtama());

        $this->delete(route('admin.reports.destroy', $report), [
            'current_password' => 'admin123',
        ])->assertRedirect(route('admin.reports.index'));

        $this->assertDatabaseMissing('reports', ['id' => $report->id]);
    }

    // ---- r13: hero dasbor hitungan asli ----

    public function test_r13_hero_dasbor_angka_asli_tanpa_label_demo(): void
    {
        $this->createReport(['status' => Report::STATUS_BARU]);
        $this->createReport(['status' => Report::STATUS_SELESAI]);
        $this->createReport(['status' => Report::STATUS_BARU, 'is_demo' => true]);

        $this->loginSebagai($this->adminUtama());
        $response = $this->get('/admin')->assertOk();
        // ZIP #131: dashboard sama website — mode demo berlabel.
        $this->assertTrue($response->viewData('statsIsDemo'));
        $stats = $response->viewData('stats');
        $this->assertSame(1, $stats['total_titik']);
        $this->assertSame(0, $stats['total_titik_demo']);
        $this->assertSame(0, $stats['selesai']);
        $response->assertSee('Memantau 1 titik laporan di peta')
            ->assertSee('DATA DEMO');
    }

    // ---- r06: nama sama dengan Admin Utama dilarang ----

    public function test_r06_nama_admin_sama_admin_utama_dilarang(): void
    {
        $namaUtama = $this->adminUtama()->name;
        $this->loginSebagai($this->adminUtama());

        // Buat admin bernama sama (beda kapitalisasi) ditolak.
        $this->post(route('admin.admins.store'), [
            'name' => mb_strtoupper($namaUtama),
            'email' => 'peniru@contoh.id',
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => 'admin123',
        ])->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users', ['email' => 'peniru@contoh.id']);

        // Admin biasa mengganti nama jadi nama Admin Utama ditolak.
        $biasa = $this->buatAdminBiasa();
        $this->loginFormAdmin('biasa@lampungcare.local', self::SANDI_BARU);
        $this->post(route('admin.settings.name'), ['name' => $namaUtama])
            ->assertSessionHasErrors('name');
        $this->assertSame('Admin Biasa', $biasa->fresh()->name);

        // Admin Utama sendiri bebas memakai namanya.
        $this->loginFormAdmin('admin@lampungcare.local', 'admin123');
        $this->post(route('admin.settings.name'), ['name' => $namaUtama])
            ->assertSessionHas('success');
    }
}
