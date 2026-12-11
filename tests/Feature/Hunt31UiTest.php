<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Hunt Putaran 31 — B-r03 aksen penanda global + cache sesudah
 * commit, C-r02 kaki cetak ulang + hash audit tersembunyi,
 * C-r03 catatan "Belum disimpan", C-r04 satu hitung mundur,
 * C-r05 placeholder memuat desa. */
class Hunt31UiTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        Setting::flushCache();
    }

    private function loginStaf(): User
    {
        $staf = new User([
            'name' => 'Staf Hunt31',
            'email' => 'hunt31-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = User::PERAN_ADMIN;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    // --- B-r03: fetch basi lintas tab ditolak server ---

    public function test_aksen_fetch_basi_lintas_tab_ditolak_dan_basis_baru_diterima(): void
    {
        $this->loginStaf();

        // Tab B (basis generasi 0) simpan duluan.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'tab-b-g0', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);
        $this->assertSame(1, Setting::generasiAksen());

        // Fetch tab A yang dibuka sebelum simpan B (basis g0)
        // mendarat belakangan: ditolak, warna B utuh.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'tab-a-g0', 'urutan_aksen' => 1,
        ])->assertStatus(409)->assertJson(['ok' => false, 'accent_color' => '#2563EB']);
        $this->assertSame('#2563EB', Setting::accentColor());
        $this->assertSame(1, Setting::generasiAksen(), 'penolakan tidak menggerakkan generasi');

        // Basi tetapi warna sama persis: idempoten diterima.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'tab-a-g0', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);

        // Muat ulang (basis generasi terkini) diterima, dan klik
        // berikutnya dari sesi penyimpan terakhir tetap diterima
        // walau basisnya kini tertinggal generasinya sendiri.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#7C3AED', 'sesi_aksen' => 'tab-a2-g1', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#7C3AED']);
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#E67E22', 'sesi_aksen' => 'tab-a2-g1', 'urutan_aksen' => 2,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#E67E22']);

        // Urutan basi sesesi sama tetap ditolak (Hunt 30 utuh).
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2E8B74', 'sesi_aksen' => 'tab-a2-g1', 'urutan_aksen' => 1,
        ])->assertStatus(409)->assertJson(['ok' => false, 'accent_color' => '#E67E22']);
    }

    public function test_aksen_request_tanpa_urutan_menggerakkan_penanda_global_monoton(): void
    {
        $this->loginStaf();

        // Form lama tanpa sesi/urutan diterima (Hunt 30) DAN
        // menggerakkan generasi + cap waktu global.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2E8B74',
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2E8B74']);

        $penanda1 = (string) Setting::where('key', Setting::ACCENT_URUTAN_KEY)->value('value');
        $this->assertMatchesRegularExpression('/^v2\|\|0\|1\|\d+$/', $penanda1);

        // Fetch ber-basis lama sesudahnya tertolak.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'halaman-lama-g0', 'urutan_aksen' => 5,
        ])->assertStatus(409)->assertJson(['ok' => false, 'accent_color' => '#2E8B74']);

        // Simpan berikutnya: generasi + cap waktu monoton naik.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
        ])->assertOk();
        $penanda2 = (string) Setting::where('key', Setting::ACCENT_URUTAN_KEY)->value('value');
        [, , , $generasi2, $cap2] = explode('|', $penanda2);
        [, , , $generasi1, $cap1] = explode('|', $penanda1);
        $this->assertSame((int) $generasi1 + 1, (int) $generasi2);
        $this->assertGreaterThan((int) $cap1, (int) $cap2);
    }

    public function test_panel_aksen_mencetak_basis_generasi(): void
    {
        $this->loginStaf();
        $this->postJson('/admin/pengaturan/warna-aksen', ['accent_color' => '#2563EB'])->assertOk();

        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('-g'.Setting::generasiAksen().'"', false);
    }

    // --- B-r03: cache set() ditunda sampai sesudah commit ---

    public function test_cache_setting_tidak_memegang_nilai_baru_sesudah_rollback(): void
    {
        Setting::set(Setting::ACCENT_COLOR_KEY, '#111111');
        $this->assertSame('#111111', Setting::accentColor());

        DB::beginTransaction();
        Setting::set(Setting::ACCENT_COLOR_KEY, '#222222');
        // Di dalam transaksi yang sama nilai baru terbaca…
        $this->assertSame('#222222', Setting::accentColor());
        DB::rollBack();

        // …tetapi sesudah rollback cache tidak memegangnya lagi.
        $this->assertSame('#111111', Setting::accentColor());
        $this->assertSame(
            '#111111',
            Setting::where('key', Setting::ACCENT_COLOR_KEY)->value('value')
        );
    }

    // --- C-r02: hash percobaan cetak tersembunyi dari tampilan ---

    public function test_detail_audit_menyembunyikan_penanda_percobaan_cetak(): void
    {
        $hash = hash('sha256', 'token-uji');
        $log = new AdminAuditLog([
            'aksi' => 'cetak_surat_pengantar',
            'detail' => 'Mencetak surat pengantar laporan LC-1 [percobaan-cetak:'.$hash.']',
        ]);

        $tampil = $log->detailUntuk(null);
        $this->assertSame('Mencetak surat pengantar laporan LC-1', $tampil);
        $this->assertStringNotContainsString($hash, (string) $tampil);
        // Kolom detail database tetap utuh untuk idempotensi.
        $this->assertStringContainsString('[percobaan-cetak:'.$hash.']', $log->detail);

        $hanyaPenanda = new AdminAuditLog([
            'aksi' => 'cetak_surat_pengantar',
            'detail' => '[percobaan-cetak:'.$hash.']',
        ]);
        $this->assertNull($hanyaPenanda->detailUntuk(null));
    }

    // --- Kontrak JS/blade: C-r02, C-r03, C-r04, C-r05 ---

    public function test_kontrak_js_hunt31(): void
    {
        $app = file_get_contents(public_path('js/app.js'));
        $authPanel = file_get_contents(public_path('js/auth-panel.js'));
        $settings = file_get_contents(public_path('js/admin-settings.js'));
        $surat = file_get_contents(resource_path('views/admin/reports/surat-pengantar.blade.php'));

        // C-r03: warna bebas mengganti catatan jadi "Belum
        // disimpan"; konfirmasi basi memperbarui catatan/pratinjau
        // bila tidak ada pilihan lebih baru.
        $this->assertStringContainsString('catatBelumDisimpan', $settings);
        $this->assertStringContainsString('Belum disimpan — tekan Simpan Warna Aksen', $settings);
        $awalInput = strpos($settings, "input.addEventListener('input'");
        $this->assertNotFalse($awalInput);
        $this->assertStringContainsString('catatBelumDisimpan()', substr($settings, $awalInput, 900));
        $this->assertStringContainsString('urutan === urutanKlikAksen', $settings);
        $this->assertStringContainsString('Warna yang lebih baru sudah tersimpan', $settings);
        $this->assertStringContainsString('catatKonfirmasiBasi(urutan, warnaRespons, true)', $settings);

        // C-r04: satu implementasi hitung mundur (auth-panel),
        // salinan app.js hilang, redaksi lewat tidak mengajak
        // mencoba kode lama.
        $this->assertStringNotContainsString('data-kode-kedaluwarsa', $app);
        $this->assertStringContainsString('data-kode-kondisional', $authPanel);
        $this->assertStringNotContainsString('tetap bisa dicoba', $authPanel);
        $this->assertStringContainsString(
            'sudah lewat — bila kode ditolak, minta kode baru.',
            $authPanel
        );

        // C-r05: placeholder memuat desa saat loadVillages mulai.
        $awalDesa = strpos($app, 'function loadVillages(');
        $this->assertNotFalse($awalDesa);
        $potonganDesa = substr($app, $awalDesa, 1200);
        $this->assertStringContainsString("setVillageOptions([], null, 'Memuat daftar desa…');", $potonganDesa);
        $this->assertStringContainsString('villageSelect.disabled = true;', $potonganDesa);
        $this->assertLessThan(
            strpos($potonganDesa, 'fetch('),
            strpos($potonganDesa, 'Memuat daftar desa…')
        );

        // Hunt 32 C-r01 (menggantikan C-r02/B-r04): sesudah pencatatan
        // terverifikasi apa pun hasilnya, kaki DOM menjadi cetak ulang
        // untuk cetakan berikutnya + catatan belum-tentu dicabut.
        $this->assertStringContainsString('lc-surat-catatan-belum-tentu', $surat);
        $this->assertStringContainsString('catatanBelumTentu.remove()', $surat);
        $this->assertStringContainsString('lc-surat-kaki', $surat);
    }
}
