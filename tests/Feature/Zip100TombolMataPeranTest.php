<?php

namespace Tests\Feature;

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
 * ZIP #100 — TOMBOL MATA + KOLOM PERAN (laporan user 8–9 Des;
 * item ZIP #93/#94 tidak terbukti di laptop user):
 *
 * 1. Tombol mata (.toggle-pw + data-target, handler generik
 *    admin.js) di SEMUA kolom kata sandi dasbor: ekspor CSV,
 *    hapus permanen tab Tersembunyi, hapus permanen detail,
 *    hapus Kelola Cerita, hapus Kelola Pengumuman, ubah peran +
 *    hapus admin di tabel Kelola Admin, form Buat Admin Baru,
 *    Pengaturan. Setiap input password dasbor punya pasangan
 *    tombol mata dengan data-target = id inputnya.
 * 2. Form Buat Admin Baru memuat kolom "Peran" (select
 *    #admin_peran) dengan 4 opsi Admin/Moderator/Petugas
 *    Lapangan/Pengamat untuk Admin Utama; membuat admin
 *    berperan Moderator tersimpan sebagai moderator dan
 *    aksesnya terbatas sesuai peran (tidak bisa hapus
 *    permanen / Kelola Admin).
 *
 * Verifikasi render: HTML halaman hasil GET sebagai Admin Utama.
 */
class Zip100TombolMataPeranTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI_UTAMA = 'AdminUtama#2026Kuat';

    private const SANDI_BARU = 'StafBaru#2026Kuat';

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

    private function loginSebagai(User $user): void
    {
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    /** Setiap input password di HTML punya tombol mata ber-data-target id-nya. */
    private function assertSemuaPasswordPunyaMata(string $html, string $halaman): void
    {
        preg_match_all('/<input[^>]*type="password"[^>]*>/', $html, $inputs);
        $this->assertNotEmpty($inputs[0], "Tidak ada kolom kata sandi di {$halaman}");

        foreach ($inputs[0] as $input) {
            $this->assertMatchesRegularExpression('/id="([^"]+)"/', $input, "Kolom kata sandi tanpa id di {$halaman}: {$input}");
            preg_match('/id="([^"]+)"/', $input, $m);
            $this->assertStringContainsString(
                'class="toggle-pw" data-target="'.$m[1].'"',
                $html,
                "Kolom kata sandi #{$m[1]} di {$halaman} tidak punya tombol mata"
            );
        }
    }

    public function test_kelola_admin_memuat_kolom_peran_empat_opsi_dan_tombol_mata(): void
    {
        // Staf lain supaya baris tabel (ubah peran + hapus) ikut ter-render.
        $staf = new User([
            'name' => 'Staf Lama',
            'email' => 'staf-lama@lampungcare.local',
            'password' => Hash::make(self::SANDI_BARU),
        ]);
        $staf->role = 'admin';
        $staf->peran = User::PERAN_ADMIN;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->loginSebagai($this->adminUtama());

        $html = $this->get(route('admin.admins.index'))
            ->assertOk()
            ->assertSee('Buat Akun Staf Baru')
            ->assertSee('for="admin_peran"', false)
            ->assertSee('id="admin_peran" name="peran"', false)
            ->assertSee('<option value="admin"', false)
            ->assertSee('<option value="moderator"', false)
            ->assertSee('<option value="petugas_lapangan"', false)
            ->assertSee('<option value="pengamat"', false)
            ->assertSee('>Admin<', false)
            ->assertSee('>Moderator<', false)
            ->assertSee('>Petugas Lapangan<', false)
            ->assertSee('>Pengamat<', false)
            ->getContent();

        // Mata: form buat (3) + ubah peran + hapus admin di tabel.
        $this->assertSemuaPasswordPunyaMata($html, 'Kelola Admin');
        $this->assertStringContainsString('data-target="ubah-peran-password-'.$staf->id.'"', $html);
        $this->assertStringContainsString('data-target="hapus-admin-password-'.$staf->id.'"', $html);
    }

    public function test_buat_admin_moderator_tersimpan_dan_aksesnya_terbatas(): void
    {
        $this->loginSebagai($this->adminUtama());

        $this->post(route('admin.admins.store'), [
            'name' => 'Moderator Baru',
            'email' => 'moderator-baru@lampungcare.local',
            'peran' => User::PERAN_MODERATOR,
            'password' => self::SANDI_BARU,
            'password_confirmation' => self::SANDI_BARU,
            'current_password' => self::SANDI_UTAMA,
        ])->assertRedirect();

        $mod = User::where('email', 'moderator-baru@lampungcare.local')->first();
        $this->assertNotNull($mod);
        $this->assertSame(User::PERAN_MODERATOR, $mod->peran);
        $this->assertSame('Moderator', $mod->labelPeran());
        $this->assertFalse($mod->boleh('laporan.hapus'));

        // Akses terbatas beneran: Kelola Admin tertutup untuk moderator.
        $mod->forceFill(['must_change_password' => false])->save();
        // Sesi baru untuk moderator (sesi Admin Utama dibuang dulu
        // supaya stempel login admin tidak ikut terbawa).
        $this->flushSession();
        $this->loginSebagai($mod->fresh());
        $this->get(route('admin.admins.index'))->assertForbidden();
    }

    public function test_tombol_mata_di_tersembunyi_detail_cerita_pengumuman_dan_ekspor(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_SELESAI]);
        $report->forceFill(['is_hidden' => true])->save();

        $story = Story::create([
            'title' => 'Cerita warga tentang jalan rusak',
            'body' => str_repeat('Isi cerita warga tentang jalan rusak di desa. ', 5),
            'author_name' => 'Warga',
            'published_at' => now(),
        ]);

        $pengumuman = Pengumuman::create([
            'title' => 'Pengumuman uji',
            'body' => 'Isi pengumuman uji.',
            'is_active' => true,
        ]);

        $this->loginSebagai($this->adminUtama());

        // Daftar laporan: mata ekspor CSV.
        $html = $this->get(route('admin.reports.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-target="ekspor_current_password"', $html);
        $this->assertSemuaPasswordPunyaMata($html, 'Daftar Laporan');

        // Tab Tersembunyi: mata hapus permanen per laporan.
        $html = $this->get(route('admin.reports.index', ['hidden' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('data-target="hapus-password-'.$report->id.'"', $html);
        $this->assertSemuaPasswordPunyaMata($html, 'Tab Tersembunyi');

        // Panel detail: mata hapus permanen.
        $html = $this->get(route('admin.reports.show', ['report' => $report->id]))->assertOk()->getContent();
        $this->assertStringContainsString('data-target="hapus_current_password"', $html);
        $this->assertSemuaPasswordPunyaMata($html, 'Detail Laporan');

        // Kelola Cerita: mata hapus per cerita.
        $html = $this->get(route('admin.stories.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-target="hapus-cerita-password-'.$story->id.'"', $html);
        $this->assertSemuaPasswordPunyaMata($html, 'Kelola Cerita');

        // Kelola Pengumuman: mata hapus per pengumuman.
        $html = $this->get(route('admin.pengumuman.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-target="hapus-pengumuman-password-'.$pengumuman->id.'"', $html);
        $this->assertSemuaPasswordPunyaMata($html, 'Kelola Pengumuman');

        // Pengaturan: mata yang sudah ada tetap utuh.
        $html = $this->get(route('admin.settings'))->assertOk()->getContent();
        $this->assertSemuaPasswordPunyaMata($html, 'Pengaturan');
    }

    public function test_handler_mata_generik_ada_di_admin_js_dan_css_bundle(): void
    {
        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("closest('.toggle-pw')", $js);
        $this->assertStringContainsString("input.type = show ? 'text' : 'password'", $js);

        $css = file_get_contents(public_path('css/app.css'));
        $this->assertStringContainsString('.pw-wrap>.toggle-pw{position:absolute', $css);
        $this->assertStringContainsString('.pw-wrap--inline{display:inline-block;width:220px', $css);
    }
}
