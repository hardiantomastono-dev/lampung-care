<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\AiAgent\AiAgentService;
use App\Services\PhotoStorage;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt Putaran 32 wilayah 5 (MISC): A-r07 detailUntuk hanya
 * menghapus penanda cetak sungguhan; B32-r07 cap throttle migrasi
 * foto TTL dijepit + hitungan gagal per path unik; B32-r08 audit
 * penolakan ganti email lock singkat + tanda dedup sesudah audit;
 * B32-r09 analisis tidak-terkonfirmasi saat laporan terhapus;
 * C-r01 kaki surat cetak ulang untuk cetakan berikutnya; C-r04
 * gaya flash warning/error admin; C-r08 hint desa mengikuti
 * keadaan + aria-live.
 */
class Hunt32W5MiscTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
        config(['otp.timing_delay_ms' => 0]);
    }

    private function loginStaf(string $peran = User::PERAN_ADMIN): User
    {
        $staf = new User([
            'name' => 'Staf Hunt32W5 '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'hunt32w5-'.$peran.'-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    private function panggilAdmin(string $metode, array $argumen = []): mixed
    {
        $ref = new ReflectionMethod(AdminController::class, $metode);
        $ref->setAccessible(true);

        return $ref->invokeArgs(app(AdminController::class), $argumen);
    }

    // ---------- A-r07: detailUntuk hanya penanda cetak sungguhan ----------

    public function test_a_r07_teks_bebas_pola_penanda_tampil_utuh_hash_cetak_tetap_tersembunyi(): void
    {
        $admin = $this->loginStaf();
        $hash = hash('sha256', 'token-contoh');
        $penanda = '[percobaan-cetak:'.$hash.']';

        // Teks bebas staf pada aksi lain: pola serupa BUKAN penanda
        // sungguhan — tampil utuh untuk semua peran yang boleh lihat.
        $tolak = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'aksi' => 'tolak_laporan',
            'detail' => 'Laporan LC-1 ditolak. Alasan: berkas '.$penanda.' tidak jelas',
        ]);
        $this->assertStringContainsString($penanda, (string) $tolak->detailUntuk($admin));

        $cerita = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'aksi' => 'buat_cerita',
            'detail' => 'Membuat cerita berjudul "Kode '.$penanda.' Warga"',
        ]);
        $this->assertStringContainsString($penanda, (string) $cerita->detailUntuk($admin));

        // Penanda sungguhan: aksi cetak + di akhir detail — hash
        // token tetap tersembunyi, sisa detail tampil.
        $cetak = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'aksi' => 'cetak_surat_pengantar',
            'detail' => 'Admin menyatakan surat tercetak: surat SP-LC/x laporan LC-1 (ID laporan 1, status diteruskan) '.$penanda,
        ]);
        $tampil = (string) $cetak->detailUntuk($admin);
        $this->assertStringNotContainsString($penanda, $tampil);
        $this->assertStringNotContainsString($hash, $tampil);
        $this->assertStringContainsString('ID laporan 1', $tampil);
        // Kolom DB tetap utuh.
        $this->assertStringContainsString($penanda, (string) $cetak->fresh()->detail);

        // Pola di tengah detail cetak bukan format penanda yang
        // ditulis sistem — tidak disunting.
        $cetakTengah = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'aksi' => 'cetak_surat_pengantar',
            'detail' => 'Catatan '.$penanda.' di tengah detail',
        ]);
        $this->assertStringContainsString($penanda, (string) $cetakTengah->detailUntuk($admin));

        // Detail tinggal penanda sungguhan: tidak dirender.
        $hanyaPenanda = AdminAuditLog::create([
            'admin_id' => $admin->id,
            'aksi' => 'cetak_surat_pengantar',
            'detail' => $penanda,
        ]);
        $this->assertNull($hanyaPenanda->detailUntuk($admin));
    }

    // ---------- B32-r07: cap TTL dijepit + gagal per path unik ----------

    public function test_b32_r07_ttl_cap_raksasa_dijepit_dengan_sinyal_log(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'reports/hilang.jpg']);
        Storage::disk('public')->put('reports/yatim.jpg', 'isi');

        $pesanLog = [];
        Log::listen(function ($kejadian) use (&$pesanLog) {
            $pesanLog[] = $kejadian->message;
        });
        $logDijepit = function () use (&$pesanLog) {
            return count(array_filter($pesanLog, fn ($p) => str_contains($p, 'dijepit')));
        };

        // TTL raksasa tetapi umur cap baru 60 detik: dijepit ke
        // 3600, migrasi masih tertahan sisa TTL sah — dan file cap
        // dinormalkan supaya log penjepitan tidak berulang.
        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, json_encode([
            'ts' => now()->timestamp - 60, 'ttl' => 999999999,
        ]));
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('public')->assertExists('reports/yatim.jpg');
        $cap = json_decode(Storage::disk('foto')->get(PhotoStorage::CAP_PERCOBAAN_MIGRASI), true);
        $this->assertSame(3600, $cap['ttl']);
        $this->assertSame(1, $logDijepit());

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        $this->assertSame(1, $logDijepit(), 'log penjepitan tidak berulang tiap request');

        // TTL raksasa dengan umur melewati batas sah: migrasi jalan
        // (tidak tertahan bertahun-tahun), yatim pindah, cap bersih.
        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, json_encode([
            'ts' => now()->timestamp - 7200, 'ttl' => '99999999999999999999',
        ]));
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('foto')->assertExists('reports/yatim.jpg');
        Storage::disk('foto')->assertExists(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        Storage::disk('foto')->assertMissing(PhotoStorage::CAP_PERCOBAAN_MIGRASI);
        $this->assertSame(2, $logDijepit());
    }

    public function test_b32_r07_hitungan_gagal_per_path_unik(): void
    {
        // Path tak-aman yang sama dirujuk 2 laporan + 1 cerita:
        // dihitung sekali, bukan tiga kali.
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'foto/lama.jpg']);
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'foto/lama.jpg']);
        $cerita = new Story([
            'title' => 'Cerita hunt32w5',
            'body' => str_repeat('isi cerita warga ', 10),
            'published_at' => null,
        ]);
        $cerita->photo_path = 'foto/lama.jpg';
        $cerita->save();

        $rincian = null;
        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat($rincian);
        $this->assertSame(1, $hasil['gagal']);
        $this->assertSame(['gagal_tak_aman' => 1, 'gagal_sementara' => 0], $rincian);

        // Path tak-aman berbeda tetap dihitung sendiri.
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'lain/beda.jpg']);
        $rincian = null;
        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat($rincian);
        $this->assertSame(2, $hasil['gagal']);
        $this->assertSame(2, $rincian['gagal_tak_aman']);
    }

    // ---------- B32-r08: audit penolakan ganti email ----------

    public function test_b32_r08_dedup_dan_batas_target_tetap_berlaku_alamat_hanya_hash(): void
    {
        $admin = $this->loginStaf();

        for ($i = 1; $i <= 15; $i++) {
            $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
                $admin->id, 'habis', 600, $admin->email, 'tujuan-'.$i.'@contoh.id',
            ]);
        }

        $audit = AdminAuditLog::where('aksi', 'minta_ganti_email')->get();
        $this->assertSame(11, $audit->count());
        $this->assertSame(1, $audit->filter(
            fn ($baris) => str_contains((string) $baris->detail, 'diringkas dalam baris ini')
        )->count());

        $keadaan = Cache::get('ganti-email-penolakan-audit-himpunan:'.$admin->id.':habis');
        $this->assertIsArray($keadaan);
        $this->assertCount(10, $keadaan['hash']);
        $this->assertTrue($keadaan['ringkasan']);
        // Alamat tujuan di cache hanya hash, bukan alamat polos.
        $this->assertStringNotContainsString('@contoh.id', (string) json_encode($keadaan));
        $this->assertContains(hash('sha256', 'tujuan-1@contoh.id'), $keadaan['hash']);
    }

    public function test_b32_r08_audit_gagal_tidak_menulis_tanda_dedup_penolakan_berikutnya_tercatat(): void
    {
        $this->loginStaf();
        $adminId = 999999;

        // Akun belum ada: tulis audit gagal (FK), catat()
        // mengembalikan null. Tanda dedup TIDAK boleh tertulis —
        // kalau tertulis, penolakan berikutnya tertelan diam-diam.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $adminId, 'habis', 600, 'lama@contoh.id', 'baru@contoh.id',
        ]);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());
        $this->assertNull(Cache::get('ganti-email-penolakan-audit-himpunan:'.$adminId.':habis'));

        // Sesudah akunnya ada, penolakan yang sama tercatat segar
        // dan tandanya baru ditulis sesudah audit berhasil.
        $admin = new User([
            'name' => 'Admin Hunt32W5 Telat',
            'email' => 'telat-hunt32w5@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $admin->id = $adminId;
        $admin->role = 'admin';
        $admin->peran = User::PERAN_ADMIN;
        $admin->email_verified_at = now();
        $admin->save();

        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $adminId, 'habis', 600, 'lama@contoh.id', 'baru@contoh.id',
        ]);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());
        $keadaan = Cache::get('ganti-email-penolakan-audit-himpunan:'.$adminId.':habis');
        $this->assertContains(hash('sha256', 'baru@contoh.id'), $keadaan['hash']);
    }

    public function test_b32_r08_lock_sibuk_tidak_memblokir_lama_dan_fail_soft(): void
    {
        $admin = $this->loginStaf();
        $kunciLock = 'ganti-email-penolakan-audit-kunci:'.$admin->id.':habis';

        $lock = Cache::lock($kunciLock, 10);
        $this->assertTrue($lock->acquire());

        try {
            $mulai = microtime(true);
            $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
                $admin->id, 'habis', 600, $admin->email, 'sibuk@contoh.id',
            ]);
            $durasi = microtime(true) - $mulai;
        } finally {
            $lock->release();
        }

        // block(0,5) fail-soft: jauh di bawah block(2) lama, tanpa
        // baris audit dan tanpa tanda dedup yang menelan berikutnya.
        $this->assertLessThan(1.5, $durasi);
        $this->assertSame(0, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());
        $this->assertNull(Cache::get('ganti-email-penolakan-audit-himpunan:'.$admin->id.':habis'));

        // Lock bebas: penolakan yang sama tercatat.
        $this->panggilAdmin('auditPenolakanKuotaGantiEmail', [
            $admin->id, 'habis', 600, $admin->email, 'sibuk@contoh.id',
        ]);
        $this->assertSame(1, AdminAuditLog::where('aksi', 'minta_ganti_email')->count());

        // Statis: tidak ada block(2) tersisa di fungsi ini dan
        // penulisan tanda dedup sesudah penulisan audit.
        $sumber = file_get_contents(app_path('Http/Controllers/AdminController.php'));
        $awal = strpos($sumber, 'function auditPenolakanKuotaGantiEmail');
        $this->assertNotFalse($awal);
        $badan = substr($sumber, $awal, strpos($sumber, "\n    // Beranda hanya menampilkan", $awal) - $awal);
        $this->assertStringNotContainsString('block(2', $badan);
        $this->assertSame(2, substr_count($badan, 'block(0.5'));
        $this->assertLessThan(
            strpos($badan, 'Cache::put($kunciHimpunan'),
            strpos($badan, 'AdminAuditLog::catat')
        );
    }

    // ---------- B32-r09: analisis tidak-terkonfirmasi, laporan terhapus ----------

    private function pasangLayananPalsu(callable $perilaku): void
    {
        $layanan = new class($perilaku) extends AiAgentService
        {
            public function __construct(private $perilaku) {}

            public function analyzeDenganHasil(Report $report): string
            {
                return ($this->perilaku)($report);
            }
        };
        $this->app->instance(AiAgentService::class, $layanan);
    }

    /** Cache store yang menelan titipan kode hasil analisis. */
    private function pasangCachePenelanKodeHasil(): void
    {
        Cache::extend('hunt32w5-penelan-hasil', function () {
            return new Repository(new class extends ArrayStore
            {
                public function put($key, $value, $seconds)
                {
                    if (str_starts_with((string) $key, 'analisis-hasil:')) {
                        return true;
                    }

                    return parent::put($key, $value, $seconds);
                }
            });
        });
        config([
            'cache.stores.hunt32w5-penelan-hasil' => ['driver' => 'hunt32w5-penelan-hasil'],
            'cache.default' => 'hunt32w5-penelan-hasil',
        ]);
    }

    public function test_b32_r09_tidak_terkonfirmasi_laporan_terhapus_tidak_menyuruh_muat_ulang_404(): void
    {
        $admin = $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->pasangCachePenelanKodeHasil();

        // Laporan dihapus admin lain selama analisis; kode hasil
        // hilang dari cache = tidak terkonfirmasi + laporan hilang.
        $this->pasangLayananPalsu(function (Report $r) {
            DB::table('reports')->where('id', $r->id)->delete();

            return AiAgentService::HASIL_OK;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('warning')
            ->assertSessionMissing('error')
            ->assertSessionMissing('success');

        $flash = (string) session('warning');
        $this->assertStringContainsString('tidak terkonfirmasi', $flash);
        $this->assertStringContainsString('sudah tidak ada', $flash);
        $this->assertStringNotContainsString('Muat ulang halaman untuk memastikan', $flash);
        $this->assertStringContainsString('slot kuota tetap terhitung', $flash);
        $this->assertSame(1, RateLimiter::attempts('analisis-ulang:'.$admin->id.':'.$report->id));

        $audit = AdminAuditLog::where('aksi', 'analisis_ulang_laporan')->sole();
        $this->assertStringContainsString('tidak terkonfirmasi', $audit->detail);
        $this->assertStringContainsString('laporan sudah tidak ada', $audit->detail);
    }

    public function test_b32_r09_gagal_laporan_terhapus_tidak_menyuruh_muat_ulang(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->pasangLayananPalsu(function (Report $r) {
            DB::table('reports')->where('id', $r->id)->delete();

            return AiAgentService::HASIL_GAGAL;
        });

        $this->post('/admin/laporan/'.$report->id.'/analisis-ulang')
            ->assertSessionHas('error');

        $flash = (string) session('error');
        $this->assertStringContainsString('sudah tidak ada', $flash);
        $this->assertStringNotContainsString('Silakan muat ulang halaman', $flash);
    }

    // ---------- C-r01: kaki surat untuk cetakan berikutnya ----------

    public function test_c_r01_kaki_surat_diperbarui_sesudah_pencatatan_terverifikasi_apa_pun(): void
    {
        $surat = file_get_contents(resource_path('views/admin/reports/surat-pengantar.blade.php'));

        // Catatan "belum tentu pernah dicetak" bisa dicabut JS.
        $this->assertStringContainsString('id="lc-surat-catatan-belum-tentu"', $surat);
        $this->assertStringContainsString('belum tentu pernah dicetak', $surat);
        $this->assertStringContainsString("document.getElementById('lc-surat-catatan-belum-tentu')", $surat);
        $this->assertStringContainsString('catatanBelumTentu.remove()', $surat);

        // Label cetak ulang untuk cetakan berikutnya dipasang
        // sesudah pencatatan terverifikasi tanpa syarat
        // cetak_ulang/sudah_tercatat dari server (cetakan pertama
        // pun memperbarui kaki DOM).
        $this->assertStringNotContainsString('data.cetak_ulang === true', $surat);
        $this->assertStringContainsString('cetakan berikutnya dari halaman ini adalah cetak ulang', $surat);
        $this->assertStringContainsString("kaki.appendChild(document.createTextNode(' Surat ini adalah '))", $surat);

        // Pembaruan kaki hanya sesudah respons JSON ok terverifikasi.
        $this->assertLessThan(
            strpos($surat, 'catatanBelumTentu.remove()'),
            strpos($surat, 'data.ok !== true')
        );
    }

    // ---------- C-r04: gaya flash warning/error admin ----------

    public function test_c_r04_flash_warning_error_admin_punya_gaya_sendiri_termasuk_gelap(): void
    {
        $partial = file_get_contents(public_path('css/app/05-konten.css'));
        $bundle = file_get_contents(public_path('css/app.css'));
        $layout = file_get_contents(resource_path('views/layouts/admin.blade.php'));

        foreach ([$partial, $bundle] as $css) {
            $this->assertStringContainsString('.flash-warning', $css);
            $this->assertStringContainsString('.flash-rejected', $css);
            // Warna peringatan kuning + gagal merah, beda dari
            // flash-ok emas muda.
            $this->assertStringContainsString('background: #fff3cd', $css);
            $this->assertStringContainsString('background: #f6d0c8', $css);
            // Varian gelap keduanya.
            $gelap = substr($css, strpos($css, '@media (prefers-color-scheme: dark)'));
            $this->assertStringContainsString('.flash-warning', $gelap);
            $this->assertStringContainsString('.flash-rejected', $gelap);
            $this->assertStringContainsString('background: #3a2f14', $gelap);
            $this->assertStringContainsString('background: #2a1a17', $gelap);
        }

        // Layout admin: warning kuning sendiri, error merah.
        $this->assertStringContainsString('class="flash flash-warning" role="alert">{{ session(\'warning\') }}', $layout);
        $this->assertStringContainsString('class="flash flash-rejected" role="alert">{{ session(\'error\') }}', $layout);
    }

    // ---------- C-r08: hint desa mengikuti keadaan + aria-live ----------

    public function test_c_r08_hint_desa_tidak_basi_dan_diumumkan_ke_pembaca_layar(): void
    {
        $blade = file_get_contents(resource_path('views/reports/create.blade.php'));
        $app = file_get_contents(public_path('js/app.js'));

        // Hint terhubung ke select + aria-live untuk pengumuman
        // keadaan memuat/termumat/gagal.
        $this->assertStringContainsString('aria-describedby="village_hint"', $blade);
        $this->assertStringContainsString('id="village_hint" aria-live="polite"', $blade);
        $this->assertStringContainsString('Pilih kecamatan terlebih dahulu untuk memuat daftar desa.', $blade);

        // JS memperbarui hint di setiap perubahan keadaan dropdown.
        $this->assertStringContainsString("document.getElementById('village_hint')", $app);
        $this->assertStringContainsString('perbaruiHintDesa(villages, pesanPlaceholder);', $app);
        $this->assertStringContainsString('Memuat daftar desa untuk kecamatan yang dipilih…', $app);
        $this->assertStringContainsString('Daftar desa sudah termuat — pilih desa Anda.', $app);
        $this->assertStringContainsString('Gagal memuat daftar desa. Periksa koneksi lalu pilih ulang kecamatan untuk mencoba lagi.', $app);
        $this->assertStringContainsString('Kecamatan ini belum punya data desa.', $app);
        $this->assertStringContainsString('Pilih kecamatan terlebih dahulu untuk memuat daftar desa.', $app);
        // Keadaan memuat tetap placeholder + aria-busy lama.
        $this->assertStringContainsString("setVillageOptions([], null, 'Memuat daftar desa…');", $app);
        $this->assertStringContainsString("villageSelect.setAttribute('aria-busy', 'true');", $app);
    }
}
