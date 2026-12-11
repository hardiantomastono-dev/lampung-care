<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Story;
use App\Services\AiAgent\UrgencyAssessor;
use App\Services\PhotoStorage;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 29 — kelompok BACKEND-A (ZIP #117): A-r01/B-r01 foto
 * cerita lama, A-r02 sweeper stories privat, A-r03/B-r03 negasi,
 * A-r04/B-r12 GLOB kata-utuh, A-r08/B-r11 deploy:check, helper foto
 * cerita. */
class Hunt29BackendATest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
    }

    protected function tearDown(): void
    {
        TrustProxies::at(['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
        parent::tearDown();
    }

    private function buatCerita(?string $photoPath, bool $terbit = false): Story
    {
        $cerita = new Story([
            'title' => 'Cerita warga',
            'body' => str_repeat('isi cerita warga ', 10),
            'published_at' => $terbit ? now()->subDay() : null,
        ]);
        $cerita->photo_path = $photoPath;
        $cerita->save();

        return $cerita;
    }

    // --- A-r01/B-r01: migrasi v2 foto cerita lama ---

    public function test_migrasi_v2_memindah_foto_cerita_lama_walau_penanda_v1_ada(): void
    {
        // Instalasi lama: penanda v1 sudah ada (migrasi laporan pernah jalan).
        Storage::disk('foto')->put('.migrasi-foto-privat-v1', 'lama');

        $this->buatCerita('stories/draf-lama.jpg'); // draf, tidak pernah dibuka staf
        $this->buatCerita('stories/terbit-lama.jpg', terbit: true);
        $this->createReport(['status' => Report::STATUS_TOLAK, 'photo_path' => 'reports/laporan-lama.jpg']);
        // Path bersama dirujuk laporan + cerita sekaligus.
        $this->buatCerita('stories/bersama.jpg');
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'stories/bersama.jpg']);

        foreach (['stories/draf-lama.jpg', 'stories/terbit-lama.jpg', 'stories/bersama.jpg',
            'stories/yatim-cerita.jpg', 'reports/laporan-lama.jpg', 'reports/yatim-laporan.jpg',
            'stories/placeholder.jpg'] as $path) {
            Storage::disk('public')->put($path, 'isi-'.$path);
        }

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();

        foreach (['stories/draf-lama.jpg', 'stories/terbit-lama.jpg', 'stories/bersama.jpg',
            'stories/yatim-cerita.jpg', 'reports/laporan-lama.jpg', 'reports/yatim-laporan.jpg'] as $path) {
            Storage::disk('foto')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
        }
        // Sentinel bersama tidak dipindah/dihapus.
        Storage::disk('public')->assertExists('stories/placeholder.jpg');
        // Penanda v2 tertulis.
        Storage::disk('foto')->assertExists(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        $this->assertSame('.migrasi-foto-privat-v2', PhotoStorage::PENANDA_MIGRASI_PRIVAT);

        // Idempoten: jalan lagi tidak memindah/menggagalkan apa pun.
        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat();
        // Hunt 30 B-S2: hasil kini juga melaporkan 'hilang' (berkas
        // tercatat tak ditemukan di kedua disk, bukan kegagalan).
        $this->assertSame(['dipindah' => 0, 'gagal' => 0, 'hilang' => 0], $hasil);
    }

    public function test_migrasi_v2_instalasi_segar_dan_perintah_manual_mencakup_cerita(): void
    {
        // Instalasi segar (tanpa penanda apa pun): migrasi otomatis ikut cerita.
        $this->buatCerita('stories/segar.jpg');
        Storage::disk('public')->put('stories/segar.jpg', 'isi-segar');

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();

        Storage::disk('foto')->assertExists('stories/segar.jpg');
        Storage::disk('public')->assertMissing('stories/segar.jpg');

        // File lama muncul lagi sesudah penanda (pulih dari backup):
        // perintah manual tetap memindahkannya, termasuk cerita + yatim.
        Storage::disk('public')->put('stories/pulih.jpg', 'isi-pulih');
        Storage::disk('public')->put('stories/yatim-pulih.jpg', 'isi-yatim');
        $this->buatCerita('stories/pulih.jpg');

        $this->artisan('foto:pindah-privat')->assertExitCode(0);

        Storage::disk('foto')->assertExists('stories/pulih.jpg');
        Storage::disk('public')->assertMissing('stories/pulih.jpg');
        Storage::disk('foto')->assertExists('stories/yatim-pulih.jpg');
        Storage::disk('public')->assertMissing('stories/yatim-pulih.jpg');
    }

    // --- A-r02: sweeper memindai foto/stories privat ---

    public function test_sweeper_membersihkan_yatim_stories_privat(): void
    {
        $this->buatCerita('stories/masih-dirujuk.jpg');
        Storage::disk('foto')->put('stories/masih-dirujuk.jpg', 'isi');
        Storage::disk('foto')->put('stories/yatim-privat.jpg', 'isi');
        Storage::disk('foto')->put('stories/yatim-muda.jpg', 'isi');
        // Yatim tua (>1 jam) boleh dihapus; yang muda jeda tenggang.
        touch(Storage::disk('foto')->path('stories/yatim-privat.jpg'), now()->subHours(2)->timestamp);
        touch(Storage::disk('foto')->path('stories/masih-dirujuk.jpg'), now()->subHours(2)->timestamp);

        $this->artisan('foto:bersihkan-yatim')->assertExitCode(0);

        Storage::disk('foto')->assertMissing('stories/yatim-privat.jpg');
        Storage::disk('foto')->assertExists('stories/yatim-muda.jpg');
        Storage::disk('foto')->assertExists('stories/masih-dirujuk.jpg');
    }

    // --- Helper Story::hasRealPhoto (untuk worker UI) ---

    public function test_story_has_real_photo(): void
    {
        $this->assertFalse($this->buatCerita(null)->hasRealPhoto());
        $this->assertFalse($this->buatCerita('')->hasRealPhoto());
        $this->assertFalse($this->buatCerita('placeholder.jpg')->hasRealPhoto());
        $this->assertFalse($this->buatCerita('stories/hilang.jpg')->hasRealPhoto());

        Storage::disk('foto')->put('stories/ada-privat.jpg', 'isi');
        $this->assertTrue($this->buatCerita('stories/ada-privat.jpg')->hasRealPhoto());

        Storage::disk('public')->put('stories/ada-lama.jpg', 'isi');
        $this->assertTrue($this->buatCerita('stories/ada-lama.jpg')->hasRealPhoto());
    }

    // --- A-r03/B-r03: negasi penegasan bersinonim + kalimat berikutnya ---

    public function test_negasi_penegasan_sinonim_dan_kalimat_berikutnya(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // Penegasan bersinonim sesudah koma kedua (A-r03).
            'Banjir, tidak ada di desa sebelah, rumah kami tenggelam air masuk setinggi lutut' => 'tinggi',
            'Banjir, ini hanya simulasi, rumah kami tenggelam air masuk' => 'tinggi',
            'Kebakaran, tidak ada di kampung sebelah, api membakar rumah kami' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga minta tolong dari di atap rumah' => 'tinggi',
            // Awalan penegas/kejadian bukan penegas negasi (A-r03/B-r03).
            'Banjir sungguhan tidak ada di desa ini warga minta tolong' => 'tinggi',
            'Banjir sungguhan, tidak ada di desa ini' => 'tinggi',
            'Banjir nyata tidak ada lagi' => 'tinggi',
            'Banjir benar-benar tidak ada lagi' => 'tinggi',
            'Banjir meluas tidak ada lagi' => 'tinggi',
            'Banjir menggenang tidak ada lagi' => 'tinggi',
            'Banjir muncul tidak ada lagi' => 'tinggi',
            'Banjir tiba tidak ada lagi' => 'tinggi',
            'Banjir meluas, tidak ada lagi' => 'tinggi',
            // Kalimat berikutnya tanpa syarat tempat-lain (B-r03).
            'Banjir, tidak ada. Desa kami terendam dan warga mengungsi' => 'tinggi',
            'Banjir, ini hanya simulasi. Desa kami terendam sungguhan' => 'tinggi',
            'Longsor, ini hanya latihan. Rumah warga tertimbun sungguhan' => 'tinggi',
            'Banjir tidak ada. Desa kami terendam' => 'tinggi',
            'Banjir ini hanya simulasi. Rumah kami tenggelam air masuk' => 'tinggi',
            // Kasus lama yang wajib tetap (Hunt 28).
            'Banjir besar tidak ada lagi korban jiwa' => 'tinggi',
            'Banjir besar tidak ada lagi korban jiwa di desa kami' => 'tinggi',
            'Banjir desa, tidak ada lagi' => 'sedang',
            'Banjir kemarin, tidak ada lagi' => 'sedang',
            'Banjir desa tidak ada lagi' => 'sedang',
            // Simulasi/latihan murni tetap sedang.
            'Banjir, ini hanya simulasi' => 'sedang',
            'Banjir, ini hanya latihan warga' => 'sedang',
            'Banjir tidak ada lagi' => 'sedang',
            // Penegasan yang ikut dinegasikan bukan penegasan.
            'Wabah tidak ada di desa kami' => 'sedang',
            'Banjir, tidak ada di desa sebelah, tidak ada di desa kami' => 'sedang',
            'Banjir, tidak ada. Warga tidak mengungsi lagi' => 'sedang',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    // --- A-r04/B-r12: GLOB kata-utuh rentang Unicode luas ---

    public function test_pencarian_kata_utuh_unicode_luas_dan_uppercase_multi_karakter(): void
    {
        $this->masukSebagaiWarga();
        // cafế (U+1EBF), banjir水 (CJK), cafe+combining acute (U+0301), straße.
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => "Cafế Banjir水 Cafe\u{0301} Straße warga",
            'description' => 'Warga berkumpul di balai desa yang aman.',
        ]);

        $this->get('/permasalahan?q=caf')->assertOk()->assertDontSee('Cafế');
        $this->get('/permasalahan?q=banjir')->assertOk()->assertDontSee('Cafế');
        $this->get('/permasalahan?q=cafe')->assertOk()->assertDontSee('Cafế');
        $this->get('/permasalahan?q='.urlencode('cafế'))->assertOk()->assertSee('Cafế');
        $this->get('/permasalahan?q='.urlencode('straße'))->assertOk()->assertSee('Cafế');
        // Uppercase multi-karakter tidak diklaim cocok dan tidak error.
        $this->get('/permasalahan?q=STRASSE')->assertOk()->assertDontSee('Cafế');
    }

    // --- A-r08/B-r11: deploy:check mailer + ekstensi driver aktif ---

    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            'session.connection' => null,
            'cache.default' => 'database',
            'session.block' => 10,
            'queue.default' => 'sync',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    private function jalankanDeployCheck(): array
    {
        $kode = Artisan::call('deploy:check');

        return [$kode, Artisan::output()];
    }

    public function test_deploy_check_mailer_kosong_atau_tidak_terdefinisi_gagal(): void
    {
        foreach (['', 'tidakada'] as $mailer) {
            $this->setProduksiValid();
            config(['mail.default' => $mailer]);

            [$kode, $keluaran] = $this->jalankanDeployCheck();

            $this->assertSame(1, $kode, "mailer '{$mailer}'");
            $this->assertStringContainsString('MAIL_MAILER kosong atau tidak terdefinisi', $keluaran);
        }
    }

    public function test_deploy_check_kata_sandi_smtp_pada_definisi_mailer_yang_benar(): void
    {
        // Mailer kustom bertransport smtp: kata sandi di definisinya
        // sendiri; mail.mailers.smtp.password kosong tidak menggagalkan.
        $this->setProduksiValid();
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => 'smtp.gmail.com', 'username' => 'lampungcare@gmail.com', 'password' => 'sandi-gmail'],
            'mail.mailers.smtp.password' => '',
        ]);

        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);
        $this->assertStringContainsString('deploy:check lolos', $keluaran);

        // Sebaliknya: definisi kustom kosong kata sandinya = gagal,
        // walau mail.mailers.smtp.password terisi.
        $this->setProduksiValid();
        config([
            'mail.default' => 'gmail',
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => 'smtp.gmail.com', 'username' => 'lampungcare@gmail.com', 'password' => ''],
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
        ]);

        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Mailer 'gmail' bertransport smtp tapi kata sandinya kosong", $keluaran);
    }

    public function test_deploy_check_ekstensi_redis_memcached_sesuai_driver_aktif(): void
    {
        if (extension_loaded('redis')) {
            $this->markTestSkipped('Ekstensi redis terpasang di runtime ini.');
        }

        // Cache redis + klien phpredis tanpa ekstensi redis = gagal.
        $this->setProduksiValid();
        config(['cache.default' => 'redis', 'database.redis.client' => 'phpredis']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Ekstensi PHP 'redis' TIDAK DIMUAT", $keluaran);

        // Klien predis murni PHP tidak menuntut ekstensi redis.
        $this->setProduksiValid();
        config(['cache.default' => 'redis', 'database.redis.client' => 'predis']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(0, $kode, $keluaran);

        // Queue redis juga menuntut ekstensi redis.
        $this->setProduksiValid();
        config(['queue.default' => 'redis', 'database.redis.client' => 'phpredis']);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Ekstensi PHP 'redis' TIDAK DIMUAT", $keluaran);

        if (! extension_loaded('memcached')) {
            $this->setProduksiValid();
            config(['cache.default' => 'memcached']);
            [$kode, $keluaran] = $this->jalankanDeployCheck();
            $this->assertSame(1, $kode, $keluaran);
            $this->assertStringContainsString("Ekstensi PHP 'memcached' TIDAK DIMUAT", $keluaran);
        }
    }

    public function test_deploy_check_pdo_hanya_bila_driver_aktif_database(): void
    {
        if (extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql terpasang di runtime ini.');
        }

        // Cache file + koneksi cache/queue menunjuk mysql: pdo_mysql
        // TIDAK dituntut (driver aktifnya bukan database).
        $this->setProduksiValid();
        config([
            'cache.default' => 'file',
            'cache.stores.database.connection' => 'mysql',
            'cache.stores.database.lock_connection' => 'mysql',
            'queue.default' => 'sync',
            'queue.connections.database.connection' => 'mysql',
        ]);
        [, $keluaran] = $this->jalankanDeployCheck();
        $this->assertStringNotContainsString('pdo_mysql', $keluaran);

        // Cache database berkoneksi mysql: pdo_mysql dituntut.
        $this->setProduksiValid();
        config([
            'cache.default' => 'database',
            'cache.stores.database.connection' => 'mysql',
            'cache.stores.database.lock_connection' => null,
        ]);
        [$kode, $keluaran] = $this->jalankanDeployCheck();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString("Ekstensi PHP 'pdo_mysql' TIDAK DIMUAT", $keluaran);
    }
}
