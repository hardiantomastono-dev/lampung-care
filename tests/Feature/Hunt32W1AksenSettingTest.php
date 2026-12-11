<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\ImmediateTransaction;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/** Hunt Putaran 32 wilayah 1 — B32-r02 cache tertunda Setting di
 * jalur ImmediateTransaction SQLite mentah, B32-r03/A-r03 simpan
 * warna sama idempoten sungguhan, B32-r04/A-r03 basis generasi
 * klien dibatasi + penanda teracuni pulih, C-r02 catatan
 * "Tersimpan" basi sesudah pilihan warna bebas, C-r07
 * aria-pressed swatch aksen.
 *
 * TANPA RefreshDatabase (pola Hunt13ImmediateTransactionTest):
 * trait itu membungkus tes dalam transaksi luar sehingga
 * ImmediateTransaction::run jatuh ke fallback callback polos dan
 * jalur BEGIN IMMEDIATE mentah produksi SQLite tidak teramati.
 * Tes ini memakai file database sementara + migrate:fresh
 * sendiri, tanpa transaksi luar. */
class Hunt32W1AksenSettingTest extends TestCase
{
    private const SANDI = 'KataSandi-Kuat-123!';

    private string $fileDb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fileDb = sys_get_temp_dir().'/hunt32w1-'.uniqid().'.sqlite';
        config(['database.connections.sqlite.database' => $this->fileDb]);
        DB::purge('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true]);
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        Setting::flushCache();
    }

    protected function tearDown(): void
    {
        Setting::flushCache();
        DB::purge('sqlite');

        parent::tearDown();

        foreach ([$this->fileDb, $this->fileDb.'-wal', $this->fileDb.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function loginStaf(): User
    {
        $staf = new User([
            'name' => 'Staf Hunt32W1',
            'email' => 'hunt32w1-'.uniqid().'@contoh.id',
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

    private function penandaMentah(): ?string
    {
        $nilai = DB::table('settings')->where('key', Setting::ACCENT_URUTAN_KEY)->value('value');

        return is_string($nilai) ? $nilai : null;
    }

    // --- B32-r02: cache tertunda aktif di jalur mentah SQLite ---

    public function test_cache_setting_rollback_immediate_transaction_mentah_tidak_menampilkan_nilai_baru(): void
    {
        Setting::set(Setting::ACCENT_COLOR_KEY, '#111111');
        $this->assertSame('#111111', Setting::accentColor());

        // Jalur produksi: ImmediateTransaction (BEGIN IMMEDIATE
        // mentah, transactionLevel() tetap 0) lalu audit/gagal
        // melempar sesudah simpan -> rollback database.
        $terlempar = false;
        try {
            ImmediateTransaction::run(function () {
                $this->assertSame(0, DB::connection()->transactionLevel());
                Setting::set(Setting::ACCENT_COLOR_KEY, '#222222');
                // Di dalam transaksi yang sama nilai baru terbaca.
                $this->assertSame('#222222', Setting::accentColor());
                throw new RuntimeException('audit gagal sesudah simpan');
            });
        } catch (RuntimeException) {
            $terlempar = true;
        }

        $this->assertTrue($terlempar);
        // Halaman error request yang sama tidak boleh menampilkan
        // warna yang tidak jadi tersimpan.
        $this->assertSame('#111111', Setting::accentColor());
        $this->assertSame(
            '#111111',
            DB::table('settings')->where('key', Setting::ACCENT_COLOR_KEY)->value('value')
        );
    }

    public function test_cache_setting_commit_immediate_transaction_mentah_menampilkan_nilai_baru(): void
    {
        Setting::set(Setting::ACCENT_COLOR_KEY, '#111111');

        ImmediateTransaction::run(function () {
            Setting::set(Setting::ACCENT_COLOR_KEY, '#333333');
            $this->assertSame('#333333', Setting::accentColor());
        });

        $this->assertSame('#333333', Setting::accentColor());
        $this->assertSame(
            '#333333',
            DB::table('settings')->where('key', Setting::ACCENT_COLOR_KEY)->value('value')
        );

        // Bersarang: run() di dalam run() bergabung ke bingkai
        // luar; commit luar melepas nilai tertunda terakhir.
        ImmediateTransaction::run(function () {
            Setting::set(Setting::ACCENT_COLOR_KEY, '#444444');
            ImmediateTransaction::run(function () {
                Setting::set(Setting::ACCENT_COLOR_KEY, '#555555');
            });
            $this->assertSame('#555555', Setting::accentColor());
        });
        $this->assertSame('#555555', Setting::accentColor());

        // Bersarang yang melempar: seluruh bingkai luar rollback,
        // cache kembali ke nilai tersimpan terakhir.
        try {
            ImmediateTransaction::run(function () {
                ImmediateTransaction::run(function () {
                    Setting::set(Setting::ACCENT_COLOR_KEY, '#666666');
                    throw new RuntimeException('gagal bersarang');
                });
            });
            $this->fail('exception bersarang harus merambat');
        } catch (RuntimeException) {
        }
        $this->assertSame('#555555', Setting::accentColor());
        $this->assertSame(
            '#555555',
            DB::table('settings')->where('key', Setting::ACCENT_COLOR_KEY)->value('value')
        );
    }

    public function test_cache_setting_retry_terkunci_tidak_membocorkan_nilai_percobaan_gagal(): void
    {
        Setting::set(Setting::ACCENT_COLOR_KEY, '#111111');

        $percobaan = 0;
        ImmediateTransaction::run(function () use (&$percobaan) {
            $percobaan++;
            if ($percobaan === 1) {
                Setting::set(Setting::ACCENT_COLOR_KEY, '#222222');
                throw new RuntimeException('database is locked');
            }
            // Percobaan ulang: nilai tertunda percobaan gagal
            // sudah dibuang, cache membaca nilai tersimpan.
            $this->assertSame('#111111', Setting::accentColor());
            Setting::set(Setting::ACCENT_COLOR_KEY, '#333333');
        });

        $this->assertSame(2, $percobaan);
        $this->assertSame('#333333', Setting::accentColor());
    }

    public function test_cache_setting_transaksi_laravel_biasa_tetap_ditunda(): void
    {
        Setting::set(Setting::GLASS_FROST_KEY, '40');
        $this->assertSame(40, Setting::glassFrost());

        // DB::beginTransaction biasa (jalur MySQL): rollback
        // membuang nilai tertunda.
        DB::beginTransaction();
        Setting::set(Setting::GLASS_FROST_KEY, '70');
        $this->assertSame(70, Setting::glassFrost());
        DB::rollBack();
        $this->assertSame(40, Setting::glassFrost());

        // ImmediateTransaction yang bergabung ke transaksi luar
        // Laravel: penundaan mengikuti transaksi luar itu.
        DB::beginTransaction();
        ImmediateTransaction::run(function () {
            Setting::set(Setting::GLASS_FROST_KEY, '80');
        });
        $this->assertSame(80, Setting::glassFrost());
        DB::rollBack();
        $this->assertSame(40, Setting::glassFrost());

        DB::beginTransaction();
        ImmediateTransaction::run(function () {
            Setting::set(Setting::GLASS_FROST_KEY, '90');
        });
        DB::commit();
        $this->assertSame(90, Setting::glassFrost());
    }

    // --- B32-r03/A-r03: warna sama = idempoten sungguhan ---

    public function test_simpan_warna_sama_segar_idempoten_tanpa_generasi_dan_audit(): void
    {
        $this->loginStaf();

        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'tab-a-g0', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);
        $this->assertSame(1, Setting::generasiAksen());
        $penandaSesudahSimpan = $this->penandaMentah();
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ubah_warna_aksen')->count());

        // Simpan segar warna yang SAMA persis (basis terkini,
        // sesi lain): sukses, tetapi generasi/penanda tidak
        // bergerak dan tidak ada audit perubahan yang tidak ada.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'tab-b-g1', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);
        $this->assertSame(1, Setting::generasiAksen(), 'warna sama tidak menaikkan generasi');
        $this->assertSame($penandaSesudahSimpan, $this->penandaMentah(), 'penanda tidak bergerak');
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ubah_warna_aksen')->count(), 'tanpa audit');

        // Klik swatch aktif dari sesi penyimpan terakhir juga
        // idempoten.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'tab-a-g0', 'urutan_aksen' => 2,
        ])->assertOk();
        $this->assertSame(1, Setting::generasiAksen());
        $this->assertSame(1, AdminAuditLog::where('aksi', 'ubah_warna_aksen')->count());

        // Tab lain yang dibuka sebelum simpan warna-sama itu
        // TIDAK ikut basi: basis g1-nya masih diterima untuk
        // warna berbeda.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'tab-c-g1', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#C2185B']);
        $this->assertSame(2, Setting::generasiAksen());
        $this->assertSame(2, AdminAuditLog::where('aksi', 'ubah_warna_aksen')->count());

        // Form biasa warna sama: flash jujur, bukan klaim berubah.
        $this->post('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'tab-d-g2', 'urutan_aksen' => 1,
        ])->assertSessionHas('success', 'Warna aksen sudah #C2185B — tidak ada perubahan.');
        $this->assertSame(2, Setting::generasiAksen());
        $this->assertSame(2, AdminAuditLog::where('aksi', 'ubah_warna_aksen')->count());
    }

    // --- B32-r04/A-r03: basis generasi dibatasi + pemulihan ---

    public function test_basis_generasi_raksasa_tidak_meracuni_penanda(): void
    {
        $this->loginStaf();

        // Basis 60 digit (batas validasi sesi_aksen 64 karakter):
        // diterima sebagai tanpa basis, generasi naik wajar,
        // penanda tetap int (tanpa float 9.22E+18).
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
            'sesi_aksen' => 'x-g'.str_repeat('9', 60),
            'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);
        $this->assertSame(1, Setting::generasiAksen());
        $this->assertMatchesRegularExpression('/^v2\|x\|1\|1\|\d+$/', (string) $this->penandaMentah());

        // Basis di atas generasi tersimpan mustahil sah:
        // diabaikan, generasi hanya naik satu.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'y-g999999', 'urutan_aksen' => 1,
        ])->assertOk();
        $this->assertSame(2, Setting::generasiAksen());
        $this->assertStringNotContainsString('E+', (string) $this->penandaMentah());

        // Basis sah yang basi tetap ditolak 409.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#7C3AED', 'sesi_aksen' => 'tab-lama-g0', 'urutan_aksen' => 1,
        ])->assertStatus(409)->assertJson(['ok' => false, 'accent_color' => '#C2185B']);
        $this->assertSame(2, Setting::generasiAksen());

        // Basis sah terkini tetap diterima.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#7C3AED', 'sesi_aksen' => 'tab-baru-g2', 'urutan_aksen' => 1,
        ])->assertOk();
        $this->assertSame(3, Setting::generasiAksen());
    }

    public function test_penanda_generasi_teracuni_pulih_tanpa_sunting_database(): void
    {
        $this->loginStaf();

        // Keadaan teracuni lama: generasi tersimpan float.
        DB::table('settings')->updateOrInsert(
            ['key' => Setting::ACCENT_COLOR_KEY],
            ['value' => '#111111']
        );
        DB::table('settings')->updateOrInsert(
            ['key' => Setting::ACCENT_URUTAN_KEY],
            ['value' => 'v2|sesi-lama|1|9.2233720368548E+18|123']
        );
        Setting::flushCache();
        $this->assertSame(PHP_INT_MAX, Setting::generasiAksen());

        // Halaman yang dimuat ulang mencetak basis jenuh itu;
        // simpan warna berbeda memulihkan generasi ke batas
        // wajar — tanpa sunting DB manual.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB',
            'sesi_aksen' => 'tab-g'.PHP_INT_MAX,
            'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);
        $this->assertSame(1_000_000_000_000, Setting::generasiAksen());
        $this->assertStringNotContainsString('E+', (string) $this->penandaMentah());

        // Sesudah pulih, generasi naik monoton lagi dan tab
        // basi (basis di bawah generasi pulih) tetap 409.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'tab2-g1000000000000', 'urutan_aksen' => 1,
        ])->assertOk();
        $this->assertSame(1_000_000_000_001, Setting::generasiAksen());
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#7C3AED', 'sesi_aksen' => 'tab3-g1000000000000', 'urutan_aksen' => 1,
        ])->assertStatus(409);
    }

    // --- C-r07: aria-pressed swatch ---

    public function test_swatch_aksen_aria_pressed_awal_dari_server(): void
    {
        $this->loginStaf();
        $this->postJson('/admin/pengaturan/warna-aksen', ['accent_color' => '#2563EB'])->assertOk();

        $respons = $this->get('/admin/pengaturan')->assertOk();
        $html = $respons->getContent();
        // Tepat satu swatch aktif tertekan, sisanya tidak.
        $this->assertSame(1, substr_count($html, 'aria-pressed="true" data-color="#2563EB"')
            + substr_count($html, 'data-color="#2563EB" aria-pressed="true"'));
        $this->assertSame(
            count(Setting::accentPresets()) - 1,
            substr_count($html, 'lc-accent-swatch') > 0
                ? preg_match_all('/lc-accent-swatch[^>]*aria-pressed="false"/', $html)
                : 0
        );
    }

    // --- C-r02 + C-r07: kontrak JS panel aksen ---

    public function test_kontrak_js_catatan_basi_dan_aria_pressed(): void
    {
        $js = file_get_contents(public_path('js/admin-settings.js'));
        $blade = file_get_contents(resource_path('views/admin/settings.blade.php'));

        // C-r07: tandaiAktif memperbarui aria-pressed, blade
        // mencetak keadaan awal dari server.
        $awalTandai = strpos($js, 'function tandaiAktif(');
        $this->assertNotFalse($awalTandai);
        $potonganTandai = substr($js, $awalTandai, 600);
        $this->assertStringContainsString("setAttribute('aria-pressed', aktif ? 'true' : 'false')", $potonganTandai);
        $this->assertStringContainsString('aria-pressed="{{ strtoupper($preset[\'value\']) === strtoupper($accentColor) ? \'true\' : \'false\' }}"', $blade);

        // C-r02: pilihan terakhir dilacak (bebas vs swatch) dan
        // konfirmasi basi menilai ulang catatan warna bebas
        // terhadap warna terkonfirmasi baru tanpa menimpa
        // pratinjau.
        $this->assertStringContainsString('var pilihanTerakhirBebas = false;', $js);
        $this->assertStringContainsString('pilihanTerakhirBebas = false;', $js);
        $this->assertStringContainsString('pilihanTerakhirBebas = true;', $js);
        $awalBasi = strpos($js, 'function catatKonfirmasiBasi(');
        $this->assertNotFalse($awalBasi);
        $potonganBasi = substr($js, $awalBasi, 2600);
        $this->assertStringContainsString('if (pilihanTerakhirBebas) {', $potonganBasi);
        $this->assertStringContainsString(
            "String(input.value || '').toUpperCase() === warnaTersimpan",
            $potonganBasi
        );
        $this->assertStringContainsString('catatBelumDisimpan();', $potonganBasi);
        $this->assertStringContainsString('catatTersimpan();', $potonganBasi);
    }
}
