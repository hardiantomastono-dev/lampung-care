<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Models\Village;
use App\Services\PeringatanPola;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #123: peringatan pola di dashboard admin.
 *
 * - Kategori+wilayah yang sama berulang (>=3 dalam 7 hari,
 *   ambang bisa diatur) memunculkan peringatan bahasa manusia +
 *   tautan daftar laporan terkait.
 * - Di bawah ambang / di luar rentang / beda desa: tidak muncul.
 * - Demo, ditolak, tersembunyi tidak dihitung (tidak dicampur).
 * - Hanya peran kelola laporan; publik tidak melihatnya; data
 *   pelapor tidak bocor; status laporan tidak berubah.
 */
class Zip123PeringatanPolaTest extends TestCase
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
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'staf-'.$peran.'@lampungcare.local',
            'password' => Hash::make('admin123'),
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
        // Ganti staf di tengah tes: sesi lama membawa hash kata
        // sandi staf sebelumnya (AuthenticateSession menendang).
        $this->flushSession();
        $this->actingAs($user, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    /** Laporan sekategori+sekecamatan+sedesa (default fixture). */
    private function laporanPola(array $overrides = [], ?int $hariLalu = null): Report
    {
        $report = $this->createReport(array_merge([
            'reporter_name' => 'Pelapor Rahasia Pola',
            'reporter_wa' => '089911122233',
        ], $overrides));

        if ($hariLalu !== null) {
            $report->forceFill([
                'created_at' => now()->subDays($hariLalu),
                'updated_at' => now()->subDays($hariLalu),
            ])->save();
        }

        return $report->fresh();
    }

    private function buatPolaTiga(): array
    {
        return [
            $this->laporanPola(['title' => 'Pola satu jalan berlubang', 'status' => Report::STATUS_ADMIN]),
            $this->laporanPola(['title' => 'Pola dua jalan berlubang', 'status' => Report::STATUS_TERUSKAN]),
            $this->laporanPola(['title' => 'Pola tiga jalan berlubang', 'status' => Report::STATUS_BARU]),
        ];
    }

    public function test_pola_terdeteksi_di_dashboard_dengan_tautan_terkait(): void
    {
        $laporan = $this->buatPolaTiga();
        $statusAwal = collect($laporan)->mapWithKeys(fn ($r) => [$r->id => $r->status]);

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Peringatan Pola Laporan')
            ->assertSee('3 laporan kategori '.$this->category->name)
            ->assertSee('Desa '.$this->village->name)
            ->assertSee('Kecamatan '.$this->district->name)
            ->assertSee('dalam 7 hari terakhir')
            ->assertSee('Lihat laporan terkait')
            ->assertSee('category_id='.$this->category->id, false)
            ->assertSee('district_id='.$this->district->id, false)
            ->assertSee('village_id='.$this->village->id, false)
            ->assertDontSee('089911122233');

        // Data pribadi pelapor tidak ikut data peringatan pola
        // (nama pelapor memang tampil di daftar laporan dashboard
        // untuk peran kelola — itu bukan dari panel pola).
        $dataPola = json_encode(PeringatanPola::deteksi());
        $this->assertStringNotContainsString('Pelapor Rahasia Pola', $dataPola);
        $this->assertStringNotContainsString('089911122233', $dataPola);

        // Peringatan murni: status tidak berubah sesudah dibuka.
        foreach ($statusAwal as $id => $status) {
            $this->assertSame($status, Report::find($id)->status);
        }
    }

    public function test_di_bawah_ambang_dan_di_luar_rentang_tidak_muncul(): void
    {
        // 2 laporan baru sedesa (di bawah ambang 3) + 1 laporan
        // sedesa 8 hari lalu (di luar rentang 7 hari) + 1 laporan
        // baru desa lain sekecamatan (kelompok berbeda).
        $this->laporanPola(['title' => 'Baru satu']);
        $this->laporanPola(['title' => 'Baru dua']);
        $this->laporanPola(['title' => 'Lama delapan hari'], hariLalu: 8);
        $desaLain = Village::where('district_id', $this->district->id)
            ->where('id', '!=', $this->village->id)->first();
        $this->assertNotNull($desaLain);
        $this->laporanPola(['title' => 'Desa lain', 'village_id' => $desaLain->id]);

        $this->assertSame([], PeringatanPola::deteksi()['pola']);

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Peringatan Pola Laporan');
    }

    public function test_demo_ditolak_dan_tersembunyi_tidak_dihitung(): void
    {
        // 2 asli + demo + ditolak + tersembunyi, semua sekelompok:
        // yang dihitung hanya 2 asli, di bawah ambang.
        $this->laporanPola(['title' => 'Asli satu']);
        $this->laporanPola(['title' => 'Asli dua']);
        $this->laporanPola(['title' => 'Contoh demo pola', 'is_demo' => true]);
        $this->laporanPola(['title' => 'Ditolak pola', 'status' => Report::STATUS_TOLAK]);
        $this->laporanPola(['title' => 'Tersembunyi pola', 'is_hidden' => true]);

        $this->assertSame([], PeringatanPola::deteksi()['pola']);

        $this->loginAdmin();
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Peringatan Pola Laporan');
    }

    public function test_publik_tidak_melihat_peringatan_pola(): void
    {
        $laporan = $this->buatPolaTiga();

        // Tamu tidak bisa membuka dashboard admin.
        $this->get(route('admin.dashboard'))->assertRedirect();

        // Warga login di permukaan publik tidak melihat peringatan
        // internal maupun kata peringatan pola.
        $this->masukSebagaiWarga();
        foreach ([
            route('home'),
            route('track.show', ['kode' => $laporan[0]->tracking_code]),
            route('reports.show', ['public_id' => $laporan[1]->public_id]),
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('Peringatan Pola')
                ->assertDontSee('Lihat laporan terkait');
        }
    }

    public function test_hanya_peran_kelola_laporan_yang_melihat(): void
    {
        $this->buatPolaTiga();

        // Moderator (kelola laporan) melihat peringatan.
        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Peringatan Pola Laporan');

        // Pengamat dan Petugas Lapangan tidak menerima peringatan.
        foreach ([User::PERAN_PENGAMAT, User::PERAN_PETUGAS] as $peran) {
            $this->loginSebagai($this->buatStaf($peran));
            $this->get(route('admin.dashboard'))
                ->assertOk()
                ->assertDontSee('Peringatan Pola Laporan')
                ->assertDontSee('Lihat laporan terkait');
        }
    }

    public function test_ambang_bisa_diatur_dan_tercatat_audit(): void
    {
        $this->buatPolaTiga();
        $this->loginAdmin();

        // Naikkan ambang ke 5: pola 3 laporan tidak lagi muncul.
        $this->post(route('admin.settings.peringatan-pola'), [
            'pola_ambang' => 5,
            'pola_hari' => 7,
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(5, PeringatanPola::ambang());
        $this->assertTrue(AdminAuditLog::where('aksi', 'ubah_peringatan_pola')->exists());

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Peringatan Pola Laporan');

        // Nilai tidak sah ditolak, ambang tidak berubah.
        $this->post(route('admin.settings.peringatan-pola'), [
            'pola_ambang' => 1,
            'pola_hari' => 7,
        ])->assertSessionHasErrors('pola_ambang');
        $this->assertSame(5, PeringatanPola::ambang());

        // Moderator tidak boleh mengatur ambang (pengaturan situs).
        $this->loginSebagai($this->buatStaf(User::PERAN_MODERATOR));
        $this->post(route('admin.settings.peringatan-pola'), [
            'pola_ambang' => 3,
            'pola_hari' => 7,
        ])->assertForbidden();
        $this->assertSame(5, PeringatanPola::ambang());
    }

    public function test_tautan_terkait_membuka_daftar_yang_tepat(): void
    {
        $this->buatPolaTiga();
        $desaLain = Village::where('district_id', $this->district->id)
            ->where('id', '!=', $this->village->id)->first();
        $this->laporanPola(['title' => 'Judul desa lain bukan pola', 'village_id' => $desaLain->id]);

        $this->loginAdmin();
        $this->get(route('admin.reports.index', [
            'category_id' => $this->category->id,
            'district_id' => $this->district->id,
            'village_id' => $this->village->id,
        ]))
            ->assertOk()
            ->assertSee('Pola satu jalan berlubang')
            ->assertSee('Pola dua jalan berlubang')
            ->assertSee('Pola tiga jalan berlubang')
            ->assertDontSee('Judul desa lain bukan pola');
    }
}
