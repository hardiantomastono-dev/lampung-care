<?php

namespace Tests\Feature;

use App\Console\Commands\DeployCheck;
use App\Support\MailerAman;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use Tests\TestCase;

/** Hunt Putaran 28 — SEDANG 1 mailer failover + deploy:check. */
class Hunt28MailTest extends TestCase
{
    public function test_helper_mailer_menelusuri_failover_roundrobin_log_array(): void
    {
        config([
            'mail.default' => 'failover',
            'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']],
            'mail.mailers.roundrobin' => ['transport' => 'roundrobin', 'mailers' => ['ses', 'array']],
            'mail.mailers.smtp' => ['transport' => 'smtp'],
            'mail.mailers.ses' => ['transport' => 'ses'],
            'mail.mailers.log' => ['transport' => 'log'],
            'mail.mailers.array' => ['transport' => 'array'],
        ]);

        $this->assertSame(['smtp', 'log'], MailerAman::transportEfektif());
        $this->assertSame(['log'], MailerAman::transportBerbahaya());
        $this->assertTrue(MailerAman::mengandungLogAtauArray('roundrobin'));
        $this->assertSame(['array'], MailerAman::transportBerbahaya('roundrobin'));
        $this->assertFalse(MailerAman::mengandungLogAtauArray('smtp'));

        // Rantai bersarang + siklus tidak menggantung.
        config([
            'mail.mailers.failover.mailers' => ['roundrobin', 'failover'],
            'mail.mailers.roundrobin.mailers' => ['smtp'],
        ]);
        $this->assertSame(['smtp'], MailerAman::transportEfektif('failover'));
    }

    public function test_config_failover_tidak_memuat_log(): void
    {
        $this->assertNotContains('log', config('mail.mailers.failover.mailers'));
        $this->assertNotContains('array', config('mail.mailers.failover.mailers'));
    }

    public function test_deploy_check_menggagalkan_failover_berantai_log_di_produksi(): void
    {
        config([
            'app.env' => 'production',
            'mail.default' => 'failover',
            'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']],
        ]);

        Artisan::call('deploy:check');
        $output = Artisan::output();
        $this->assertStringContainsString('MAIL_MAILER=failover', $output);
        $this->assertStringContainsString('transport log', $output);
    }

    public function test_deploy_check_fileinfo_dan_pdo_semua_koneksi(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.sqlite.driver' => 'sqlite',
            'cache.stores.database.connection' => 'sqlite',
            'cache.stores.database.lock_connection' => null,
            'session.connection' => 'sqlite',
            'queue.connections.database.connection' => 'mysql',
            // Hunt 29 B-r11: koneksi PDO hanya dituntut bila driver aktifnya database.
            'cache.default' => 'database',
            'session.driver' => 'database',
            'queue.default' => 'database',
        ]);

        $metode = new ReflectionMethod(DeployCheck::class, 'ekstensiWajib');
        $metode->setAccessible(true);
        $ekstensi = $metode->invoke(new DeployCheck);

        $this->assertArrayHasKey('fileinfo', $ekstensi);
        $this->assertArrayHasKey('pdo_mysql', $ekstensi);
        $this->assertArrayHasKey('pdo_sqlite', $ekstensi);
    }
}
