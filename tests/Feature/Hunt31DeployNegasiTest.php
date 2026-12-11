<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Setting;
use App\Services\AiAgent\UrgencyAssessor;
use App\Support\MailerAman;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 31 — A-r02 siklus failover tanpa daun, A-r03 tabel
 * cache/cache_locks/sesi dari definisi efektif, A-r04/B-r06/C-r07
 * kredensial mailgun/cloudflare + SMTP via url + port/enkripsi +
 * pesan kunci config, A-r05/B-r01 negasi AI, B-r02 GLOB radikal Yi. */
class Hunt31DeployNegasiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
        Setting::flushCache();
    }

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

    // --- A-r02: siklus failover mailer/queue tanpa daun ---

    public function test_siklus_failover_mailer_tanpa_daun_dilaporkan(): void
    {
        $this->setProduksiValid();
        config([
            'mail.default' => 'a',
            'mail.mailers.a' => ['transport' => 'failover', 'mailers' => ['b']],
            'mail.mailers.b' => ['transport' => 'roundrobin', 'mailers' => ['a']],
        ]);
        $this->assertNotSame([], MailerAman::masalahRantai('a'));
        $this->assertStringContainsString('bersiklus/tidak punya transport daun', implode(' ', MailerAman::masalahRantai('a')));
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus/tidak punya transport daun', $keluaran);

        // Menunjuk diri sendiri.
        $this->setProduksiValid();
        config([
            'mail.default' => 'a',
            'mail.mailers.a' => ['transport' => 'failover', 'mailers' => ['a']],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus/tidak punya transport daun', $keluaran);

        // Hunt 32 A-r05: cabang siklus di samping daun sehat kini
        // TETAP dilaporkan (deteksi siklus per jalur, bukan daun global).
        $this->setProduksiValid();
        config([
            'mail.default' => 'a',
            'mail.mailers.a' => ['transport' => 'failover', 'mailers' => ['smtp', 'b']],
            'mail.mailers.b' => ['transport' => 'failover', 'mailers' => ['a']],
        ]);
        $this->assertStringContainsString('bersiklus pada jalur a → b → a', implode(' ', MailerAman::masalahRantai('a')));
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus pada jalur a → b → a', $keluaran);
    }

    public function test_siklus_failover_queue_dan_cache_tanpa_daun_gagal(): void
    {
        // Queue bersiklus tanpa daun: dulu hijau, tak ada cek menyala.
        $this->setProduksiValid();
        config([
            'queue.default' => 'qa',
            'queue.connections.qa' => ['driver' => 'failover', 'connections' => ['qb']],
            'queue.connections.qb' => ['driver' => 'failover', 'connections' => ['qa']],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus/tidak punya driver daun', $keluaran);

        // Cache bersiklus tetap tertangkap (tidak regresi).
        $this->setProduksiValid();
        config([
            'cache.default' => 'ca',
            'cache.stores.ca' => ['driver' => 'failover', 'stores' => ['cb']],
            'cache.stores.cb' => ['driver' => 'failover', 'stores' => ['ca']],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bersiklus/tidak punya driver daun', $keluaran);
    }

    // --- A-r03: tabel cache/cache_locks/sesi definisi efektif ---

    public function test_tabel_cache_dan_lock_dari_definisi_store_aktif(): void
    {
        // Tabel cache kustom tidak ada (tabel 'cache' bawaan ada).
        $this->setProduksiValid();
        config(['cache.stores.database.table' => 'cache_prod']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("tabel 'cache_prod' TIDAK ADA", $keluaran);

        // Tabel kunci kustom tidak ada.
        $this->setProduksiValid();
        config(['cache.stores.database.lock_table' => 'cache_locks_prod']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("tabel kunci 'cache_locks_prod' TIDAK ADA", $keluaran);

        // Tabel kustom yang benar-benar ada: lolos walau namanya
        // bukan 'cache'/'cache_locks'.
        $this->setProduksiValid();
        Schema::create('cache_prod', fn (Blueprint $t) => $t->string('key')->primary());
        Schema::create('cache_locks_prod', fn (Blueprint $t) => $t->string('key')->primary());
        try {
            config([
                'cache.stores.database.table' => 'cache_prod',
                'cache.stores.database.lock_table' => 'cache_locks_prod',
            ]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, $keluaran);
        } finally {
            Schema::dropIfExists('cache_prod');
            Schema::dropIfExists('cache_locks_prod');
        }
    }

    public function test_tabel_cache_sesi_pada_koneksi_definisi_bukan_default(): void
    {
        config(['database.connections.kedua' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);

        // Koneksi kedua belum termigrasi: tabel cache ada di default
        // tetapi tidak di koneksi definisi store -> gagal.
        $this->setProduksiValid();
        config(['cache.stores.database.connection' => 'kedua']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("tabel 'cache' TIDAK ADA pada koneksi 'kedua'", $keluaran);
        $this->assertStringContainsString("tabel kunci 'cache_locks' TIDAK ADA pada koneksi 'kedua'", $keluaran);

        // Tabel sesi kustom tidak ada.
        $this->setProduksiValid();
        config(['session.table' => 'sesi_prod']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("tabel sesi 'sesi_prod' TIDAK ADA", $keluaran);

        // Semua tabel ada pada koneksi/nama definisi: lolos.
        Schema::connection('kedua')->create('cache', fn (Blueprint $t) => $t->string('key')->primary());
        Schema::connection('kedua')->create('cache_locks', fn (Blueprint $t) => $t->string('key')->primary());
        Schema::connection('kedua')->create('sesi_prod', fn (Blueprint $t) => $t->string('id')->primary());
        $this->setProduksiValid();
        config([
            'cache.stores.database.connection' => 'kedua',
            'session.connection' => 'kedua',
            'session.table' => 'sesi_prod',
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }

    // --- A-r04/B-r06: kredensial mailgun/cloudflare ---

    public function test_kredensial_mailgun_dan_cloudflare_diperiksa(): void
    {
        // Mailgun tanpa secret/domain: dulu hijau.
        $this->setProduksiValid();
        config([
            'mail.default' => 'mg',
            'mail.mailers.mg' => ['transport' => 'mailgun'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bertransport mailgun tapi kredensialnya kosong (services.mailgun.secret/services.mailgun.domain', $keluaran);

        // services.mailgun terisi: lolos.
        config(['services.mailgun' => ['secret' => 'kunci', 'domain' => 'mg.contoh.id']]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);

        // Secret+domain pada definisi mailer: lolos tanpa services.
        $this->setProduksiValid();
        config([
            'mail.default' => 'mg',
            'mail.mailers.mg' => ['transport' => 'mailgun', 'secret' => 'kunci', 'domain' => 'mg.contoh.id'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);

        // Secret di definisi tetapi domain kosong: MailManager
        // memakai definisi utuh, services tidak menolong -> gagal.
        config([
            'mail.mailers.mg' => ['transport' => 'mailgun', 'secret' => 'kunci'],
            'services.mailgun' => ['secret' => 'kunci', 'domain' => 'mg.contoh.id'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('mail.mailers.mg.secret/mail.mailers.mg.domain', $keluaran);

        // Cloudflare tanpa token/account: dulu hijau.
        $this->setProduksiValid();
        config([
            'mail.default' => 'cf',
            'mail.mailers.cf' => ['transport' => 'cloudflare'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('bertransport cloudflare tapi kredensialnya kosong (services.cloudflare.account_id/services.cloudflare.token', $keluaran);

        // services.cloudflare terisi: lolos.
        config(['services.cloudflare' => ['account_id' => 'akun', 'token' => 'token']]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);

        // account_id+token pada definisi mailer: lolos tanpa services.
        $this->setProduksiValid();
        config([
            'mail.default' => 'cf',
            'mail.mailers.cf' => ['transport' => 'cloudflare', 'account_id' => 'akun', 'token' => 'token'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
    }

    // --- A-r04/B-r06/C-r07: SMTP url/port/enkripsi/pesan ---

    public function test_smtp_via_url_tidak_gagal_palsu(): void
    {
        // Kredensial hanya di url (MAIL_URL): field terpisah kosong.
        $this->setProduksiValid();
        config(['mail.mailers.smtp' => [
            'transport' => 'smtp', 'scheme' => null,
            'url' => 'smtp://lampungcare%40gmail.com:kata-sandi@smtp.gmail.com:587',
            'host' => '', 'port' => null, 'username' => '', 'password' => '',
        ]]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);

        // URL tanpa kata sandi + field password kosong: tetap gagal.
        config(['mail.mailers.smtp.url' => 'smtp://lampungcare%40gmail.com@smtp.gmail.com:587']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('mail.mailers.smtp.password kosong', $keluaran);
    }

    public function test_port_dan_enkripsi_smtp_tidak_sah_gagal(): void
    {
        foreach (['abc', 0, 65536, -1] as $port) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.port' => $port]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(1, $kode, "port {$port}: {$keluaran}");
            $this->assertStringContainsString('port-nya tidak sah (mail.mailers.smtp.port', $keluaran);
        }

        // Port sah: angka string, batas atas, null (bawaan).
        // Hunt 32 A-r04: '' tidak sah (Dsn Symfony ?int TypeError).
        foreach (['587', 465, 65535, null] as $port) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.port' => $port]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, 'port '.var_export($port, true).": {$keluaran}");
        }

        // Hunt 32 A-r04: encryption diabaikan runtime — peringatan
        // jujur, bukan kegagalan; port '' gagal.
        $this->setProduksiValid();
        config(['mail.mailers.smtp.encryption' => 'banana']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
        $this->assertStringContainsString('DIABAIKAN Laravel/Symfony', $keluaran);

        $this->setProduksiValid();
        config(['mail.mailers.smtp.port' => '']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('port-nya tidak sah', $keluaran);

        $this->setProduksiValid();
        config(['mail.mailers.smtp.scheme' => 'banana']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('scheme-nya tidak sah (mail.mailers.smtp.scheme', $keluaran);

        // Nilai sah tidak dipatahkan.
        foreach (['tls', 'ssl', 'starttls', null, ''] as $enkripsi) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.encryption' => $enkripsi]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, 'encryption '.var_export($enkripsi, true).": {$keluaran}");
        }
        foreach (['smtp', 'smtps', null] as $scheme) {
            $this->setProduksiValid();
            config(['mail.mailers.smtp.scheme' => $scheme]);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(0, $kode, 'scheme '.var_export($scheme, true).": {$keluaran}");
        }
    }

    public function test_pesan_smtp_menyebut_kunci_config_bukan_env_bawaan_untuk_definisi_kustom(): void
    {
        // Definisi kustom: sumber kebenaran kunci config-nya,
        // tanpa klaim MAIL_USERNAME.
        $this->setProduksiValid();
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => '', 'port' => 587, 'username' => '', 'password' => 'sandi'],
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Mailer 'gmail' bertransport smtp tapi username-nya kosong (mail.mailers.gmail.username kosong", $keluaran);
        $this->assertStringContainsString('mail.mailers.gmail.host kosong', $keluaran);
        $this->assertStringNotContainsString('MAIL_USERNAME', $keluaran);
        $this->assertStringNotContainsString('MAIL_HOST', $keluaran);

        // Definisi smtp bawaan: env bawaan boleh disebut contoh.
        $this->setProduksiValid();
        config(['mail.mailers.smtp.username' => '']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('mail.mailers.smtp.username kosong', $keluaran);
        $this->assertStringContainsString('MAIL_USERNAME', $keluaran);
    }

    // --- A-r05/B-r01: negasi AI ---

    public function test_negasi_penegasan_kalimat_keempat_dan_sinonim_baru(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // Penegasan kalimat keempat (dua kalimat penyela).
            'Banjir tidak ada di desa sebelah. Warga waspada. Langit mendung. Rumah kami tenggelam air masuk' => 'tinggi',
            'Banjir, tidak ada di desa sebelah. Warga waspada. Langit mendung. Rumah kami tenggelam air masuk' => 'tinggi',
            // Batas kata yang sama: penegasan kalimat keempat di
            // luar 30 kata penyela tidak membatalkan.
            'Banjir tidak ada. Warga berkumpul di balai desa sambil menunggu kabar dari petugas kecamatan yang berjaga sejak pagi hari ini. Langit mendung dan angin bertiup kencang dari arah sungai yang mengalir di belakang permukiman warga desa sebelah. Rumah kami tenggelam air masuk' => 'sedang',
            // Sinonim baru, jalur klausa koma pertama + kedua.
            'Banjir tidak ada di desa sebelah, air menyapu rumah warga' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, air menyapu rumah warga' => 'tinggi',
            'Banjir tidak ada di desa sebelah, air sepinggang di dalam rumah' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, air selutut di dalam rumah' => 'tinggi',
            'Banjir tidak ada di desa sebelah, warga terjebak di loteng' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga terjebak di loteng' => 'tinggi',
            'Banjir tidak ada di desa sebelah, warga tidak bisa mengungsi' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga tidak dapat mengungsi' => 'tinggi',
            'Banjir tidak ada. Warga tidak bisa mengungsi karena tidak ada perahu' => 'tinggi',
            // Sinonim ternegasi tidak membatalkan negasi sah.
            'Banjir, tidak ada. Air tidak menyapu rumah warga' => 'sedang',
            'Banjir, tidak ada. Air belum sepinggang di dalam rumah' => 'sedang',
            'Banjir, tidak ada. Air belum selutut di dalam rumah' => 'sedang',
            'Banjir, tidak ada. Warga tidak di loteng' => 'sedang',
            // Hipotetis: belum mengungsi / minta tolong andaian
            // tidak membatalkan negasi sah.
            'Banjir tidak ada. Kalau hujan lagi warga belum mengungsi' => 'sedang',
            'Banjir tidak ada. Kalau hujan lagi warga belum mengungsi dari rumah' => 'sedang',
            'Banjir tidak ada. Seandainya tanggul jebol warga minta tolong' => 'sedang',
            'Banjir tidak ada. Seandainya warga tidak bisa mengungsi' => 'sedang',
            // Minta tolong nyata (bukan andaian) tetap penegasan.
            'Banjir tidak ada. Kalau hujan lagi, warga minta tolong sekarang' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga belum mengungsi' => 'tinggi',
            // Kontrol Hunt 30 tetap.
            'Banjir tidak ada di desa sebelah. Warga waspada. Rumah kami tenggelam air masuk' => 'tinggi',
            'Longsor, tidak ada di desa sebelah, tanah menimbun rumah warga' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, air sudah sedada' => 'tinggi',
            'Banjir, tidak ada. Warga tidak minta tolong' => 'sedang',
            'Banjir tidak ada. Kemarin rumah kami tenggelam, sekarang sudah surut' => 'sedang',
            'Banjir tidak ada. Kalau hujan lagi rumah kami tenggelam' => 'sedang',
            'Banjir tidak ada lagi' => 'sedang',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    // --- B-r02: GLOB radikal Yi adalah pemisah ---

    public function test_pencarian_kata_utuh_radikal_yi_pemisah_syllable_bukan(): void
    {
        $this->masukSebagaiWarga();
        foreach ([
            "Banjir\u{A490} PenandaRadikalYi warga",   // radikal Yi (So): pemisah, cocok kata-utuh
            "Banjir\u{A000} PenandaSyllableYi warga",  // syllable Yi (Lo): bukan pemisah
            'Banjir PenandaBiasa warga',
        ] as $judul) {
            $this->createReport([
                'status' => Report::STATUS_TERUSKAN,
                'title' => $judul,
                'description' => 'Warga berkumpul di balai desa yang aman.',
            ]);
        }

        $respons = $this->get('/permasalahan?q=banjir')->assertOk();
        $respons->assertSee('PenandaRadikalYi');
        $respons->assertSee('PenandaBiasa');
        $respons->assertDontSee('PenandaSyllableYi');
    }
}
