<?php

namespace Tests\Feature;

use App\Models\Report;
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
 * ZIP #96 (permintaan user 8 Des 16:45): tanda antrean menu
 * Laporan dasbor. Dulu badge/toast hanya menghitung baru_masuk,
 * padahal Agen AI memproses laporan dalam hitungan detik ke
 * menunggu_admin — tanda hilang sebelum terlihat, admin harus cek
 * manual ("ribet"). Kini badge sidebar, chip dasbor, toast, dan
 * bunyi notifikasi mengikuti definisi ANTREAN menunggu tindakan
 * admin (baru_masuk + diperiksa_ai + menunggu_admin, non-demo,
 * tidak tersembunyi) dan bertahan sampai laporan
 * diteruskan/ditolak. Petugas Lapangan (cakupan diteruskan/
 * selesai) tidak dibunyikan antrean pemeriksaan.
 *
 * JS polling tidak bisa dites di phpunit — yang dikunci adalah
 * kontrak server yang dipakai JS: hitungan 'antrean' + daftar
 * 'terbaru' berisi laporan antrean (termasuk yang sudah
 * menunggu_admin), sehingga id baru tetap terdeteksi dan
 * toast/bunyi terpicu saat antrean bertambah.
 */
class BadgeAntreanTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'StafBaru#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'staf-'.$peran.'@lampungcare.local',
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
        // +5 detik: stempel login tidak boleh lebih tua dari
        // password_changed_at staf yang baru dibuat di tes yang sama
        // (gate H12-M6 di EnsureAdmin).
        $this->withSession(['admin_login_at' => now()->addSeconds(5)->timestamp]);
    }

    public function test_badge_menghitung_seluruh_antrean_bukan_hanya_baru_masuk(): void
    {
        $this->createReport(['status' => Report::STATUS_BARU]);
        $this->createReport(['status' => Report::STATUS_AI]);
        $this->createReport(['status' => Report::STATUS_ADMIN]);
        // Di luar antrean: sudah ditindaklanjuti/ditolak/selesai.
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $this->createReport(['status' => Report::STATUS_TOLAK]);
        $this->createReport(['status' => Report::STATUS_SELESAI]);
        // Demo + tersembunyi tidak ikut (H16-r11 + H19-M5).
        $this->createReport(['status' => Report::STATUS_ADMIN, 'is_demo' => true]);
        $tersembunyi = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $tersembunyi->forceFill(['is_hidden' => true])->save();

        $this->assertSame(3, Report::hitungBadgeAntrean());

        $this->loginAdmin();
        $this->get('/admin')->assertOk()
            ->assertViewHas('badgeBaru', 3)
            ->assertSee('data-count="3"', false)
            ->assertSee('3 laporan menunggu pemeriksaan')
            ->assertSee('Lihat antrean');

        $data = $this->getJson(route('admin.notifikasi-baru'))->assertOk()->json();
        $this->assertSame(3, $data['antrean']);
        $this->assertCount(3, $data['terbaru']);
    }

    public function test_tanda_bertahan_sesudah_ai_memproses_dan_hilang_sesudah_diteruskan(): void
    {
        // Skenario laporan user: warga melapor, Agen AI langsung
        // memprosesnya ke menunggu_admin sebelum admin membuka
        // dasbor — tanda HARUS tetap ada.
        $laporan = $this->createReport(['status' => Report::STATUS_ADMIN, 'title' => 'Jalan berlubang besar']);
        $this->loginAdmin();

        $data = $this->getJson(route('admin.notifikasi-baru'))->assertOk()->json();
        $this->assertSame(1, $data['antrean']);
        // Id laporan ada di 'terbaru' → JS mendeteksinya sebagai
        // laporan baru dan membunyikan toast + suara.
        $this->assertSame($laporan->public_id, $data['terbaru'][0]['public_id']);

        $this->get('/admin')->assertOk()->assertSee('data-count="1"', false);

        // Sesudah diteruskan, tanda hilang.
        $laporan->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $data = $this->getJson(route('admin.notifikasi-baru'))->assertOk()->json();
        $this->assertSame(0, $data['antrean']);
        $this->assertSame([], $data['terbaru']);
        $this->get('/admin')->assertOk()
            ->assertSee('data-count="0"', false)
            ->assertSee('Tidak ada laporan yang menunggu pemeriksaan.');
    }

    public function test_petugas_lapangan_tidak_dibunyikan_antrean_pemeriksaan(): void
    {
        $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->createReport(['status' => Report::STATUS_BARU]);

        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $this->assertFalse($petugas->boleh('laporan.antrean'));
        $this->loginSebagai($petugas);

        // Endpoint: hitungan 0 + daftar kosong (toast/bunyi diam).
        $this->getJson(route('admin.notifikasi-baru'))->assertOk()
            ->assertJsonPath('antrean', 0)
            ->assertJsonPath('terbaru', []);

        // Dasbor: badge 0 dan chip antrean tidak dirender.
        $this->get('/admin')->assertOk()
            ->assertViewHas('badgeBaru', 0)
            ->assertSee('data-count="0"', false)
            ->assertDontSee('id="lc-baru-chip"', false)
            ->assertDontSee('laporan menunggu pemeriksaan');
    }

    public function test_moderator_tetap_melihat_tanda_antrean(): void
    {
        $this->createReport(['status' => Report::STATUS_ADMIN]);

        $staf = $this->buatStaf(User::PERAN_MODERATOR);
        $this->assertTrue($staf->boleh('laporan.antrean'));
        $this->loginSebagai($staf);

        $this->getJson(route('admin.notifikasi-baru'))->assertOk()
            ->assertJsonPath('antrean', 1);
        $this->get('/admin')->assertOk()
            ->assertSee('data-count="1"', false)
            ->assertSee('1 laporan menunggu pemeriksaan');
    }

    public function test_pengamat_tetap_melihat_tanda_antrean(): void
    {
        $this->createReport(['status' => Report::STATUS_ADMIN]);

        $staf = $this->buatStaf(User::PERAN_PENGAMAT);
        $this->assertTrue($staf->boleh('laporan.antrean'));
        $this->loginSebagai($staf);

        $this->getJson(route('admin.notifikasi-baru'))->assertOk()
            ->assertJsonPath('antrean', 1);
        $this->get('/admin')->assertOk()
            ->assertSee('data-count="1"', false)
            ->assertSee('1 laporan menunggu pemeriksaan');
    }
}
