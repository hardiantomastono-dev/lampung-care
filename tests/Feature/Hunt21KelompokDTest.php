<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\LoginVerificationCode;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\KodeMasukService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 21 kelompok D: M11-M14 teks jujur gerbang, r01/r09 foto
 * profil, r03 reklaim email, r10 kedaluwarsa pengumuman + cerita
 * masa depan, r11 audit ekspor sesudah stream, r13 halaman kode
 * dari config + hitung mundur, r15/r18-r23/r25 label & aria.
 */
class Hunt21KelompokDTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'StafBaru#2026Kuat';

    private const SANDI_UTAMA = 'AdminUtama#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        $this->seed(AdminSeeder::class);
        $this->adminUtama()->update(['password' => Hash::make(self::SANDI_UTAMA)]);
        Storage::fake('public');
        config(['otp.timing_delay_ms' => 0]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->firstOrFail();
    }

    private function buatStaf(string $peran, ?string $email = null): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)).($email ? ' '.md5($email) : ''),
            'email' => $email ?? 'staf-'.$peran.'@lampungcare.local',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        return $staf;
    }

    private function loginSebagai(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // ---- M11 + M13 + r22 (publik) ----
    public function test_m11_bantuan_wajib_akun_dan_m13_hint_wa_jujur(): void
    {
        $this->masukSebagaiWarga();

        $this->get('/bantuan')->assertOk()
            ->assertSee('wajib punya akun: daftar, verifikasi email, lalu masuk dengan kode')
            ->assertSee('Daftar dan masuk')
            ->assertSee('Ya, wajib. Seluruh website Lampung Care hanya bisa dibuka sesudah Anda daftar')
            ->assertDontSee('tanpa akun')
            ->assertDontSee('bersifat opsional');

        $this->get('/lapor')->assertOk()
            ->assertSee('Nomor terenkripsi, tidak tampil ke publik, hanya untuk tindak lanjut laporan.')
            ->assertDontSee('di layar mana pun');

        $this->get('/tentang')->assertOk()
            ->assertSee('Bila ada laporan contoh yang tampil di halaman utama, laporan itu diberi label DATA DEMO');

        $this->get('/')->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('ditulis atau dikurasi tim Lampung Care')
            ->assertDontSee('Cerita Warga');
    }

    // ---- M12 + r18 + r19 (Kelola Admin/Pengaturan) ----
    public function test_m12_r18_r19_teks_admin_default_peran_dan_aria_mata(): void
    {
        $this->loginSebagai($this->adminUtama());

        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('admin masuk tanpa kode verifikasi')
            ->assertDontSee('tanpa kode OTP')
            ->assertSee('aria-label="Tampilkan kata sandi lama"', false)
            ->assertSee('aria-label="Tampilkan kata sandi baru"', false)
            ->assertSee('aria-label="Tampilkan konfirmasi kata sandi baru"', false)
            ->assertSee('aria-label="Tampilkan kata sandi saat ini untuk ubah email"', false);

        $this->get(route('admin.admins.index'))->assertOk()
            ->assertSee('admin masuk tanpa kode verifikasi')
            ->assertDontSee('wajib memasukkan kode masuk')
            ->assertSee('Buat Akun Staf')
            ->assertSee('value="pengamat" selected', false)
            ->assertSee('aria-label="Tampilkan kata sandi akun staf baru"', false)
            ->assertSee('aria-label="Tampilkan ulangi kata sandi akun staf baru"', false)
            ->assertSee('aria-label="Tampilkan kata sandi Anda (konfirmasi buat akun staf)"', false);

        // ZIP #134: teks peran pindah dari Kelola Admin ke halaman
        // khusus Panduan Peran (jangan tumpuk panjang di atas tabel).
        $this->get(route('admin.admins.panduan-peran'))->assertOk()
            ->assertSee('surat pengantar')
            ->assertSee('hubungi pelapor via WhatsApp');

        // Tanpa field peran: default paling terbatas (Pengamat),
        // flash menyebut masuk tanpa kode (ZIP #106).
        $this->post(route('admin.admins.store'), [
            'name' => 'Staf Tanpa Peran',
            'email' => 'tanpa-peran@lampungcare.local',
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'tanpa kode verifikasi'));
        $this->assertSame(User::PERAN_PENGAMAT,
            User::where('email', 'tanpa-peran@lampungcare.local')->firstOrFail()->peran);
    }

    // ---- M14 + r15 + r23 + r25 ----
    public function test_m14_panel_dashboard_mode_aturan_per_peran_dan_r15_r23_r25(): void
    {
        config(['services.gemini.key' => null]);

        $this->loginSebagai($this->buatStaf(User::PERAN_PENGAMAT));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Cara kerja Dashboard ini')
            ->assertSee('Mode Aturan')
            ->assertSee('maksimal 10 yang ditampilkan di sini, mendesak dulu')
            ->assertSee('Peran Anda hanya melihat')
            ->assertSee('ditandai selesai oleh admin/petugas')
            ->assertDontSee('ruang kendali')
            ->assertDontSee('AI membaca');
        $this->get(route('admin.stories.index'))->assertOk()
            ->assertSee('<title>Cerita Lampung Care — Lampung Care</title>', false)
            ->assertDontSee('<title>Kelola Cerita', false);
        $this->get(route('admin.pengumuman.index'))->assertOk()
            ->assertSee('<title>Pengumuman — Lampung Care</title>', false);

        $this->loginSebagai($this->buatStaf(User::PERAN_PETUGAS));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('meneruskan laporan adalah tugas Admin/Moderator');

        config(['services.gemini.key' => 'kunci-uji']);
        $this->loginSebagai($this->buatStaf(User::PERAN_ADMIN));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Sistem analisis membaca judul dan isi laporan')
            ->assertSee('Teruskan Sekarang');
        $this->get(route('admin.stories.index'))->assertOk()
            ->assertSee('<title>Kelola Cerita Lampung Care — Lampung Care</title>', false);
        $this->get(route('admin.pengumuman.index'))->assertOk()
            ->assertSee('<title>Kelola Pengumuman — Lampung Care</title>', false);

        \Illuminate\Support\Facades\Auth::guard('admin')->logout();
        $this->flushSession();
        $this->get('/admin/login')->assertOk()
            ->assertSee('membuka Dashboard Lampung Timur')
            ->assertDontSee('ruang kendali');
    }

    // ---- r01 + r09 foto profil ----
    public function test_r01_r09_foto_profil_hapus_sendiri_staf_lain_dan_sweeper(): void
    {
        $staf = $this->buatStaf(User::PERAN_MODERATOR);
        Storage::disk('foto')->put('avatars/staf-uji.jpg', 'isi-foto');
        $staf->photo_path = 'avatars/staf-uji.jpg';
        $staf->save();

        // Foto staf lain tampil di Kelola Admin (Admin Utama saja).
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.admins.index'))->assertOk()
            ->assertSee(route('admin.admins.photo.show', ['user' => $staf->id]), false)
            ->assertSee('Foto profil '.$staf->name);
        $this->get(route('admin.admins.photo.show', ['user' => $staf->id]))->assertOk();

        $moderatorLain = $this->buatStaf(User::PERAN_MODERATOR, 'mod-lain@lampungcare.local');
        $this->loginSebagai($moderatorLain);
        $this->get(route('admin.admins.photo.show', ['user' => $staf->id]))->assertForbidden();

        // Hapus foto sendiri -> placeholder, file hilang, teraudit.
        $this->loginSebagai($staf);
        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('Hapus Foto Profil')
            ->assertSee('Selama kata sandi awal belum diganti, sidebar menampilkan avatar bawaan');
        $this->delete(route('admin.settings.photo.destroy'))
            ->assertRedirect()->assertSessionHas('success', 'Foto profil berhasil dihapus.');
        $this->assertNull($staf->fresh()->photo_path);
        Storage::disk('foto')->assertMissing('avatars/staf-uji.jpg');
        $this->assertSame(1, AdminAuditLog::where('aksi', 'hapus_foto_profil_admin')->count());

        // r01: hapus akun staf ikut membersihkan file fotonya.
        Storage::disk('foto')->put('avatars/staf-uji2.jpg', 'isi-foto');
        $staf->photo_path = 'avatars/staf-uji2.jpg';
        $staf->save();
        $this->loginSebagai($this->adminUtama());
        $this->delete(route('admin.admins.destroy', ['user' => $staf->id]), [
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'));
        $this->assertNull(User::find($staf->id));
        Storage::disk('foto')->assertMissing('avatars/staf-uji2.jpg');

        // r01: sweeper menyapu avatars/ yatim, yang dirujuk aman.
        $pemilik = $this->buatStaf(User::PERAN_PENGAMAT, 'pemilik-foto@lampungcare.local');
        Storage::disk('foto')->put('avatars/masih-dipakai.jpg', 'x');
        Storage::disk('foto')->put('avatars/yatim.jpg', 'x');
        $pemilik->photo_path = 'avatars/masih-dipakai.jpg';
        $pemilik->save();
        $this->travel(2)->hours();
        $this->artisan('foto:bersihkan-yatim')->assertSuccessful();
        Storage::disk('foto')->assertExists('avatars/masih-dipakai.jpg');
        Storage::disk('foto')->assertMissing('avatars/yatim.jpg');
    }

    // ---- r03 + r20 registrasi ----
    private function daftar(string $email, string $nama = 'Pemilik Email'): \Illuminate\Testing\TestResponse
    {
        return $this->post('/daftar', [
            'name' => $nama,
            'email' => $email,
            'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat',
            'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ]);
    }

    public function test_r03_reklaim_email_belum_terverifikasi_lebih_7_hari_dan_r20_jalan_keluar(): void
    {
        Mail::fake();

        $lama = User::factory()->unverified()->create([
            'name' => 'Pendaftar Pertama',
            'email' => 'direklaim@contoh.id',
            'password' => Hash::make('SandiLama#2026Kuat'),
        ]);
        $lama->whatsapp = '081300011122';
        $lama->created_at = now()->subDays(8);
        $lama->save();
        $laporanLama = $this->createReport(['title' => 'Data lain tidak dihapus']);
        $laporanLama->forceFill(['user_id' => $lama->id])->save();

        $respons = $this->daftar('direklaim@contoh.id');
        $respons->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Periksa kotak masuk')
                && str_contains($m, 'Lupa Kata Sandi')
                && str_contains($m, 'halaman Bantuan'));

        $segar = User::where('email', 'direklaim@contoh.id')->firstOrFail();
        $this->assertSame($lama->id, $segar->id);
        $this->assertSame('Pemilik Email', $segar->name);
        $this->assertTrue(Hash::check('KataSandi#2026Kuat', $segar->password));
        $this->assertSame('081298765432', $segar->whatsapp);
        $this->assertNull($segar->email_verified_at);
        // Hunt 22 M11: created_at TIDAK direset saat reklaim (pemilik asli
        // tidak terkunci 7 hari lagi); r03: ikatan laporan lama dilepas.
        $this->assertTrue($segar->created_at->lt(now()->subDays(7)));
        $this->assertNotNull(Report::find($laporanLama->id));
        $this->assertNull(Report::find($laporanLama->id)->user_id);
        Mail::assertSent(EmailVerificationCodeMail::class);

        // Belum 7 hari: tidak direklaim.
        $muda = User::factory()->unverified()->create([
            'name' => 'Baru Daftar',
            'email' => 'muda@contoh.id',
            'password' => Hash::make('SandiLama#2026Kuat'),
        ]);
        $muda->created_at = now()->subDays(6);
        $muda->save();
        $this->daftar('muda@contoh.id', 'Penyerang')->assertRedirect(route('verification.notice'));
        $this->assertSame('Baru Daftar', $muda->fresh()->name);

        // Sudah terverifikasi: tidak pernah direklaim.
        $terverifikasi = User::factory()->create([
            'name' => 'Sudah Aktif',
            'email' => 'aktif@contoh.id',
        ]);
        $terverifikasi->created_at = now()->subDays(30);
        $terverifikasi->save();
        $this->daftar('aktif@contoh.id', 'Penyerang')->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'halaman Bantuan'));
        $this->assertSame('Sudah Aktif', $terverifikasi->fresh()->name);
    }

    // ---- r10 pengumuman + cerita masa depan ----
    public function test_r10_pengumuman_kedaluwarsa_dan_cerita_masa_depan(): void
    {
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Pengumuman Sudah Lewat',
            'body' => 'Isi pengumuman yang sudah kedaluwarsa.',
            'is_active' => '1',
            'expires_at' => now()->subDay()->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('admin.pengumuman.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'sudah kedaluwarsa'));
        $lewat = Pengumuman::where('title', 'Pengumuman Sudah Lewat')->firstOrFail();
        $this->assertTrue($lewat->sudahKedaluwarsa());
        $this->assertSame(0, Pengumuman::active()->whereKey($lewat->id)->count());

        $this->post(route('admin.pengumuman.store'), [
            'title' => 'Pengumuman Masih Berlaku',
            'body' => 'Isi pengumuman yang masih berlaku.',
            'is_active' => '1',
            'expires_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('admin.pengumuman.index'));

        $this->get(route('admin.pengumuman.index'))->assertOk()
            ->assertSee('Kedaluwarsa')
            ->assertSee('Pengumuman Masih Berlaku');

        // Aktifkan yang kedaluwarsa ditolak jujur.
        $this->post(route('admin.pengumuman.activate', ['pengumuman' => $lewat->id]))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'sudah kedaluwarsa'));

        // Cerita published_at masa depan: belum terbit di mana pun.
        $cerita = Story::create([
            'title' => 'Cerita Masa Depan',
            'body' => str_repeat('Isi cerita masa depan. ', 5),
            'published_at' => now()->addDays(2),
        ]);
        $this->get('/cerita')->assertOk()->assertDontSee('Cerita Masa Depan');

        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.stories.index'))->assertOk()
            ->assertSee('Terjadwal (belum tampil)');
        $this->get(route('admin.stories.edit', ['story' => $cerita->id]))->assertOk()
            ->assertSee('BELUM terbit dan tidak tampil di halaman publik')
            ->assertDontSee('name="published" value="1" checked', false);

        $this->post(route('admin.stories.publish', ['story' => $cerita->id]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'diterbitkan'));
        $this->assertTrue($cerita->fresh()->published_at->lte(now()));
    }

    public function test_r10_pengumuman_kedaluwarsa_tidak_tampil_di_beranda(): void
    {
        Pengumuman::create(['title' => 'Pengumuman Sudah Lewat', 'body' => 'x', 'is_active' => true, 'expires_at' => now()->subDay()]);
        Pengumuman::create(['title' => 'Pengumuman Masih Berlaku', 'body' => 'x', 'is_active' => true, 'expires_at' => now()->addDays(3)]);

        $this->masukSebagaiWarga();
        $this->get('/')->assertOk()
            ->assertSee('Pengumuman Masih Berlaku')
            ->assertDontSee('Pengumuman Sudah Lewat');
    }

    // ---- r11 audit ekspor sesudah stream ----
    public function test_r11_audit_ekspor_ditulis_sesudah_stream_selesai(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($this->adminUtama());

        $respons = $this->post(route('admin.reports.export'), [
            'current_password' => self::SANDI_UTAMA,
        ])->assertOk();

        // Stream belum dieksekusi: belum ada audit ekspor penuh.
        $this->assertSame(0, AdminAuditLog::where('aksi', 'ekspor_laporan')->count());

        $respons->streamedContent();
        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('Ekspor CSV 1 baris', $audit->detail);
    }

    // ---- r13 halaman kode dari config + hitung mundur + dua kode ----
    public function test_r13_halaman_kode_dari_config_hitung_mundur_dan_dua_kode(): void
    {
        config(['otp.expires_minutes' => 7, 'otp.max_attempts' => 4]);

        $this->get('/email/verifikasi')->assertOk()
            ->assertSee('berlaku 7 menit sejak kode dibuat (sebelum email terkirim)')
            ->assertSee('maks. 4 kali percobaan salah')
            ->assertSee('kode <b>pertama</b> dari dua kode berurutan', false)
            ->assertSee('kode <b>kedua</b> (kode masuk)', false)
            ->assertSee('pattern="[0-9]{6}"', false);

        // Halaman kode masuk: hitung mundur dari kedaluwarsa server.
        $warga = User::factory()->create();
        LoginVerificationCode::create([
            'email' => $warga->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(7),
            'attempts' => 0,
        ]);
        $this->withSession(['masuk_pending' => ['web' => KodeMasukService::buatPending($warga, 'web')]]);
        $this->get('/masuk/kode')->assertOk()
            ->assertSee('berlaku 7 menit sejak kode dibuat (sebelum email terkirim)')
            ->assertSee('data-kode-kedaluwarsa=', false)
            ->assertSee('pattern="[0-9]{6}"', false);
    }

    // ---- r21 surat pengantar ----
    public function test_r21_kop_surat_inisiatif_siswa_dan_pantau_wajib_masuk(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($this->adminUtama());

        $this->get(route('admin.reports.surat-pengantar', $report))->assertOk()
            ->assertSee('Inisiatif siswa — bukan layanan resmi pemerintah')
            ->assertSee('sesudah masuk dengan akunnya (daftar dan verifikasi email terlebih dahulu bila belum punya akun)');
    }
}
