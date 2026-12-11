<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Institution;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 20 pekerja G2 (ZIP #97): M6, M7, M9, M11, M12, r01, r02,
 * r03, r07, r09, r11, r16, r17, r18, r19, r20.
 */
class Hunt20G2Test extends TestCase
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
        RateLimiter::clear('konfirmasi-sandi:'.$this->adminUtama()->id);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->firstOrFail();
    }

    private function buatStaf(string $peran, ?string $nama = null, ?string $email = null): User
    {
        $staf = new User([
            'name' => $nama ?? 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => $email ?? 'staf-'.$peran.'-'.uniqid().'@lampungcare.local',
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
        // Sesi baru tiap ganti pengguna (AuthenticateSession
        // mengikat sesi ke hash kata sandi pengguna sebelumnya).
        $this->flushSession();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // M6 ------------------------------------------------------------
    public function test_m6_foto_laporan_final_tidak_bisa_diganti(): void
    {
        Storage::fake('public');
        $this->loginSebagai($this->adminUtama());

        foreach ([Report::STATUS_SELESAI, Report::STATUS_TOLAK] as $status) {
            $report = $this->createReport(['status' => $status, 'photo_path' => 'reports/final.jpg']);
            $this->post(route('admin.reports.photo', $report), [
                'photo' => UploadedFile::fake()->image('baru.jpg', 100, 100),
            ])->assertSessionHas('error', 'Laporan yang sudah selesai atau ditolak tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya.');
            $this->assertSame('reports/final.jpg', $report->fresh()->photo_path);

            $this->get(route('admin.reports.edit', $report))->assertOk()
                ->assertSee('tidak bisa diubah narasi, urgensi, dinas tujuan, atau fotonya')
                ->assertDontSee('name="photo"', false);
        }
    }

    // M7 ------------------------------------------------------------
    public function test_m7_endpoint_antrean_ids_penuh_dan_label_netral(): void
    {
        $reports = collect(range(1, 4))->map(fn () => $this->createReport(['status' => Report::STATUS_ADMIN]));
        $this->loginSebagai($this->adminUtama());

        $data = $this->getJson(route('admin.notifikasi-baru'))->assertOk()->json();
        $this->assertSame(4, $data['antrean']);
        $this->assertCount(3, $data['terbaru']);
        // Id ke-4 (lama) ada di antrean_ids: JS tidak menganggapnya
        // pendatang saat naik ke top-3.
        $this->assertEqualsCanonicalizing(
            $reports->pluck('public_id')->all(),
            $data['antrean_ids']
        );

        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString('antrean_ids', $js);
        $this->assertStringContainsString("laporan menunggu pemeriksaan'", $js);
        $this->assertStringNotContainsString("laporan baru masuk'", $js);
        $this->assertStringContainsString('bunyi sesudah interaksi pertama', $js);

        $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('aria-label="4 laporan menunggu pemeriksaan"', false)
            ->assertSee('Suara notifikasi: Nyala (bunyi sesudah interaksi pertama)');
    }

    // M9 ------------------------------------------------------------
    public function test_m9_403_peran_beda_dari_403_tautan(): void
    {
        $moderator = $this->buatStaf(User::PERAN_MODERATOR);
        $this->loginSebagai($moderator);
        $this->get(route('admin.audit-log'))->assertForbidden()
            ->assertSee('Akses Ditolak')
            ->assertSee('Peran Anda tidak memiliki akses ke halaman atau tindakan ini.')
            ->assertSee('Kembali ke Dashboard')
            ->assertDontSee('Tautan Ini Sudah Tidak Berlaku');

        // Tautan bertanda tangan rusak tetap halaman tautan.
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.settings.email.confirm', ['email_lama' => 'a@b.id', 'email_baru' => 'c@d.id']))
            ->assertForbidden()
            ->assertSee('Tautan Ini Sudah Tidak Berlaku')
            ->assertDontSee('Kembali ke Dashboard');
    }

    // M11 -----------------------------------------------------------
    public function test_m11_dinas_efektif_publik_dan_aspirasi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $dinas = Institution::whereNotNull('category_id')->firstOrFail();
        $kategori = $dinas->category;

        $diteruskan = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'category_id' => $kategori->id,
            'institution_id' => null,
            'aspirasi' => 'Aspirasi warga untuk dinas.',
        ]);
        $this->get(route('reports.show', ['public_id' => $diteruskan->public_id]))
            ->assertOk()->assertSee('Dinas tujuan: '.$dinas->name);
        $this->get(route('reports.index'))->assertOk()
            ->assertSee('Dinas tujuan: '.$dinas->name);

        $menunggu = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => $kategori->id,
            'institution_id' => null,
        ]);
        $this->get(route('reports.show', ['public_id' => $menunggu->public_id]))
            ->assertOk()
            ->assertSee('Dinas tujuan: Ditentukan sesudah verifikasi')
            ->assertDontSee('Dinas tujuan: '.$dinas->name);

        // Aspirasi admin memakai dinas efektif (manual menang).
        $dinasManual = Institution::whereKeyNot($dinas->id)->firstOrFail();
        $diteruskan->forceFill(['institution_id' => $dinasManual->id])->save();
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.aspirations.index'))->assertOk()
            ->assertSee('Dinas: '.$dinasManual->name);
    }

    // M12 -----------------------------------------------------------
    public function test_m12_teks_peran_header_tombol_mengikuti_kemampuan(): void
    {
        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.admins.index'))->assertOk()
            ->assertDontSee('akses operasional penuh')
            // ZIP #134: teks peran pindah dari Kelola Admin ke halaman
            // khusus Panduan Peran (jangan tumpuk panjang di atas tabel).
            ->assertSee('lihat Panduan Peran');
        $this->get(route('admin.admins.panduan-peran'))->assertOk()
            ->assertSee('Tidak bisa Kelola Admin')
            ->assertSee('ekspor CSV')
            ->assertSee('profilnya sendiri');

        $pengamat = $this->buatStaf(User::PERAN_PENGAMAT);
        $this->loginSebagai($pengamat);
        $this->get(route('admin.stories.index'))->assertOk()
            ->assertSee('Hanya melihat daftar cerita')
            ->assertDontSee('Buat, ubah, hapus, terbitkan');
        $this->get(route('admin.pengumuman.index'))->assertOk()
            ->assertSee('Hanya melihat daftar pengumuman');
        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('Lihat Cerita Lampung Care')
            ->assertDontSee('Kelola Cerita Lampung Care');

        // Konfirmasi sembunyi: moderator tidak disebut hapus permanen.
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $moderator = $this->buatStaf(User::PERAN_MODERATOR);
        $this->loginSebagai($moderator);
        $this->get(route('admin.reports.index'))->assertOk()
            ->assertDontSee('Hapus permanen ada di tab Tersembunyi');
        $admin = $this->buatStaf(User::PERAN_ADMIN);
        $this->loginSebagai($admin);
        $this->get(route('admin.reports.index'))->assertOk()
            ->assertSee('Hapus permanen ada di tab Tersembunyi');

        // Tombol surat: status + peran.
        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertDontSee('Surat Pengantar');
        $diteruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->get(route('admin.reports.show', $diteruskan))->assertOk()
            ->assertSee('Surat Pengantar');
        $this->loginSebagai($moderator);
        $this->get(route('admin.reports.show', $diteruskan))->assertOk()
            ->assertDontSee('Surat Pengantar');

        // Panel Aksi Petugas laporan selesai tidak kosong.
        $selesai = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $this->loginSebagai($petugas);
        $this->get(route('admin.reports.show', $selesai))->assertOk()
            ->assertSee('Laporan ini sudah selesai');
    }

    // r01 -----------------------------------------------------------
    public function test_r01_peran_tak_dikenal_fail_closed(): void
    {
        $staf = $this->buatStaf(User::PERAN_ADMIN);
        $staf->peran = 'typo_peran';
        $staf->save();
        $segar = $staf->fresh();
        $this->assertSame(User::PERAN_PENGAMAT, $segar->peranEfektif());
        $this->assertFalse($segar->boleh('laporan.hapus'));
        $this->assertFalse($segar->boleh('laporan.ekspor'));
        $this->assertFalse($segar->boleh('pengaturan.situs'));
        $this->assertSame('Pengamat', $segar->labelPeran());
    }

    // r02 -----------------------------------------------------------
    public function test_r02_lockout_konfirmasi_satu_kunci_per_akun(): void
    {
        $utama = $this->adminUtama();
        $this->loginSebagai($utama);
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        // 3 gagal lewat hapus laporan + 2 gagal lewat ganti email
        // = 5, kunci bersama terkunci.
        for ($i = 0; $i < 3; $i++) {
            $this->delete(route('admin.reports.destroy', $report), ['current_password' => 'Salah#12345']);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('admin.settings.email'), [
                'current_password' => 'Salah#12345',
                'email' => 'baru'.$i.'@lampungcare.local',
            ]);
        }

        // Kata sandi BENAR pun ditolak lockout di form lain.
        $this->delete(route('admin.reports.destroy', $report), ['current_password' => self::SANDI_UTAMA])
            ->assertSessionHas('error', 'Terlalu banyak percobaan konfirmasi kata sandi yang gagal, termasuk kemungkinan dari form konfirmasi lain pada akun ini. Coba lagi setelah ±15 menit.');
        $this->assertDatabaseHas('reports', ['id' => $report->id]);
    }

    // r03 -----------------------------------------------------------
    public function test_r03_flag_global_lama_tidak_mengunci_siapa_pun(): void
    {
        Setting::set('admin_must_change_password', 'true');
        $moderator = $this->buatStaf(User::PERAN_MODERATOR);
        $this->loginSebagai($moderator);
        $this->get(route('admin.reports.index'))->assertOk();

        // Flag per-user hanya mengunci akun itu.
        $moderator->must_change_password = true;
        $moderator->save();
        $this->loginSebagai($moderator->fresh());
        $this->get(route('admin.reports.index'))->assertRedirect(route('admin.settings'));
    }

    // r07 -----------------------------------------------------------
    public function test_r07_konfirmasi_email_dipakai_akun_lain_tanpa_500(): void
    {
        $utama = $this->adminUtama();
        $tautan = URL::temporarySignedRoute('admin.settings.email.confirm', now()->addMinutes(60), [
            'email_lama' => $utama->email,
            'email_baru' => 'tujuan@lampungcare.local',
        ]);
        // Akun lain memakai email tujuan sesudah tautan dibuat.
        User::factory()->create(['email' => 'tujuan@lampungcare.local']);

        $this->loginSebagai($utama);
        $this->get($tautan)->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error', 'Email baru tidak bisa dipakai (sudah sama dengan email saat ini atau sudah dipakai akun lain). Minta ganti email lagi bila perlu.');
        $this->assertSame('admin@lampungcare.local', $utama->fresh()->email);
    }

    // r09 -----------------------------------------------------------
    public function test_r09_token_versi_laporan_wajib_dan_audit_field(): void
    {
        $this->loginSebagai($this->adminUtama());
        $report = $this->createReport(['status' => Report::STATUS_ADMIN, 'kronologi' => 'Kronologi awal.']);
        $payload = [
            'status' => Report::STATUS_ADMIN,
            'urgency' => 'sedang',
            'kronologi' => 'Kronologi baru admin.',
        ];

        // Tanpa token ditolak.
        $this->put(route('admin.reports.update', $report), $payload)
            ->assertSessionHas('error');
        $this->assertSame('Kronologi awal.', $report->fresh()->kronologi);

        // Token basi ditolak.
        $tokenBasi = AdminController::versiLaporan($report->fresh());
        $report->forceFill(['kronologi' => 'Diubah admin lain.'])->save();
        $this->put(route('admin.reports.update', $report), $payload + ['versi_laporan' => $tokenBasi])
            ->assertSessionHas('error');
        $this->assertSame('Diubah admin lain.', $report->fresh()->kronologi);

        // Token segar lolos + audit menyebut field berubah.
        $this->put(route('admin.reports.update', $report), $payload + [
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Kronologi baru admin.', $report->fresh()->kronologi);
        $audit = AdminAuditLog::where('aksi', 'ubah_laporan')->latest('id')->firstOrFail();
        $this->assertStringContainsString('field berubah: kronologi', $audit->detail);

        // Hint form edit tidak basi lagi.
        $this->get(route('admin.reports.edit', $report))->assertOk()
            ->assertSee('catatan tanpa perubahan lain tidak disimpan')
            ->assertDontSee('tetap tersimpan sebagai entri riwayat meski status tidak berubah')
            ->assertSee('name="versi_laporan"', false);
    }

    // r11 -----------------------------------------------------------
    public function test_r11_filter_snapshot_audit_dan_pelaku_timeline(): void
    {
        $moderator = $this->buatStaf(User::PERAN_MODERATOR, 'Moderator Pergi', 'pergi@lampungcare.local');
        AdminAuditLog::catat($moderator->id, 'ubah_laporan', 'LC-TEST → Menunggu Admin');
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        ReportStatusHistory::create([
            'report_id' => $report->id,
            'status' => Report::STATUS_ADMIN,
            'note' => 'Diperiksa moderator.',
            'admin_id' => $moderator->id,
        ]);
        $moderator->delete();

        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.audit-log'))->assertOk()
            ->assertSee('Moderator Pergi (akun terhapus)');
        $this->get(route('admin.audit-log', ['admin_id' => 'snapshot:pergi@lampungcare.local']))
            ->assertOk()->assertSee('LC-TEST');
        $this->get(route('admin.reports.show', $report))->assertOk()
            ->assertSee('oleh Moderator Pergi');
        $this->get(route('admin.reports.edit', $report))->assertOk()
            ->assertSee('oleh Moderator Pergi');
    }

    // r16 -----------------------------------------------------------
    public function test_r16_alasan_return_race_min10_dan_alasan_tolak_di_audit(): void
    {
        $utama = $this->adminUtama();
        $this->loginSebagai($utama);
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        // Binding basi menunggu_admin, baris segar diteruskan,
        // alasan pendek -> ditolak di jalur transisi.
        $basi = clone $report;
        $basi->forceFill(['status' => Report::STATUS_ADMIN]);
        $request = Request::create('/', 'POST', ['alasan' => 'abc']);
        $respons = app(AdminController::class)->returnReport($basi, $request);
        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);
        $this->assertStringContainsString('minimal 10 karakter', session('error') ?? '');

        // Alasan tolak masuk audit.
        $baru = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->post(route('admin.reports.reject', $baru), [
            'alasan' => 'Laporan duplikat dan tidak terbukti.',
        ])->assertRedirect();
        $audit = AdminAuditLog::where('aksi', 'tolak_laporan')->latest('id')->firstOrFail();
        $this->assertStringContainsString('alasan: Laporan duplikat dan tidak terbukti.', $audit->detail);
    }

    // r17 -----------------------------------------------------------
    public function test_r17_pengaturan_must_change_dan_error_tidak_dobel(): void
    {
        $staf = $this->buatStaf(User::PERAN_MODERATOR);
        $staf->must_change_password = true;
        $staf->save();
        $this->loginSebagai($staf->fresh());
        $this->get(route('admin.settings'))->assertOk()
            ->assertSee('ganti kata sandi')
            ->assertSee('Simpan Kata Sandi')
            ->assertDontSee('Simpan Nama')
            ->assertDontSee('Kirim Tautan Konfirmasi')
            ->assertDontSee('Simpan Warna Aksen');

        // Error nama tampil sekali (di field, bukan daftar global).
        $this->loginSebagai($this->adminUtama());
        $konten = $this->followingRedirects()
            ->from(route('admin.settings'))
            ->post(route('admin.settings.name'), ['name' => 'A'])
            ->assertOk()->getContent();
        $this->assertSame(1, substr_count($konten, 'Nama minimal 2 karakter.'));

        // Note selesai menyebut peran petugas.
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $diteruskan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->loginSebagai($petugas);
        $this->post(route('admin.reports.complete', $diteruskan))->assertRedirect();
        $this->assertDatabaseHas('report_status_histories', [
            'report_id' => $diteruskan->id,
            'note' => 'Ditandai selesai oleh Petugas Lapangan',
        ]);
    }

    // r18 -----------------------------------------------------------
    public function test_r18_token_cerita_pengumuman_wajib(): void
    {
        $this->loginSebagai($this->adminUtama());
        $story = Story::create([
            'title' => 'Cerita Awal',
            'body' => str_repeat('Isi cerita awal yang cukup panjang. ', 3),
        ]);
        $this->put(route('admin.stories.update', $story), [
            'title' => 'Cerita Tanpa Token',
            'body' => str_repeat('Isi cerita tanpa token yang panjang. ', 3),
        ])->assertSessionHas('error');
        $this->assertSame('Cerita Awal', $story->fresh()->title);

        $pengumuman = Pengumuman::create(['title' => 'Info Awal', 'body' => 'Isi awal.', 'is_active' => false]);
        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'title' => 'Info Tanpa Token', 'body' => 'Isi baru.',
        ])->assertSessionHas('error');
        $this->assertSame('Info Awal', $pengumuman->fresh()->title);

        $tokenBasi = AdminController::versiPengumuman($pengumuman->fresh());
        $pengumuman->update(['title' => 'Info Admin Lain']);
        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'title' => 'Info Timpaan', 'body' => 'Isi baru.',
            'versi_pengumuman' => $tokenBasi,
        ])->assertSessionHas('error');
        $this->assertSame('Info Admin Lain', $pengumuman->fresh()->title);

        $this->put(route('admin.pengumuman.update', $pengumuman), [
            'title' => 'Info Segar', 'body' => 'Isi baru.',
            'versi_pengumuman' => AdminController::versiPengumuman($pengumuman->fresh()),
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Info Segar', $pengumuman->fresh()->title);
    }

    // r19 -----------------------------------------------------------
    public function test_r19_nama_staf_duplikat_dua_arah(): void
    {
        $moderator = $this->buatStaf(User::PERAN_MODERATOR, 'Nama Moderator', 'mod-nama@lampungcare.local');

        // Admin Utama tidak boleh memakai nama staf.
        $this->loginSebagai($this->adminUtama());
        $this->post(route('admin.settings.name'), ['name' => 'nama  moderator'])
            ->assertSessionHasErrors('name');

        // Staf tidak boleh memakai nama staf lain / Admin Utama.
        $petugas = $this->buatStaf(User::PERAN_PETUGAS, 'Nama Petugas', 'pet-nama@lampungcare.local');
        $this->loginSebagai($petugas);
        $this->post(route('admin.settings.name'), ['name' => 'Nama Moderator'])
            ->assertSessionHasErrors('name');
        $this->post(route('admin.settings.name'), ['name' => $this->adminUtama()->name])
            ->assertSessionHasErrors('name');

        // Buat staf dengan nama duplikat ditolak.
        $this->loginSebagai($this->adminUtama());
        $this->post(route('admin.admins.store'), [
            'name' => 'Nama Moderator',
            'email' => 'baru-nama@lampungcare.local',
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'peran' => User::PERAN_PENGAMAT,
            'current_password' => self::SANDI_UTAMA,
        ])->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users', ['email' => 'baru-nama@lampungcare.local']);

        // Ganti nama sah + audit tercatat (transaksional).
        $this->loginSebagai($moderator);
        $this->post(route('admin.settings.name'), ['name' => 'Moderator Baru'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Moderator Baru', $moderator->fresh()->name);
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ubah_nama_admin',
            'detail' => 'Nama Moderator → Moderator Baru',
        ]);
    }

    // r20 -----------------------------------------------------------
    public function test_r20_menumpuk_tertua_dulu_dan_aspirasi_saring(): void
    {
        $lama = $this->createReport(['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk paling lama']);
        $lama->forceFill(['created_at' => now()->subDays(20)])->save();
        $baru = $this->createReport(['status' => Report::STATUS_ADMIN, 'title' => 'Menumpuk lebih baru']);
        $baru->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->loginSebagai($this->adminUtama());
        $this->get(route('admin.reports.index', ['menumpuk' => 1]))->assertOk()
            ->assertSeeInOrder([$lama->tracking_code, $baru->tracking_code]);

        $aktif = $this->createReport([
            'status' => Report::STATUS_TERUSKAN, 'aspirasi' => 'Aspirasi aktif warga.',
            'title' => 'Aspirasi Aktif Judul',
        ]);
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN, 'aspirasi' => 'Aspirasi demo.',
            'title' => 'Aspirasi Demo Judul', 'is_demo' => true,
        ]);
        $this->createReport([
            'status' => Report::STATUS_TOLAK, 'aspirasi' => 'Aspirasi ditolak.',
            'title' => 'Aspirasi Ditolak Judul',
        ]);
        // ZIP #128: aspirasi demo ikut tampil berlabel DATA DEMO.
        $this->get(route('admin.aspirations.index'))->assertOk()
            ->assertSee('Aspirasi aktif warga.')
            ->assertSee('Aspirasi demo.')
            ->assertSee('DATA DEMO')
            ->assertDontSee('Aspirasi ditolak.');
    }
}
