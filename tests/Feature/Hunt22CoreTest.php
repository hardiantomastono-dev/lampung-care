<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Http\Controllers\HomeController;
use App\Models\Pengumuman;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 22 kelompok inti (worker B): latch demo M2, demo keluar
 * /permasalahan M3, statistik demo murni M4, demo:clear/deploy:check/
 * seeder M8, laporan akun demo M9, dukungan M10, batas per akun +
 * paginasi r02, no-store r04, foto pemilik r06, dukung sendiri r08,
 * kuota pengumuman r09, statistik tersembunyi r11, must_change r12,
 * transisi demo r15.
 */
class Hunt22CoreTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function warga(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::SANDI),
        ]);
    }

    private function akunDemo(): User
    {
        $demo = $this->warga('demo@lampungcare.local');
        $demo->forceFill(['is_demo' => true])->save();

        return $demo->fresh();
    }

    /** Ganti akun masuk di tengah tes: sesi lama dibuang supaya
     * AuthenticateSession tidak mengeluarkan akun baru (password_hash
     * sesi milik akun sebelumnya). */
    private function gantiAkun(User $akun): void
    {
        $this->flushSession();
        $this->actingAs($akun);
    }

    private function loginAdmin(array $extra = []): User
    {
        $admin = User::factory()->create(array_merge([
            'email' => 'admin-uji@contoh.id',
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'peran' => User::PERAN_ADMIN,
        ], $extra));
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $admin;
    }

    // ---- M2 latch + M3 permasalahan/detail ----

    public function test_m2_latch_demo_keluar_tidak_reversibel_dan_m3_permasalahan_bersih(): void
    {
        $this->masukSebagaiWarga();
        $demo = $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Laporan contoh demo latch']);
        $pemicu = $this->createReport(['status' => 'diteruskan', 'title' => 'Laporan asli pemicu latch']);

        // ZIP #130: demo tidak keluar lagi, latch tidak dipakai.
        $this->assertFalse(HomeController::demoSudahKeluar());

        $pemicu->forceFill(['is_hidden' => true])->save();
        $this->assertFalse(HomeController::demoSudahKeluar());
        $pemicu->forceFill(['status' => 'menunggu_admin'])->save();
        $this->assertFalse(HomeController::demoSudahKeluar());
        $pemicu->delete();
        $this->assertFalse(HomeController::demoSudahKeluar());

        $this->get('/permasalahan')->assertOk()->assertSee('Laporan contoh demo latch');
        $this->get('/permasalahan/'.$demo->public_id)->assertOk();
        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');
        $this->assertNotSame([], collect($markers)->where('is_demo', true)->all());

        // Cara reset untuk tes: latch dimatikan manual + pemicu sudah
        // tidak ada → demo belum keluar lagi.
        Setting::resetDemoLatch();
        $this->assertFalse(HomeController::demoSudahKeluar());
    }

    public function test_m2_backfill_latch_dari_data_lama_termasuk_tersembunyi(): void
    {
        // Instalasi lama: laporan asli diteruskan tapi tersembunyi, latch
        // belum pernah ditulis → pemeriksaan pertama menyalakannya.
        $this->createReport(['status' => 'selesai', 'is_hidden' => true]);
        $this->assertFalse(Setting::demoLatchMenyala());

        // ZIP #130: latch tidak menyala lagi.
        $this->assertFalse(HomeController::demoSudahKeluar());
        $this->assertFalse(Setting::demoLatchMenyala());
    }

    // ---- M4 statistik/peta/terbaru demo murni + r11 ----

    public function test_m4_mode_demo_statistik_peta_terbaru_hanya_demo(): void
    {
        $this->masukSebagaiWarga();
        $this->createReport(['is_demo' => true, 'status' => 'diteruskan', 'title' => 'Demo diteruskan murni']);
        $this->createReport(['is_demo' => true, 'status' => 'baru_masuk', 'title' => 'Demo baru murni']);
        // Laporan asli belum diteruskan tidak boleh menggelembungkan
        // angka/pin berlabel DATA DEMO.
        $this->createReport(['status' => 'baru_masuk', 'title' => 'Asli baru belum diteruskan']);
        $this->createReport(['status' => 'menunggu_admin', 'title' => 'Asli menunggu belum diteruskan']);

        $respons = $this->get('/')->assertOk();
        $this->assertTrue($respons->viewData('statsIsDemo'));
        $this->assertSame(2, $respons->viewData('stats')['total']['nilai']);
        $this->assertSame(1, $respons->viewData('stats')['ditindaklanjuti']['nilai']);
        $this->assertSame(
            ['Demo diteruskan murni'],
            collect($respons->viewData('latestReports'))->pluck('title')->all()
        );

        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');
        $this->assertNotEmpty($markers);
        $this->assertSame([], collect($markers)->where('is_demo', false)->all());
    }

    public function test_r11_statistik_menghitung_tersembunyi_seperti_kartu(): void
    {
        $this->masukSebagaiWarga();
        $this->createReport(['status' => 'diteruskan', 'is_hidden' => true, 'title' => 'Asli diteruskan tersembunyi']);
        $this->createReport(['status' => 'selesai', 'title' => 'Asli selesai tampil']);
        $this->createReport(['status' => 'ditolak', 'title' => 'Asli ditolak tidak dihitung']);

        $respons = $this->get('/')->assertOk();
        $this->assertFalse($respons->viewData('statsIsDemo'));
        // Tersembunyi tetap tampil di kartu/pin/daftar → ikut statistik;
        // ditolak tetap dikecualikan.
        $this->assertSame(2, $respons->viewData('stats')['total']['nilai']);
        $this->assertSame(2, $respons->viewData('stats')['ditindaklanjuti']['nilai']);
    }

    // ---- M9 laporan akun demo ----

    public function test_m9_laporan_akun_demo_bertanda_tidak_memicu_latch_dan_tidak_bisa_didukung(): void
    {
        $demo = $this->akunDemo();
        $this->actingAs($demo);

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan uji dari akun demo juri',
            'reporter_wa' => '081298765432',
        ]))->assertRedirect();

        $laporan = Report::where('user_id', $demo->id)->firstOrFail();
        $this->assertTrue((bool) $laporan->is_demo);

        // Berlabel DATA DEMO di daftar selama mode demo.
        $this->get('/permasalahan')->assertOk()->assertSee('DATA DEMO');

        // Walau diteruskan (mis. data lama), laporan akun demo bukan
        // pemicu latch dan tidak masuk statistik asli.
        $laporan->forceFill(['status' => 'diteruskan'])->save();
        $this->assertFalse(HomeController::demoSudahKeluar());
        $this->assertFalse(Setting::demoLatchMenyala());

        // Dukungan mengikuti aturan demo: ditolak.
        $this->gantiAkun($this->warga('pendukung@contoh.id'));
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan contoh tidak dapat didukung.');
    }

    // ---- M8 demo:clear / deploy:check / seeder ----

    public function test_m8_demo_clear_menghapus_akun_demo_dan_laporan_terikatnya(): void
    {
        $demo = $this->akunDemo();
        $laporanDemo = $this->createReport(['is_demo' => true, 'status' => 'diteruskan']);
        // Laporan lama akun demo sebelum penandaan M9 (is_demo=false).
        $laporanJuri = $this->createReport(['user_id' => $demo->id, 'status' => 'menunggu_admin']);
        $asli = $this->createReport(['status' => 'diteruskan', 'title' => 'Laporan asli jangan disentuh']);
        $cerita = Story::create(['title' => 'Cerita demo', 'body' => 'Isi cerita demo.']);
        $cerita->tulisKolomInternal(['is_demo' => true]);
        ReportSupport::forceCreate([
            'report_id' => $asli->id,
            'user_id' => $demo->id,
            'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
            'ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key')),
        ]);
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $demo->id,
            'payload' => 'x',
            'last_activity' => now()->timestamp,
        ]);

        $this->artisan('demo:clear')
            ->expectsOutputToContain('1 akun demo juri')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('users', ['id' => $demo->id]);
        $this->assertDatabaseMissing('reports', ['id' => $laporanDemo->id]);
        $this->assertDatabaseMissing('reports', ['id' => $laporanJuri->id]);
        $this->assertDatabaseMissing('stories', ['id' => $cerita->id]);
        $this->assertSame(0, ReportSupport::where('user_id', $demo->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $demo->id)->count());
        $this->assertDatabaseHas('reports', ['id' => $asli->id]);
    }

    public function test_m8_deploy_check_memperingatkan_akun_demo(): void
    {
        $this->akunDemo();
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            'cache.default' => 'database',
            'session.block' => 10,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);

        try {
            Artisan::call('deploy:check');
            $this->assertStringContainsString(
                'akun demo juri (users.is_demo)',
                Artisan::output()
            );
        } finally {
            TrustProxies::at(['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
        }
    }

    public function test_m8_rotasi_seeder_demo_mencabut_sesi_dan_mencatat_password_changed_at(): void
    {
        $_ENV['DEMO_USER_PASSWORD'] = 'Demo-Juri-Awal-123!';
        $_SERVER['DEMO_USER_PASSWORD'] = 'Demo-Juri-Awal-123!';

        try {
            (new DemoUserSeeder)->run();
            $demo = User::where('email', DemoUserSeeder::EMAIL)->firstOrFail();
            $this->assertTrue((bool) $demo->is_demo);

            DB::table('sessions')->insert([
                'id' => Str::random(40),
                'user_id' => $demo->id,
                'payload' => 'x',
                'last_activity' => now()->timestamp,
            ]);

            $_ENV['DEMO_USER_PASSWORD'] = 'Demo-Juri-Rotasi-456!';
            $_SERVER['DEMO_USER_PASSWORD'] = 'Demo-Juri-Rotasi-456!';
            (new DemoUserSeeder)->run();

            $demo->refresh();
            $this->assertTrue(Hash::check('Demo-Juri-Rotasi-456!', $demo->password));
            $this->assertNotNull($demo->password_changed_at);
            $this->assertSame(0, DB::table('sessions')->where('user_id', $demo->id)->count());
        } finally {
            unset($_ENV['DEMO_USER_PASSWORD'], $_SERVER['DEMO_USER_PASSWORD']);
        }
    }

    // ---- M10 + r08 dukungan ----

    public function test_m10_akun_berbeda_ip_sama_bisa_mendukung_dan_r08_laporan_sendiri_ditolak(): void
    {
        $pemilik = $this->warga('pemilik@contoh.id');
        $laporan = $this->createReport(['status' => 'diteruskan', 'user_id' => $pemilik->id]);

        // Dua akun berbeda dari IP yang sama (jaringan bersama): keduanya
        // lolos — unik per akun yang menahan, bukan batas per-IP.
        $this->actingAs($this->warga('pendukung-a@contoh.id'));
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_success');

        $this->gantiAkun($this->warga('pendukung-b@contoh.id'));
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(2, ReportSupport::where('report_id', $laporan->id)->count());

        // Akun yang sama tetap tidak bisa dua kali.
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');

        // r08: pemilik tidak dapat mendukung laporannya sendiri.
        $this->gantiAkun($pemilik);
        $this->post('/permasalahan/'.$laporan->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda tidak dapat mendukung laporan Anda sendiri.');
        $this->assertSame(2, ReportSupport::where('report_id', $laporan->id)->count());
    }

    public function test_m10_batas_global_dukungan_per_akun_bukan_per_ip(): void
    {
        $akunPenuh = $this->warga('penuh@contoh.id');
        for ($i = 0; $i < 20; $i++) {
            $lain = $this->createReport(['status' => 'diteruskan', 'title' => "Laporan dukungan penuh {$i}"]);
            ReportSupport::forceCreate([
                'report_id' => $lain->id,
                'user_id' => $akunPenuh->id,
                'token_hash' => hash_hmac('sha256', Str::random(64), (string) config('app.key')),
                'ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key')),
            ]);
        }
        $target = $this->createReport(['status' => 'diteruskan', 'title' => 'Laporan target batas global']);

        $this->actingAs($akunPenuh);
        $this->post('/permasalahan/'.$target->public_id.'/dukung')
            ->assertSessionHas('support_error', fn ($pesan) => str_contains($pesan, 'Batas dukungan akun Anda'));

        // Akun lain di IP yang sama tidak ikut terkunci batas global.
        $this->gantiAkun($this->warga('belum-penuh@contoh.id'));
        $this->post('/permasalahan/'.$target->public_id.'/dukung')
            ->assertSessionHas('support_success');
    }

    // ---- r02 batas per akun + paginasi riwayat ----

    public function test_r02_batas_laporan_per_akun_20_per_24_jam(): void
    {
        $akun = $this->warga('rajin@contoh.id');
        for ($i = 0; $i < 20; $i++) {
            $this->createReport(['user_id' => $akun->id, 'title' => "Laporan akun rajin {$i}"]);
        }

        $this->actingAs($akun);
        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan ke dua puluh satu akun rajin',
            'reporter_wa' => '081200011122',
        ]))->assertStatus(429)->assertSessionHasErrors('reporter_wa');

        $this->assertSame(20, Report::where('user_id', $akun->id)->count());
    }

    public function test_r02_riwayat_saya_dipaginasi(): void
    {
        $akun = $this->warga('riwayat@contoh.id');
        for ($i = 0; $i < 12; $i++) {
            $this->createReport(['user_id' => $akun->id, 'title' => "Laporan riwayat {$i}"]);
        }

        $this->actingAs($akun);
        $halaman1 = $this->get('/riwayat')->assertOk()->viewData('laporanAkun');
        $this->assertSame(12, $halaman1->total());
        $this->assertSame(10, $halaman1->perPage());
        $this->assertCount(10, $halaman1->items());

        $halaman2 = $this->get('/riwayat?page=2')->assertOk()->viewData('laporanAkun');
        $this->assertCount(2, $halaman2->items());
    }

    // ---- r04 no-store + r06 foto pemilik ----

    public function test_r04_halaman_pribadi_no_store_private(): void
    {
        $akun = $this->warga('pribadi@contoh.id');
        $laporan = $this->createReport(['user_id' => $akun->id]);
        $this->actingAs($akun);

        foreach (['/lapor', '/riwayat', '/riwayat/'.$laporan->tracking_code] as $url) {
            $respons = $this->get($url)->assertOk();
            $this->assertStringContainsString(
                'no-store',
                (string) $respons->headers->get('Cache-Control'),
                "Cache-Control {$url} harus no-store"
            );
            $this->assertStringContainsString(
                'private',
                (string) $respons->headers->get('Cache-Control'),
                "Cache-Control {$url} harus private"
            );
        }
    }

    public function test_r06_foto_laporan_sendiri_boleh_dilihat_pemilik_akun(): void
    {
        $pemilik = $this->warga('foto-pemilik@contoh.id');
        Storage::disk('foto')->put('reports/foto-sendiri.jpg', 'isi-foto-uji');
        $laporan = $this->createReport([
            'user_id' => $pemilik->id,
            'status' => 'baru_masuk',
            'photo_path' => 'reports/foto-sendiri.jpg',
        ]);

        // Pemilik akun: foto laporan belum disetujui tetap boleh dilihat.
        $this->actingAs($pemilik);
        $this->get('/foto-laporan/'.$laporan->public_id)->assertOk();

        // Akun lain: tetap 404 (fail-closed).
        $this->gantiAkun($this->warga('foto-orang-lain@contoh.id'));
        $this->get('/foto-laporan/'.$laporan->public_id)->assertNotFound();
    }

    // ---- r09 kuota pengumuman lewat edit ----

    public function test_r09_kuota_pengumuman_tidak_terlewati_lewat_edit_kedaluwarsa(): void
    {
        $this->loginAdmin();
        for ($i = 0; $i < 5; $i++) {
            Pengumuman::create([
                'title' => "Pengumuman aktif {$i}",
                'body' => 'Isi pengumuman aktif.',
                'is_active' => true,
            ]);
        }
        $kedaluwarsa = Pengumuman::create([
            'title' => 'Pengumuman aktif tapi kedaluwarsa',
            'body' => 'Isi pengumuman kedaluwarsa.',
            'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);
        $this->assertSame(5, Pengumuman::active()->count());

        // Memperpanjang tanggalnya akan menjadikannya aktif ke-6: ditolak.
        $this->put(route('admin.pengumuman.update', $kedaluwarsa), [
            'versi_pengumuman' => AdminController::versiPengumuman($kedaluwarsa->fresh()),
            'title' => $kedaluwarsa->title,
            'body' => $kedaluwarsa->body,
            'is_active' => '1',
            'expires_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
        ])->assertSessionHas('error', fn ($pesan) => str_contains($pesan, 'Maksimal 5 pengumuman aktif'));

        $this->assertSame(5, Pengumuman::active()->count());
        $this->assertTrue($kedaluwarsa->fresh()->sudahKedaluwarsa());
    }

    // ---- r12 must_change kata sandi sama ----

    public function test_r12_must_change_kata_sandi_baru_sama_dengan_lama_error_bukan_sukses(): void
    {
        $admin = $this->loginAdmin(['must_change_password' => true]);

        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI,
            'password' => self::SANDI,
            'password_confirmation' => self::SANDI,
        ])->assertSessionHas('error', fn ($pesan) => str_contains($pesan, 'wajib menggantinya'))
            ->assertSessionMissing('success');

        $this->assertTrue((bool) $admin->fresh()->must_change_password);
    }

    // ---- r15 transisi demo ----

    public function test_r15_approve_dan_complete_laporan_demo_diblokir_hide_boleh(): void
    {
        $this->loginAdmin();
        $demoMenunggu = $this->createReport(['is_demo' => true, 'status' => 'menunggu_admin']);
        $demoDiteruskan = $this->createReport(['is_demo' => true, 'status' => 'diteruskan']);

        $this->post(route('admin.reports.approve', $demoMenunggu), [
            'dari_status' => 'menunggu_admin',
        ])->assertSessionHas('error', fn ($pesan) => str_contains($pesan, 'DATA DEMO'));
        $this->assertSame('menunggu_admin', $demoMenunggu->fresh()->status);

        $this->post(route('admin.reports.complete', $demoDiteruskan))
            ->assertSessionHas('error', fn ($pesan) => str_contains($pesan, 'DATA DEMO'));
        $this->assertSame('diteruskan', $demoDiteruskan->fresh()->status);

        // Hide tetap boleh untuk bersih-bersih daftar admin.
        $this->post(route('admin.reports.hide', $demoDiteruskan))
            ->assertSessionHas('success');
        $this->assertTrue((bool) $demoDiteruskan->fresh()->is_hidden);
    }
}
