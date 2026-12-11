<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;

use App\Models\AdminAuditLog;
use App\Models\Institution;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Peran admin membatasi akses beneran (ZIP #94, disetujui user
 * 8 Des 18:58 opsi 1): Admin Utama akses penuh + Kelola Admin;
 * Admin operasional penuh minus Kelola Admin; Moderator memeriksa
 * laporan/cerita (setujui/tolak/teruskan/sembunyikan/terbitkan)
 * tanpa hapus permanen & tanpa pengumuman/pengaturan situs;
 * Petugas Lapangan hanya laporan diteruskan → selesai; Pengamat
 * read-only termasuk Riwayat Audit. Penegakan server-side:
 * akses URL langsung di luar peran = 403 dan data tidak berubah.
 */
class PeranAdminTest extends TestCase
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

        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make(self::SANDI_UTAMA)]);
    }

    private function adminUtama(): User
    {
        return User::where('email', 'admin@lampungcare.local')->first();
    }

    private function buatStaf(string $peran, ?string $email = null): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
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
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function laporan(string $status): Report
    {
        return $this->createReport(['status' => $status]);
    }

    public function test_admin_lama_tanpa_peran_tetap_admin_penuh_dan_warga_bukan_staf(): void
    {
        // H20-r01 (fail-closed): peran null/tidak dikenal = Pengamat
        // paling terbatas, BUKAN Admin penuh.
        $lama = $this->buatStaf(User::PERAN_ADMIN, 'lama@lampungcare.local');
        $lama->peran = null;
        $lama->save();
        $this->assertSame(User::PERAN_PENGAMAT, $lama->fresh()->peranEfektif());
        $this->assertFalse($lama->fresh()->boleh('laporan.hapus'));
        $this->assertFalse($lama->fresh()->boleh('laporan.kelola'));

        // Admin Utama akses penuh apa pun nilai perannya.
        $utama = $this->adminUtama();
        $utama->peran = User::PERAN_PENGAMAT;
        $utama->save();
        $this->assertTrue($utama->fresh()->boleh('laporan.hapus'));
        $this->assertSame('Admin Utama', $utama->fresh()->labelPeran());

        // Warga: tidak ada peran staf, tidak boleh apa pun.
        $warga = User::factory()->create();
        $this->assertNull($warga->peranEfektif());
        $this->assertFalse($warga->boleh('laporan.kelola'));
    }

    public function test_moderator_periksa_laporan_tapi_tidak_hapus_selesai_pengumuman_pengaturan(): void
    {
        $moderator = $this->buatStaf(User::PERAN_MODERATOR);
        $this->loginSebagai($moderator);

        // Setujui/teruskan: menunggu_admin → diteruskan lolos.
        $menunggu = $this->laporan(Report::STATUS_ADMIN);
        $this->post(route('admin.reports.approve', $menunggu), [
            'dari_status' => Report::STATUS_ADMIN,
            'institution_id' => Institution::first()->id,
        ])->assertRedirect();
        $this->assertSame(Report::STATUS_TERUSKAN, $menunggu->fresh()->status);

        // Tolak lolos.
        $baru = $this->laporan(Report::STATUS_BARU);
        $this->post(route('admin.reports.reject', $baru), [
            'alasan' => 'Laporan tidak terbukti di lapangan.',
        ])->assertRedirect();
        $this->assertSame(Report::STATUS_TOLAK, $baru->fresh()->status);

        // Sembunyikan + tampilkan lagi lolos.
        $this->post(route('admin.reports.hide', $menunggu))->assertRedirect();
        $this->assertTrue((bool) $menunggu->fresh()->is_hidden);
        $this->post(route('admin.reports.unhide', $menunggu))->assertRedirect();
        $this->assertFalse((bool) $menunggu->fresh()->is_hidden);

        // Selesai: 403, status tidak berubah (tombol maupun form ubah).
        $this->post(route('admin.reports.complete', $menunggu))->assertForbidden();
        $this->assertSame(Report::STATUS_TERUSKAN, $menunggu->fresh()->status);
        $this->put(route('admin.reports.update', $menunggu), [
            'versi_laporan' => AdminController::versiLaporan($menunggu->fresh()),
            'status' => Report::STATUS_SELESAI,
            'urgency' => 'sedang',
            'title' => $menunggu->title,
            'description' => $menunggu->description,
            'category_id' => $menunggu->category_id,
            'district_id' => $menunggu->district_id,
            'village_id' => $menunggu->village_id,
            'note' => 'Sudah diperbaiki dinas terkait.',
        ])->assertForbidden();
        $this->assertSame(Report::STATUS_TERUSKAN, $menunggu->fresh()->status);

        // Hapus permanen: 403, laporan tetap ada.
        $this->delete(route('admin.reports.destroy', $menunggu), [
            'current_password' => self::SANDI,
        ])->assertForbidden();
        $this->assertDatabaseHas('reports', ['id' => $menunggu->id]);

        // Pengumuman: lihat boleh, ubah/buat 403.
        $pengumuman = Pengumuman::create(['title' => 'Info', 'body' => 'Isi info.', 'is_active' => true]);
        $this->get(route('admin.pengumuman.index'))->assertOk();
        $this->post(route('admin.pengumuman.store'), ['title' => 'Baru', 'body' => 'Isi.'])
            ->assertForbidden();
        $this->post(route('admin.pengumuman.deactivate', $pengumuman))->assertForbidden();
        $this->assertTrue((bool) $pengumuman->fresh()->is_active);
        $this->assertSame(1, Pengumuman::count());

        // Pengaturan situs (aksen/glass) 403; profil sendiri boleh.
        $this->post(route('admin.settings.accent'), ['accent_color' => '#123456'])
            ->assertForbidden();
        $this->post(route('admin.settings.glass-frost'), ['glass_frost' => 50])
            ->assertForbidden();
        $this->get(route('admin.settings'))->assertOk()->assertSee('Moderator');

        // Cerita: terbitkan/tarik boleh, buat/ubah/hapus 403.
        $cerita = Story::create(['title' => 'Cerita Warga', 'body' => 'Isi cerita warga.']);
        $this->get(route('admin.stories.index'))->assertOk();
        $this->post(route('admin.stories.publish', $cerita))->assertRedirect();
        $this->assertNotNull($cerita->fresh()->published_at);
        $this->post(route('admin.stories.unpublish', $cerita))->assertRedirect();
        $this->assertNull($cerita->fresh()->published_at);
        $this->get(route('admin.stories.create'))->assertForbidden();
        $this->post(route('admin.stories.store'), ['title' => 'Baru', 'body' => 'Isi.'])
            ->assertForbidden();
        $this->delete(route('admin.stories.destroy', $cerita), [
            'current_password' => self::SANDI,
        ])->assertForbidden();
        $this->assertDatabaseHas('stories', ['id' => $cerita->id]);

        // Audit + Kelola Admin: 403.
        $this->get(route('admin.audit-log'))->assertForbidden();
        $this->get(route('admin.admins.index'))->assertForbidden();

        // Ekspor CSV boleh untuk moderator (H20-M2: POST + kata sandi).
        $this->post(route('admin.reports.export'), ['current_password' => self::SANDI])->assertOk();
    }

    public function test_petugas_hanya_laporan_diteruskan_dan_selesai(): void
    {
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $diteruskan = $this->laporan(Report::STATUS_TERUSKAN);
        $menunggu = $this->laporan(Report::STATUS_ADMIN);
        $this->loginSebagai($petugas);

        // Daftar hanya memuat laporan diteruskan/selesai.
        $this->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee($diteruskan->tracking_code)
            ->assertDontSee($menunggu->tracking_code);
        $this->get(route('admin.reports.show', $diteruskan))->assertOk();
        $this->get(route('admin.reports.show', $menunggu))->assertForbidden();

        // Selesai lolos.
        $this->post(route('admin.reports.complete', $diteruskan))->assertRedirect();
        $this->assertSame(Report::STATUS_SELESAI, $diteruskan->fresh()->status);

        // Setujui/tolak/sembunyikan/hapus/ekspor: 403, data utuh.
        $this->post(route('admin.reports.approve', $menunggu), [
            'dari_status' => Report::STATUS_ADMIN,
            'institution_id' => Institution::first()->id,
        ])->assertForbidden();
        $this->post(route('admin.reports.reject', $menunggu), [
            'alasan' => 'Laporan tidak terbukti di lapangan.',
        ])->assertForbidden();
        $this->post(route('admin.reports.hide', $diteruskan))->assertForbidden();
        $this->delete(route('admin.reports.destroy', $diteruskan), [
            'current_password' => self::SANDI,
        ])->assertForbidden();
        $this->post(route('admin.reports.export'), ['current_password' => self::SANDI])->assertForbidden();
        $this->assertSame(Report::STATUS_ADMIN, $menunggu->fresh()->status);
        $this->assertDatabaseHas('reports', ['id' => $diteruskan->id]);

        // Di luar cakupan: aspirasi/peta/cerita/pengumuman/audit/
        // kelola admin/pengaturan situs = 403.
        $this->get(route('admin.aspirations.index'))->assertForbidden();
        $this->get(route('admin.map.index'))->assertForbidden();
        $this->get(route('admin.stories.index'))->assertForbidden();
        $this->get(route('admin.pengumuman.index'))->assertForbidden();
        $this->get(route('admin.audit-log'))->assertForbidden();
        $this->get(route('admin.admins.index'))->assertForbidden();
        $this->post(route('admin.settings.accent'), ['accent_color' => '#123456'])
            ->assertForbidden();

        // Profil sendiri tetap boleh.
        $this->get(route('admin.settings'))->assertOk()->assertSee('Petugas Lapangan');
        $this->get(route('admin.dashboard'))->assertOk();
    }

    public function test_pengamat_read_only_termasuk_audit(): void
    {
        $pengamat = $this->buatStaf(User::PERAN_PENGAMAT);
        $diteruskan = $this->laporan(Report::STATUS_TERUSKAN);
        $menunggu = $this->laporan(Report::STATUS_ADMIN);
        $cerita = Story::create(['title' => 'Cerita Warga', 'body' => 'Isi cerita warga.']);
        $pengumuman = Pengumuman::create(['title' => 'Info', 'body' => 'Isi info.', 'is_active' => true]);
        $this->loginSebagai($pengamat);

        // Semua halaman lihat boleh, termasuk Riwayat Audit.
        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('admin.reports.index'))->assertOk();
        $this->get(route('admin.reports.show', $menunggu))->assertOk();
        $this->get(route('admin.aspirations.index'))->assertOk();
        $this->get(route('admin.map.index'))->assertOk();
        $this->get(route('admin.stories.index'))->assertOk();
        $this->get(route('admin.pengumuman.index'))->assertOk();
        $this->get(route('admin.audit-log'))->assertOk();
        $this->get(route('admin.settings'))->assertOk()->assertSee('Pengamat');

        // Semua mutasi 403 dan data tidak berubah.
        $this->post(route('admin.reports.approve', $menunggu), [
            'dari_status' => Report::STATUS_ADMIN,
            'institution_id' => Institution::first()->id,
        ])->assertForbidden();
        $this->post(route('admin.reports.reject', $menunggu), [
            'alasan' => 'Laporan tidak terbukti di lapangan.',
        ])->assertForbidden();
        $this->post(route('admin.reports.complete', $diteruskan))->assertForbidden();
        $this->post(route('admin.reports.hide', $diteruskan))->assertForbidden();
        $this->delete(route('admin.reports.destroy', $diteruskan), [
            'current_password' => self::SANDI,
        ])->assertForbidden();
        $this->post(route('admin.reports.export'), ['current_password' => self::SANDI])->assertForbidden();
        $this->post(route('admin.stories.publish', $cerita))->assertForbidden();
        $this->post(route('admin.pengumuman.deactivate', $pengumuman))->assertForbidden();
        $this->post(route('admin.settings.accent'), ['accent_color' => '#123456'])
            ->assertForbidden();
        $this->get(route('admin.admins.index'))->assertForbidden();

        $this->assertSame(Report::STATUS_ADMIN, $menunggu->fresh()->status);
        $this->assertSame(Report::STATUS_TERUSKAN, $diteruskan->fresh()->status);
        $this->assertNull($cerita->fresh()->published_at);
        $this->assertTrue((bool) $pengumuman->fresh()->is_active);
    }

    public function test_admin_operasional_penuh_tapi_tanpa_kelola_admin(): void
    {
        $admin = $this->buatStaf(User::PERAN_ADMIN);
        $diteruskan = $this->laporan(Report::STATUS_TERUSKAN);
        $this->loginSebagai($admin);

        $this->post(route('admin.reports.complete', $diteruskan))->assertRedirect();
        $this->assertSame(Report::STATUS_SELESAI, $diteruskan->fresh()->status);
        $this->post(route('admin.pengumuman.store'), ['title' => 'Info Admin', 'body' => 'Isi.'])
            ->assertRedirect();
        $this->get(route('admin.audit-log'))->assertOk();
        $this->get(route('admin.admins.index'))->assertForbidden();
        $this->put(route('admin.admins.peran', $admin), [
            'peran' => User::PERAN_MODERATOR,
            'current_password' => self::SANDI,
        ])->assertForbidden();
        $this->assertSame(User::PERAN_ADMIN, $admin->fresh()->peran);
    }

    public function test_admin_utama_pilih_peran_saat_buat_dan_ubah_peran_dengan_konfirmasi(): void
    {
        $this->loginSebagai($this->adminUtama());

        // Buat staf dengan peran moderator: tercatat + audit ber-peran.
        $this->post(route('admin.admins.store'), [
            'name' => 'Mod Baru',
            'email' => 'modbaru@lampungcare.local',
            'peran' => User::PERAN_MODERATOR,
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'));
        $mod = User::where('email', 'modbaru@lampungcare.local')->first();
        $this->assertSame(User::PERAN_MODERATOR, $mod->peran);
        $this->assertDatabaseHas('admin_audit_logs', ['aksi' => 'buat_admin']);
        $this->assertStringContainsString(
            'peran Moderator',
            AdminAuditLog::where('aksi', 'buat_admin')->latest('id')->first()->detail
        );

        // Hunt 21 r18: tanpa field peran, default paling terbatas (Pengamat).
        $this->post(route('admin.admins.store'), [
            'name' => 'Admin Lama Jalur',
            'email' => 'adminlama@lampungcare.local',
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'));
        $this->assertSame(
            User::PERAN_PENGAMAT,
            User::where('email', 'adminlama@lampungcare.local')->first()->peran
        );

        // Peran tidak dikenal ditolak validasi.
        $this->post(route('admin.admins.store'), [
            'name' => 'Peran Aneh',
            'email' => 'aneh@lampungcare.local',
            'peran' => 'raja',
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
            'current_password' => self::SANDI_UTAMA,
        ])->assertSessionHasErrors('peran');
        $this->assertDatabaseMissing('users', ['email' => 'aneh@lampungcare.local']);

        // Ubah peran wajib konfirmasi kata sandi Admin Utama.
        $this->put(route('admin.admins.peran', $mod), [
            'peran' => User::PERAN_PENGAMAT,
            'current_password' => 'salah-total',
        ])->assertSessionHasErrors('current_password');
        $this->assertSame(User::PERAN_MODERATOR, $mod->fresh()->peran);

        $this->put(route('admin.admins.peran', $mod), [
            'peran' => User::PERAN_PENGAMAT,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'));
        $this->assertSame(User::PERAN_PENGAMAT, $mod->fresh()->peran);
        $this->assertStringContainsString(
            'Moderator → Pengamat',
            AdminAuditLog::where('aksi', 'ubah_peran_admin')->latest('id')->first()->detail
        );
        $this->assertSame('Ubah Peran Admin', AdminAuditLog::labelAksi('ubah_peran_admin'));

        // Peran Admin Utama tidak bisa diubah.
        $this->put(route('admin.admins.peran', $this->adminUtama()), [
            'peran' => User::PERAN_PENGAMAT,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('error');

        // Tabel Kelola Admin menampilkan peran.
        $this->get(route('admin.admins.index'))
            ->assertOk()
            ->assertSee('Pengamat')
            ->assertSee('Ubah Peran');
    }

    public function test_wajib_ganti_kata_sandi_berlaku_semua_peran(): void
    {
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $petugas->must_change_password = true;
        $petugas->save();
        $this->loginSebagai($petugas);

        // Dibatasi ke Pengaturan sampai kata sandi diganti (ZIP #92).
        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.settings'));
        $this->get(route('admin.settings'))->assertOk();
    }
}
