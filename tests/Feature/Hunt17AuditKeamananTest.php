<?php

namespace Tests\Feature;

use App\Mail\AdminEmailChangeConfirmation;
use App\Mail\AdminEmailChangeRequested;
use App\Models\Report;
use App\Models\User;
use App\Services\WaGatewayOtpSender;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Tes perbaikan Hunt 17 — audit keamanan fokus + H17-M2/M3
 * (ZIP #82, bagian KEAMANAN + INFRA).
 *
 * - S-1: lockout GLOBAL per email (lintas IP) di login warga/admin.
 * - S-2: ganti email admin wajib verifikasi alamat baru +
 *   pemberitahuan ke alamat lama (sekaligus menutup H12-r19).
 * - S-3: verifikasi WA Riwayat + simpan laporan menolak nomor
 *   degeneratif (normalisasi '').
 * - H17-M2: WaGatewayOtpSender gagal tertutup (bukan throw di
 *   konstruktor) + deploy:check menolak WA_GATEWAY_URL non-https.
 * - H17-M3: deploy:check memeriksa tabel cache/sessions.
 * - S-4: deploy:check memeriksa ekstensi PHP + composer.json
 *   mensyaratkan ext-gd.
 * - R-4/R-7/R-9/R-10/R-11: pemeriksaan deploy:check baru.
 * - R-13: respons error (404) membawa header keamanan (CSP).
 * - R-5: surat pengantar tanpa kode lacak (diuji di
 *   AdminSuratPengantarTest yang diperbarui).
 */
class Hunt17AuditKeamananTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const EMAIL_WARGA = 'warga@contoh.id';

    private const SANDI_WARGA = 'Rahasia123!@#';

    private const EMAIL_ADMIN = 'admin@lampungcare.local';

    private const SANDI_ADMIN = 'admin123';

    /** Daftar trusted proxy bawaan bootstrap/app.php (untuk dipulihkan). */
    private array $proxiesBawaan = [
        '127.0.0.1',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        $this->seedLookupData();

        User::where('email', self::EMAIL_ADMIN)->first()
            ->update(['password' => Hash::make(self::SANDI_ADMIN)]);

        User::factory()->create([
            'email' => self::EMAIL_WARGA,
            'password' => Hash::make(self::SANDI_WARGA),
        ]);
    }

    protected function tearDown(): void
    {
        TrustProxies::at($this->proxiesBawaan);

        parent::tearDown();
    }

    /** Setel SEMUA config produksi ke nilai yang lolos deploy:check. */
    private function setProduksiValid(): void
    {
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
    }

    private function loginAdmin(): void
    {
        $this->actingAs(User::where('email', self::EMAIL_ADMIN)->first(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
    }

    // ------------------------------------------------------------------
    // S-1 — lockout global per email (lintas IP)
    // ------------------------------------------------------------------

    private function loginWargaGagal(string $ip, string $password = 'salah-salah')
    {
        \Illuminate\Support\Facades\Mail::fake();

        return $this->selesaikanBilaKodeMasuk($this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/masuk', [
                'email' => self::EMAIL_WARGA,
                'password' => $password,
                'captcha' => $this->captchaJawaban('/masuk'),
            ]));
    }

    private function loginAdminGagal(string $ip, string $email, string $password = 'salah-salah')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/admin/login', [
                'email' => $email,
                'password' => $password,
                'captcha' => $this->captchaJawaban('/admin/login'),
            ]);
    }

    public function test_lockout_global_warga_mengunci_lintas_ip_setelah_30_gagal(): void
    {
        // 29 gagal lintas IP (diisi langsung lewat RateLimiter,
        // pola AuthLockoutTest::isiBucket).
        for ($i = 0; $i < 29; $i++) {
            RateLimiter::hit('masuk-global:'.self::EMAIL_WARGA, 3600);
        }

        // Percobaan gagal ke-30 (dari IP pertama) mengenakan lockout
        // global — responsnya masih pesan kredensial generik.
        $this->loginWargaGagal('203.0.113.10')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertTrue(RateLimiter::tooManyAttempts('masuk-global:'.self::EMAIL_WARGA.':kunci', 1));
        $this->assertEqualsWithDelta(900, RateLimiter::availableIn('masuk-global:'.self::EMAIL_WARGA.':kunci'), 5);

        // Kata sandi BENAR dari IP lain tetap ditolak lockout global
        // (kunci per-(email, IP) saja tidak akan mengunci IP ini).
        $this->loginWargaGagal('203.0.113.99', self::SANDI_WARGA)
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertGuest();
    }

    public function test_lockout_global_warga_tidak_mengunci_di_bawah_30_gagal(): void
    {
        // 28 gagal + 1 gagal sungguhan = 29 — di bawah ambang 30.
        for ($i = 0; $i < 28; $i++) {
            RateLimiter::hit('masuk-global:'.self::EMAIL_WARGA, 3600);
        }

        $this->loginWargaGagal('203.0.113.10')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertSame(29, RateLimiter::attempts('masuk-global:'.self::EMAIL_WARGA));
        $this->assertFalse(RateLimiter::tooManyAttempts('masuk-global:'.self::EMAIL_WARGA.':kunci', 1));

        // Pemilik sah dari IP lain tetap bisa masuk dengan kata sandi benar.
        $this->loginWargaGagal('203.0.113.55', self::SANDI_WARGA)->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_login_warga_berhasil_menghapus_penghitung_global(): void
    {
        // 10 gagal (di bawah ambang) lalu login benar → penghitung
        // global dibersihkan seperti penghitung per-(email, IP).
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit('masuk-global:'.self::EMAIL_WARGA, 3600);
        }

        $this->loginWargaGagal('203.0.113.10', self::SANDI_WARGA)->assertRedirect('/');
        $this->assertAuthenticated();
        $this->assertSame(0, RateLimiter::attempts('masuk-global:'.self::EMAIL_WARGA));
    }

    public function test_lockout_global_admin_mengunci_lintas_ip_setelah_30_gagal(): void
    {
        $emailAdminDua = 'admin-dua@lampungcare.local';
        $admin = User::factory()->create([
            'email' => $emailAdminDua,
            'password' => Hash::make('Admin123!@#'),
        ]);
        $admin->role = 'admin';
        $admin->save();

        for ($i = 0; $i < 29; $i++) {
            RateLimiter::hit('admin-login-global:'.$emailAdminDua, 3600);
        }

        // Percobaan gagal ke-30 mengenakan lockout global admin.
        $this->loginAdminGagal('203.0.113.10', $emailAdminDua)
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        $this->assertTrue(RateLimiter::tooManyAttempts('admin-login-global:'.$emailAdminDua.':kunci', 1));

        // Kata sandi BENAR dari IP lain tetap ditolak lockout global.
        $this->loginAdminGagal('203.0.113.99', $emailAdminDua, 'Admin123!@#')
            ->assertSessionHasErrors(['email' => 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertGuest('admin');
    }

    // ------------------------------------------------------------------
    // S-2 — ganti email admin: konfirmasi alamat baru + beri tahu lama
    // ------------------------------------------------------------------

    /** Minta ganti email (Mail::fake) lalu kembalikan tautan konfirmasinya. */
    private function mintaGantiEmail(string $emailBaru = 'admin.baru@lampungcare.local'): string
    {
        Mail::fake();
        $this->loginAdmin();

        $this->post('/admin/pengaturan/email', [
            'email' => $emailBaru,
            'current_password' => self::SANDI_ADMIN,
        ])->assertRedirect()->assertSessionHas('success');

        $tautan = null;
        Mail::assertSent(AdminEmailChangeConfirmation::class, function ($mail) use ($emailBaru, &$tautan) {
            $tautan = $mail->tautan;

            return $mail->hasTo($emailBaru);
        });
        Mail::assertSent(AdminEmailChangeRequested::class, fn ($mail) => $mail->hasTo(self::EMAIL_ADMIN));

        $this->assertNotNull($tautan, 'Tautan konfirmasi tidak terkirim ke email baru.');

        return $tautan;
    }

    public function test_ganti_email_aktif_sesudah_tautan_konfirmasi_diklik(): void
    {
        $tautan = $this->mintaGantiEmail();

        // Email BELUM berubah sebelum tautan diklik.
        $this->assertNotNull(User::where('email', self::EMAIL_ADMIN)->first());
        $this->assertNull(User::where('email', 'admin.baru@lampungcare.local')->first());

        $this->get($tautan)
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('success', 'Email berhasil diubah menjadi admin.baru@lampungcare.local.');

        $this->assertNotNull(User::where('email', 'admin.baru@lampungcare.local')->first());
        $this->assertNull(User::where('email', self::EMAIL_ADMIN)->first());
        // Alamat lama dan baru dicatat di audit log saat diterapkan.
        $this->assertDatabaseHas('admin_audit_logs', [
            'aksi' => 'ganti_email',
            'detail' => self::EMAIL_ADMIN.' → admin.baru@lampungcare.local',
        ]);
    }

    public function test_tautan_konfirmasi_tidak_bisa_dipakai_ulang(): void
    {
        $tautan = $this->mintaGantiEmail();

        $this->get($tautan)->assertRedirect(route('admin.settings'));

        // Klik kedua: email lama sudah berubah → tautan tidak berlaku.
        $this->get($tautan)
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error');

        $this->assertSame(1, User::where('email', 'admin.baru@lampungcare.local')->count());
        $this->assertSame(1, \App\Models\AdminAuditLog::where('aksi', 'ganti_email')->count());
    }

    public function test_tautan_konfirmasi_kedaluwarsa_ditolak(): void
    {
        $this->loginAdmin();

        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->subMinute(),
            ['email_lama' => self::EMAIL_ADMIN, 'email_baru' => 'admin.baru@lampungcare.local']
        );

        $this->get($tautan)->assertForbidden();
        $this->assertNotNull(User::where('email', self::EMAIL_ADMIN)->first());
    }

    public function test_tautan_konfirmasi_ditolak_bila_email_lama_sudah_berubah(): void
    {
        $tautan = $this->mintaGantiEmail();

        // Email berubah lewat jalur lain sebelum tautan diklik.
        User::where('email', self::EMAIL_ADMIN)->first()
            ->update(['email' => 'admin.lain@lampungcare.local']);

        $this->get($tautan)
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error');

        $this->assertNotNull(User::where('email', 'admin.lain@lampungcare.local')->first());
        $this->assertNull(User::where('email', 'admin.baru@lampungcare.local')->first());
    }

    public function test_tamu_tidak_bisa_konfirmasi_email(): void
    {
        $tautan = URL::temporarySignedRoute(
            'admin.settings.email.confirm',
            now()->addMinutes(60),
            ['email_lama' => self::EMAIL_ADMIN, 'email_baru' => 'admin.baru@lampungcare.local']
        );

        $this->get($tautan)->assertRedirect('/admin/login');
        $this->assertNotNull(User::where('email', self::EMAIL_ADMIN)->first());
    }

    // ------------------------------------------------------------------
    // S-3 — nomor degeneratif ditolak (verify Riwayat + simpan laporan)
    // ------------------------------------------------------------------

    public function test_normalisasi_wa_degeneratif_kosong_dan_berbagi_hash(): void
    {
        $this->assertSame('', Report::normalisasiWa('6200000000'));
        $this->assertSame('', Report::normalisasiWa('6200000001'));
        $this->assertSame('081234567890', Report::normalisasiWa('081234567890'));
        // S-3: semua degeneratif berbagi satu hash — sembuh oleh
        // penolakan saat simpan + saat verify, bukan dengan mengubah
        // hashWa() (lihat komentar di Report::hashWa()).
        $this->assertSame(Report::hashWa('6200000000'), Report::hashWa('6200000001'));
        $this->assertNotSame(Report::hashWa('6200000000'), Report::hashWa('081234567890'));
    }

    public function test_riwayat_verify_menolak_wa_degeneratif_tersimpan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Laporan telanjur tersimpan dengan WA degeneratif (dibuat
        // langsung di DB — store kini menolaknya, lihat tes di bawah).
        $report = $this->createReport(['reporter_wa' => '6200000000']);

        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '6200000000',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertSessionHasErrors(['kode' => \App\Http\Controllers\RiwayatController::PESAN_TIDAK_COCOK]);

        // Flag verifikasi tidak terpasang — halaman show menolak.
        $this->get('/riwayat/'.$report->tracking_code)->assertRedirect(route('riwayat.index'));
    }

    public function test_riwayat_verify_menolak_wa_degeneratif_input(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        // WA tersimpan normal, tapi INPUT degeneratif — normalisasi
        // input '' harus ditolak, bukan dicocokkan.
        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '6200000000',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertSessionHasErrors(['kode' => \App\Http\Controllers\RiwayatController::PESAN_TIDAK_COCOK]);

        $this->get('/riwayat/'.$report->tracking_code)->assertRedirect(route('riwayat.index'));
    }

    public function test_store_menolak_wa_degeneratif(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        foreach (['6200000000', '6200000001'] as $waDegeneratif) {
            $this->post('/lapor', $this->validPayload(['reporter_wa' => $waDegeneratif]))
                ->assertSessionHasErrors('reporter_wa');
        }

        $this->assertSame(0, Report::count());
    }

    // ------------------------------------------------------------------
    // H17-M2 — WaGatewayOtpSender gagal tertutup + deploy:check
    // ------------------------------------------------------------------

    public function test_wa_gateway_sender_tidak_melempar_dan_gagal_tertutup_bila_url_http(): void
    {
        config(['otp.driver' => 'wa-gateway', 'otp.wa_gateway.url' => 'http://gateway.contoh/kirim']);

        // Konstruktor TIDAK BOLEH melempar (H17-M2): AuthController
        // meng-inject OtpSender di konstruktornya, jadi throw di sini
        // membuat SEMUA route auth 500.
        $sender = new WaGatewayOtpSender();

        // send() gagal TERTUTUP (return false) — token tidak dikirim
        // lewat HTTP polos, tidak ada HTTP call yang dilakukan.
        $this->assertFalse($sender->send('081234567890', '123456', self::EMAIL_WARGA));
    }

    public function test_deploy_check_gagal_bila_wa_gateway_url_http_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['otp.driver' => 'wa-gateway', 'otp.wa_gateway.url' => 'http://gateway.contoh/kirim']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('WA_GATEWAY_URL bukan https')
            ->assertExitCode(1);
    }

    public function test_deploy_check_lolos_bila_wa_gateway_url_https_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['otp.driver' => 'wa-gateway', 'otp.wa_gateway.url' => 'https://gateway.contoh/kirim']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    // ------------------------------------------------------------------
    // H17-M3 — deploy:check memeriksa tabel cache/sessions
    // ------------------------------------------------------------------

    public function test_deploy_check_gagal_bila_tabel_cache_hilang_di_produksi(): void
    {
        $this->setProduksiValid();
        Schema::drop('cache');

        $this->artisan('deploy:check')
            ->expectsOutputToContain("tabel 'cache' TIDAK ADA") // Hunt 31 A-r03: tabel efektif disebut
            ->assertExitCode(1);
    }

    public function test_deploy_check_gagal_bila_tabel_sessions_hilang_di_produksi(): void
    {
        $this->setProduksiValid();
        Schema::drop('sessions');

        $this->artisan('deploy:check')
            ->expectsOutputToContain("tabel sesi 'sessions' TIDAK ADA") // Hunt 31 A-r03
            ->assertExitCode(1);
    }

    // ------------------------------------------------------------------
    // S-4 — ekstensi PHP + ext-gd di composer.json
    // ------------------------------------------------------------------

    public function test_composer_json_mensyaratkan_ext_gd(): void
    {
        $data = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertSame('*', $data['require']['ext-gd'] ?? null);
        $this->assertSame('*', $data['require']['ext-exif'] ?? null);
    }

    public function test_ekstensi_php_yang_diperiksa_deploy_check_tersedia(): void
    {
        // deploy:check menggagalkan produksi bila salah satu hilang —
        // lingkungan tes (dan produksi) wajib memilikinya.
        foreach (['gd', 'exif', 'mbstring', 'pdo_sqlite', 'openssl'] as $ekstensi) {
            $this->assertTrue(extension_loaded($ekstensi), "Ekstensi PHP '{$ekstensi}' tidak dimuat.");
        }
    }

    // ------------------------------------------------------------------
    // R-4 / R-7 / R-9 / R-10 / R-11 — pemeriksaan deploy:check baru
    // ------------------------------------------------------------------

    public function test_deploy_check_gagal_bila_app_url_https_tapi_session_secure_false(): void
    {
        $this->setProduksiValid();
        config(['session.secure' => false]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_URL sudah https')
            ->assertExitCode(1);
    }

    public function test_deploy_check_memperingatkan_bila_masih_ada_laporan_demo_di_produksi(): void
    {
        $this->setProduksiValid();
        $report = $this->createReport();
        $report->forceFill(['is_demo' => true])->save();

        $this->artisan('deploy:check')
            ->expectsOutputToContain('demo:clear')
            ->assertExitCode(0);
    }

    public function test_deploy_check_gagal_bila_app_key_format_salah_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['app.key' => 'secret']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_KEY tidak valid')
            ->assertExitCode(1);
    }

    public function test_deploy_check_gagal_bila_app_key_base64_pendek_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['app.key' => 'base64:'.base64_encode('pendek')]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_KEY tidak valid')
            ->assertExitCode(1);
    }

    public function test_deploy_check_memperingatkan_bila_gemini_api_key_kosong_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['services.gemini.key' => '']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('GEMINI_API_KEY kosong')
            ->assertExitCode(0);
    }

    public function test_deploy_check_gagal_bila_file_sqlite_tidak_ada_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['database.connections.sqlite.database' => database_path('tidak-ada-hunt17.sqlite')]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('File database SQLite')
            ->assertExitCode(1);
    }

    public function test_deploy_check_gagal_bila_ada_migrasi_pending_di_produksi(): void
    {
        $this->setProduksiValid();

        // Satu file migrasi baru yang belum dijalankan — dihapus lagi
        // di finally supaya tidak mencemari repo / suite lain.
        $path = database_path('migrations/9999_99_99_999999_hunt17_tes_pending.php');

        try {
            file_put_contents($path, "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration {\n    public function up(): void {}\n    public function down(): void {}\n};\n");

            $this->artisan('deploy:check')
                ->expectsOutputToContain('migrasi yang belum dijalankan')
                ->assertExitCode(1);
        } finally {
            @unlink($path);
        }
    }

    // ------------------------------------------------------------------
    // R-13 — respons error membawa header keamanan (CSP)
    // ------------------------------------------------------------------

    public function test_respons_404_membawa_header_csp(): void
    {
        $response = $this->get('/rute-yang-pasti-tidak-ada-hunt17');

        $response->assertNotFound();
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        $this->assertSame('camera=(), microphone=(), geolocation=()', $response->headers->get('Permissions-Policy'));
    }

    public function test_respons_normal_tetap_membawa_header_csp(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->get('/');

        $response->assertOk();
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
    }
}
