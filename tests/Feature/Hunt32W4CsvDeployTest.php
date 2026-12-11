<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Report;
use App\Models\User;
use App\Support\MailerAman;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt Putaran 32 wilayah 4 (ZIP #120):
 * A-r02/B32-r05 ekspor CSV cek ulang akses per 10 baris / 2 detik
 * dengan cakupan EnsureAdmin (ganti kata sandi, sesi dicabut, akun
 * jadi demo); C-r06 catatan di berkas parsial; A-r04 deploy:check
 * SMTP nilai efektif sesudah ConfigurationUrlParser (scheme
 * tls/ssl/starttls tidak sah, query + komponen kosong dinilai);
 * A-r05/B32-r06 siklus failover sebagian mailer/cache/queue.
 */
class Hunt32W4CsvDeployTest extends TestCase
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

    private function loginStaf(string $peran = User::PERAN_ADMIN, ?int $loginPada = null): User
    {
        $staf = new User([
            'name' => 'Staf Hunt32W4 '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'hunt32w4-'.$peran.'-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        // Sesi login NYATA selalu membawa kunci login_admin_*
        // (ditulis SessionGuard saat login — sinyal yang sama
        // dipakai EnsureAdmin); actingAs tidak menulisnya.
        $this->withSession([
            'admin_login_at' => $loginPada ?? now()->timestamp,
            'login_admin_'.sha1(\Illuminate\Auth\SessionGuard::class) => $staf->id,
        ]);

        return $staf->fresh();
    }

    /** Jalankan callback stream dan tangkap isi parsial + exception. */
    private function jalankanStreamParsial($respons): array
    {
        $callback = $respons->baseResponse->getCallback();
        $levelBuffer = ob_get_level();
        ob_start();
        $exception = null;
        try {
            $callback();
        } catch (\Throwable $e) {
            $exception = $e;
        }
        $isi = '';
        while (ob_get_level() > $levelBuffer) {
            $isi = ob_get_clean().$isi;
        }

        return [$isi, $exception];
    }

    // ---------- A-r02/B32-r05 + C-r06: ekspor CSV ----------

    public function test_ekspor_peran_dicabut_di_tengah_potongan_berhenti_maks_10_baris_dengan_catatan(): void
    {
        $moderator = $this->loginStaf(User::PERAN_MODERATOR);
        $contoh = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $baris = $contoh->getAttributes();
        unset($baris['id']);
        for ($i = 0; $i < 100; $i++) {
            $salinan = $baris;
            $salinan['public_id'] = str_pad(dechex($i + 1), 16, '0', STR_PAD_LEFT);
            $salinan['tracking_code'] = 'LC-H32-'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            DB::table('reports')->insert($salinan);
        }

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        // Cabut peran tepat sesudah query potongan pertama selesai —
        // dulu sisa 100 baris potongan tetap terkirim.
        $sudahDicabut = false;
        DB::listen(function ($query) use ($moderator, &$sudahDicabut) {
            if ($sudahDicabut) {
                return;
            }
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "reports"') && str_contains($sql, '"reports"."id" in')) {
                $sudahDicabut = true;
                DB::table('users')->where('id', $moderator->id)
                    ->update(['peran' => User::PERAN_PETUGAS]);
            }
        });

        [$isi, $exception] = $this->jalankanStreamParsial($respons);
        $this->assertTrue($sudahDicabut);
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('akses ekspor', $exception->getMessage());
        // C-r06: berkas parsial membawa catatan jujur, tanpa data.
        $this->assertStringContainsString('CATATAN: ekspor dihentikan di tengah unduhan karena akses berubah', $isi);
        $this->assertStringContainsString('TIDAK LENGKAP', $isi);

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('GAGAL/terputus sesudah 10 baris', $audit->detail);
        $this->assertStringContainsString('akses ekspor akun sudah tidak berlaku', $audit->detail);
    }

    public function test_ekspor_kata_sandi_diganti_sesudah_login_menghentikan_stream(): void
    {
        $admin = $this->loginStaf(User::PERAN_ADMIN, now()->subHour()->timestamp);
        // Hook saving mencatat password_changed_at saat akun dibuat;
        // keadaan awal tes: belum pernah ganti sesudah login.
        DB::table('users')->where('id', $admin->id)->update(['password_changed_at' => null]);
        // Guard men-cache user lama di memori antar-request dalam
        // satu tes (artefak harness) — paksa baca fresh dari DB.
        $this->app['auth']->forgetGuards();
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        // Kata sandi diganti (sesi lama dicurigai bocor) sesudah
        // ekspor dimulai: EnsureAdmin menolak request berikutnya,
        // stream yang berjalan juga wajib berhenti.
        DB::table('users')->where('id', $admin->id)
            ->update(['password_changed_at' => now()]);

        [$isi, $exception] = $this->jalankanStreamParsial($respons);
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('kata sandi diganti', $exception->getMessage());
        $this->assertStringContainsString('CATATAN: ekspor dihentikan di tengah unduhan', $isi);

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('GAGAL/terputus sesudah 0 baris', $audit->detail);
        $this->assertStringContainsString('kata sandi akun diganti sesudah sesi pengekspor login', $audit->detail);
    }

    public function test_ekspor_login_sesudah_ganti_kata_sandi_tetap_jalan(): void
    {
        $admin = $this->loginStaf();
        DB::table('users')->where('id', $admin->id)
            ->update(['password_changed_at' => now()->subHour()]);
        $laporan = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $isi = (string) $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString($laporan->public_id, $isi);
        $this->assertStringNotContainsString('CATATAN: ekspor dihentikan', $isi);
    }

    public function test_ekspor_akun_jadi_demo_di_tengah_unduhan_menghentikan_stream(): void
    {
        $admin = $this->loginStaf();
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();

        DB::table('users')->where('id', $admin->id)->update(['is_demo' => 1]);

        [$isi, $exception] = $this->jalankanStreamParsial($respons);
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('akun demo', $exception->getMessage());
        $this->assertStringContainsString('CATATAN: ekspor dihentikan di tengah unduhan', $isi);

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('akun pengekspor menjadi akun demo', $audit->detail);
    }

    public function test_ekspor_sesi_dicabut_di_tengah_unduhan_menghentikan_stream(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions', 'session.connection' => null]);
        $admin = $this->loginStaf();
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        // Baris sesi sungguhan untuk sesi login ini (payload format
        // DatabaseSessionHandler), cookie menunjuk id yang sama.
        $idSesi = session()->getId();
        DB::table('sessions')->insert([
            'id' => $idSesi,
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize(session()->all())),
            'last_activity' => now()->timestamp,
        ]);
        $this->withCookie((string) config('session.cookie'), $idSesi);

        $respons = $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI]);
        $respons->assertOk();
        $this->assertTrue(DB::table('sessions')->where('id', $idSesi)->exists());

        // Pencabutan sesi = baris sessions dihapus.
        DB::table('sessions')->where('id', $idSesi)->delete();

        [$isi, $exception] = $this->jalankanStreamParsial($respons);
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('sesi dicabut', $exception->getMessage());
        $this->assertStringContainsString('CATATAN: ekspor dihentikan di tengah unduhan', $isi);

        $audit = AdminAuditLog::where('aksi', 'ekspor_laporan')->sole();
        $this->assertStringContainsString('sesi pengekspor dicabut', $audit->detail);
    }

    public function test_ekspor_sehat_wa_tersamar_dan_sel_formula_dinetralisasi(): void
    {
        $this->loginStaf();
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'description' => '=2+2 formula jahat',
            'reporter_wa' => '081234567890',
        ]);

        $isi = (string) $this->post('/admin/laporan/ekspor', ['current_password' => self::SANDI])
            ->assertOk()->streamedContent();
        $this->assertStringNotContainsString('081234567890', $isi);
        $this->assertStringContainsString("'=2+2 formula jahat", $isi);
        $this->assertStringNotContainsString('CATATAN: ekspor dihentikan', $isi);
    }

    // ---------- A-r04: deploy:check SMTP efektif ----------

    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            'session.connection' => null,
            'session.table' => 'sessions',
            'session.block' => 10,
            'cache.default' => 'database',
            'cache.stores.database' => [
                'driver' => 'database', 'connection' => null, 'table' => 'cache',
                'lock_connection' => null, 'lock_table' => null,
            ],
            'queue.default' => 'sync',
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp', 'scheme' => null, 'url' => null,
                'host' => 'smtp.gmail.com', 'port' => 587,
                'username' => 'lampungcare@gmail.com', 'password' => 'kata-sandi-aplikasi',
            ],
            'mail.from.address' => 'lampungcare@gmail.com',
            'services.mailgun' => null,
            'services.cloudflare' => null,
        ]);
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    private function jalankanDeployCheck(): array
    {
        $kode = Artisan::call('deploy:check');

        return [$kode, Artisan::output()];
    }

    public function test_deploy_smtp_scheme_tls_ssl_starttls_tidak_sah(): void
    {
        foreach (['tls', 'ssl', 'starttls', 'SMTP', 'banana'] as $scheme) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.scheme' => $scheme]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(1, $kode, "scheme {$scheme}: {$keluaran}");
            $this->assertStringContainsString('scheme-nya tidak sah (mail.mailers.smtp.scheme', $keluaran);
        }
        foreach (['smtp', 'smtps', null, ''] as $scheme) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.scheme' => $scheme]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, 'scheme '.var_export($scheme, true).": {$keluaran}");
        }
    }

    public function test_deploy_smtp_url_scheme_menjadi_transport_hanya_smtp_sah(): void
    {
        foreach (['smtps://pengguna:sandi@smtp.gmail.com:465', 'tls://pengguna:sandi@smtp.gmail.com:587', 'ssl://pengguna:sandi@smtp.gmail.com:465', ''] as $url) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.url' => $url]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(1, $kode, "url {$url}: {$keluaran}");
            $this->assertStringContainsString('transport efektifnya', $keluaran);
        }

        // MAIL_URL sah tetap lolos, kredensial hanya di url.
        $this->setProduksiValid();
        config(['mail.mailers.smtp' => [
            'transport' => 'smtp', 'scheme' => null,
            'url' => 'smtp://lampungcare%40gmail.com:kata-sandi@smtp.gmail.com:587',
            'host' => '', 'port' => null, 'username' => '', 'password' => '',
        ]]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }

    public function test_deploy_smtp_komponen_query_dan_kosong_dinilai_efektif(): void
    {
        // Query menimpa segalanya di runtime.
        $kasusGagal = [
            'smtp://u:p@smtp.gmail.com:587?scheme=tls' => 'scheme-nya tidak sah',
            'smtp://u:p@smtp.gmail.com:587?port=99999' => 'port-nya tidak sah',
            'smtp://u:p@smtp.gmail.com:587?port=' => 'port-nya tidak sah',
            'smtp://u:p@smtp.gmail.com:587?username=' => 'username-nya kosong',
            'smtp://u:p@smtp.gmail.com:587?password=' => 'kata sandinya kosong',
            'smtp://u:p@smtp.gmail.com:587?host=' => 'host-nya kosong',
            // Komponen kosong menimpa field terisi.
            'smtp://@smtp.gmail.com:587' => 'username-nya kosong',
            'smtp://pengguna:@smtp.gmail.com:587' => 'kata sandinya kosong',
        ];
        foreach ($kasusGagal as $url => $frasa) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.url' => $url]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(1, $kode, "url {$url}: {$keluaran}");
            $this->assertStringContainsString($frasa, $keluaran, "url {$url}");
        }

        // Query sah (smtps + 465) lolos; komponen password tidak ada
        // di url berarti field password tetap dipakai runtime.
        foreach ([
            'smtp://u:p@smtp.gmail.com:587?scheme=smtps&port=465',
            'smtp://pengguna@smtp.gmail.com:587',
        ] as $url) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.url' => $url]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, "url {$url}: {$keluaran}");
        }

        // Port string kosong di field juga TypeError runtime.
        $this->setProduksiValid();
        config(['mail.mailers.smtp.port' => '']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('port-nya tidak sah', $keluaran);
    }

    public function test_deploy_smtp_encryption_diabaikan_diperingatkan_bukan_dinilai(): void
    {
        foreach (['tls', 'ssl', 'starttls', 'banana'] as $enkripsi) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.encryption' => $enkripsi]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            // Runtime mengabaikan field ini: bukan kegagalan, tapi
            // peringatan jujur supaya tidak rasa aman palsu.
            $this->assertSame(0, $kode, "encryption {$enkripsi}: {$keluaran}");
            $this->assertStringContainsString('DIABAIKAN Laravel/Symfony', $keluaran);
        }
    }

    // ---------- A-r05/B32-r06: siklus failover sebagian ----------

    public function test_siklus_sebagian_mailer_di_samping_daun_sehat_terdeteksi(): void
    {
        $this->setProduksiValid();
        config([
            'mail.default' => 'a',
            'mail.mailers.a' => ['transport' => 'failover', 'mailers' => ['b', 'c']],
            'mail.mailers.b' => ['transport' => 'failover', 'mailers' => ['a']],
            'mail.mailers.c' => ['transport' => 'smtp', 'scheme' => null, 'url' => null,
                'host' => 'smtp.gmail.com', 'port' => 587,
                'username' => 'lampungcare@gmail.com', 'password' => 'kata-sandi-aplikasi'],
        ]);
        $masalah = MailerAman::masalahRantai('a');
        $this->assertNotSame([], $masalah);
        $this->assertStringContainsString('bersiklus pada jalur a → b → a', implode(' ', $masalah));
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus pada jalur a → b → a', $keluaran);

        // Menunjuk diri di samping daun juga siklus.
        config(['mail.mailers.b' => ['transport' => 'roundrobin', 'mailers' => ['b']]]);
        $this->assertStringContainsString(
            'bersiklus pada jalur a → b → b',
            implode(' ', MailerAman::masalahRantai('a'))
        );
    }

    public function test_siklus_sebagian_cache_dan_queue_terdeteksi(): void
    {
        $this->setProduksiValid();
        config([
            'cache.default' => 'ca',
            'cache.stores.ca' => ['driver' => 'failover', 'stores' => ['cb', 'cc']],
            'cache.stores.cb' => ['driver' => 'failover', 'stores' => ['ca']],
            'cache.stores.cc' => ['driver' => 'database', 'connection' => null, 'table' => 'cache',
                'lock_connection' => null, 'lock_table' => null],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('rantai store cache bersiklus pada jalur ca → cb → ca', $keluaran);

        $this->setProduksiValid();
        config([
            'queue.default' => 'qa',
            'queue.connections.qa' => ['driver' => 'failover', 'connections' => ['qb', 'qc']],
            'queue.connections.qb' => ['driver' => 'failover', 'connections' => ['qa']],
            'queue.connections.qc' => ['driver' => 'sync'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('rantai koneksi queue bersiklus pada jalur qa → qb → qa', $keluaran);
    }

    public function test_rantai_tanpa_siklus_dan_dag_berbagi_anak_tetap_lolos(): void
    {
        // DAG sehat: b dan c berbagi anak smtp yang sama — bukan siklus.
        $this->setProduksiValid();
        config([
            'mail.default' => 'a',
            'mail.mailers.a' => ['transport' => 'failover', 'mailers' => ['b', 'c']],
            'mail.mailers.b' => ['transport' => 'failover', 'mailers' => ['smtp']],
            'mail.mailers.c' => ['transport' => 'roundrobin', 'mailers' => ['smtp']],
            'cache.default' => 'ca',
            'cache.stores.ca' => ['driver' => 'failover', 'stores' => ['cb', 'cc']],
            'cache.stores.cb' => ['driver' => 'failover', 'stores' => ['database']],
            'cache.stores.cc' => ['driver' => 'failover', 'stores' => ['database']],
            'queue.default' => 'qa',
            'queue.connections.qa' => ['driver' => 'failover', 'connections' => ['qb', 'qc']],
            'queue.connections.qb' => ['driver' => 'failover', 'connections' => ['sync']],
            'queue.connections.qc' => ['driver' => 'failover', 'connections' => ['sync']],
        ]);
        $this->assertSame([], MailerAman::masalahRantai('a'));
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }
}
