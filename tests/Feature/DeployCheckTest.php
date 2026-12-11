<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Tests\TestCase;

/**
 * Tes perintah deploy:check — pemeriksaan produksi S-20 (2026-12-07).
 *
 * Aturan: pemeriksaan (a)–(d) HANYA menggagalkan saat
 * APP_ENV=production; di luar produksi hanya peringatan dan exit
 * tetap 0 — supaya test (APP_ENV=testing) dan dev lokal tidak rusak.
 *
 * (a) APP_URL harus domain asli https, bukan localhost/127.0.0.1.
 * (b) SESSION_SECURE_COOKIE=true saat production.
 * (c) Trusted proxy terkonfigurasi (bootstrap/app.php via
 *     $middleware->trustProxies(at: [...])) dan BUKAN wildcard '*'.
 * (d) MAIL_USERNAME + MAIL_FROM_ADDRESS terisi (OTP tidak bisa jalan
 *     tanpa ini — pelajaran item 4).
 */
class DeployCheckTest extends TestCase
{
    /** Daftar trusted proxy bawaan bootstrap/app.php (untuk dipulihkan). */
    private array $proxiesBawaan = [
        '127.0.0.1',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    protected function tearDown(): void
    {
        // Pulihkan daftar trusted proxy — tes yang memakai
        // flushState()/at('*') tidak boleh merusak tes lain dalam
        // proses yang sama (tiap tes memang me-reboot aplikasi, tapi
        // pemulihan eksplisit lebih aman).
        TrustProxies::at($this->proxiesBawaan);

        parent::tearDown();
    }

    /** Setel SEMUA config produksi ke nilai yang lolos. */
    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            // H12-M6 (pilihan C-a): SESSION_DRIVER=database syarat deploy.
            'session.driver' => 'database',
            // H16-M5: CACHE_STORE harus persisten antar-request.
            'cache.default' => 'database',
            // H16-M5: SESSION_BLOCK tidak boleh 0 di produksi.
            'session.block' => 10,
            // H13-M20: mailer harus smtp + MAIL_PASSWORD terisi
            // (phpunit.xml memakai MAIL_MAILER=array — ditolak di
            // produksi, jadi disetel eksplisit di sini).
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
        ]);
        // H16-r08: daftar bawaan bootstrap/app.php memakai rentang
        // privat PENUH (10.0.0.0/8, dst.) — sejak H16-r08 itu
        // MENGGAGALKAN deploy produksi, jadi konfigurasi "valid"
        // di sini memakai daftar yang sudah dipersempit (IP proxy
        // contoh). tearDown() memulihkan daftar bawaan.
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    public function test_lolos_bila_semua_produksi_valid(): void
    {
        $this->setProduksiValid();

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    public function test_gagal_bila_app_url_http(): void
    {
        $this->setProduksiValid();
        config(['app.url' => 'http://lampungcare.example']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_URL harus domain asli https')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_app_url_localhost(): void
    {
        $this->setProduksiValid();
        config(['app.url' => 'https://localhost:8000']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_URL harus domain asli https')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_app_url_127_0_0_1(): void
    {
        $this->setProduksiValid();
        config(['app.url' => 'https://127.0.0.1:8000']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_URL harus domain asli https')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_session_secure_cookie_false_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['session.secure' => false]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('SESSION_SECURE_COOKIE harus true')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_trusted_proxy_belum_dikonfigurasi(): void
    {
        $this->setProduksiValid();
        TrustProxies::flushState();

        $this->artisan('deploy:check')
            ->expectsOutputToContain('Trusted proxy BELUM dikonfigurasi')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_trusted_proxy_wildcard(): void
    {
        $this->setProduksiValid();
        TrustProxies::at('*');

        $this->artisan('deploy:check')
            ->expectsOutputToContain("Trusted proxy memakai wildcard '*'")
            ->assertExitCode(1);
    }

    /**
     * H16-M5: CACHE_STORE=array (per-proses, tidak persisten)
     * menggagalkan deploy produksi — semua lockout RateLimiter
     * (login, OTP, lacak, Riwayat) diam-diam mati dengan store ini.
     */
    public function test_gagal_bila_cache_store_array_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['cache.default' => 'array']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('CACHE_STORE harus database, redis, atau memcached')
            ->assertExitCode(1);
    }

    /**
     * H16-M5: CACHE_STORE=file juga ditolak (tidak dibagi
     * antar-worker/proses) — hanya database/redis/memcached yang
     * diizinkan.
     */
    public function test_gagal_bila_cache_store_file_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['cache.default' => 'file']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('CACHE_STORE harus database, redis, atau memcached')
            ->assertExitCode(1);
    }

    /** H16-M5: CACHE_STORE=redis lolos (store persisten bersama). */
    public function test_lolos_bila_cache_store_redis_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['cache.default' => 'redis']);
        // Hunt 29 A-r08: klien predis murni PHP tidak menuntut ekstensi redis.
        config(['database.redis.client' => 'predis']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    /**
     * H16-M5: SESSION_BLOCK=0 (kunci sesi anti-replay captcha
     * dimatikan) menggagalkan deploy produksi.
     */
    public function test_gagal_bila_session_block_nol_di_produksi(): void
    {
        $this->setProduksiValid();
        config(['session.block' => 0]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('SESSION_BLOCK=0 di produksi')
            ->assertExitCode(1);
    }

    /**
     * H16-r08: rentang privat PENUH (bawaan bootstrap/app.php)
     * kini MENGGAGALKAN deploy produksi — sebelumnya hanya
     * peringatan. Di luar produksi tetap hanya peringatan.
     */
    public function test_gagal_bila_trusted_proxy_rentang_privat_penuh_di_produksi(): void
    {
        $this->setProduksiValid();
        TrustProxies::at($this->proxiesBawaan);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('rentang privat PENUH')
            ->assertExitCode(1);
    }

    /** H16-r08: di luar produksi, rentang penuh hanya peringatan. */
    public function test_rentang_privat_penuh_di_luar_produksi_hanya_peringatan(): void
    {
        $this->setProduksiValid();
        config(['app.env' => 'local']);
        TrustProxies::at($this->proxiesBawaan);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('rentang privat PENUH')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    public function test_gagal_bila_mail_username_kosong(): void
    {
        $this->setProduksiValid();
        config(['mail.mailers.smtp.username' => null]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('MAIL_USERNAME kosong')
            ->assertExitCode(1);
    }

    public function test_gagal_bila_mail_from_address_placeholder(): void
    {
        $this->setProduksiValid();
        config(['mail.from.address' => 'hello@example.com']);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('MAIL_FROM_ADDRESS belum diisi')
            ->assertExitCode(1);
    }

    public function test_di_luar_produksi_hanya_peringatan_tidak_gagal(): void
    {
        config([
            'app.env' => 'local',
            'app.debug' => true,
            'app.url' => 'http://127.0.0.1:8000',
            'session.secure' => false,
            'mail.mailers.smtp.username' => null,
            'mail.from.address' => 'hello@example.com',
        ]);
        TrustProxies::flushState();

        $this->artisan('deploy:check')
            ->expectsOutputToContain('PERINGATAN deploy:check')
            ->expectsOutputToContain('deploy:check lolos')
            ->assertExitCode(0);
    }

    public function test_beberapa_kegagalan_dilaporkan_sekaligus(): void
    {
        $this->setProduksiValid();
        config(['app.url' => 'http://localhost', 'session.secure' => false]);

        $this->artisan('deploy:check')
            ->expectsOutputToContain('APP_URL harus domain asli https')
            ->expectsOutputToContain('SESSION_SECURE_COOKIE harus true')
            ->expectsOutputToContain('2 pemeriksaan produksi tidak lolos')
            ->assertExitCode(1);
    }
}
