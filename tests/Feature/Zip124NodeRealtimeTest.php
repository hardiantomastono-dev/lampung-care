<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use App\Services\RealtimePublisher;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #124: integrasi Node.js real-time (SSE) di samping Laravel.
 *
 * - Laporan baru / status berubah menerbitkan peristiwa ke Node
 *   (HTTP fake) dengan token rahasia; payload TANPA data pribadi.
 * - Laporan demo tidak dikabarkan; token kosong = fitur mati total.
 * - Node mati tidak menggagalkan alur (fallback polling tetap ada).
 * - Endpoint tiket menolak publik + peran tanpa hak antrean;
 *   tiket admin sah (HMAC) dan token tidak bocor ke browser.
 * - CSP connect-src hanya memuat origin Node bila fitur aktif.
 *
 * DatabaseMigrations (bukan RefreshDatabase): peristiwa diterbitkan
 * sesudah commit, jadi tes harus berjalan tanpa transaksi luar —
 * sama seperti kondisi produksi (pola Zip66).
 */
class Zip124NodeRealtimeTest extends TestCase
{
    use DatabaseMigrations, MakesReports;

    private const TOKEN = 'token-tes-realtime-1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class, AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
        config([
            'services.realtime.token' => self::TOKEN,
            'services.realtime.node_url' => 'http://127.0.0.1:3001',
            'services.realtime.public_url' => null,
        ]);
    }

    private function loginAdmin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function buatStaf(string $peran): User
    {
        $staf = new User([
            'name' => 'Staf '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'staf-'.$peran.'@lampungcare.local',
            'password' => Hash::make('admin123'),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        return $staf;
    }

    public function test_laporan_baru_diterbitkan_ke_node_tanpa_data_pribadi(): void
    {
        Http::fake(['127.0.0.1:3001/*' => Http::response(['ok' => true])]);

        $report = $this->createReport([
            'reporter_name' => 'Pelapor Rahasia Realtime',
            'reporter_wa' => '0812999888777',
        ]);

        Http::assertSent(function (HttpRequest $request) use ($report) {
            $data = $request->data();

            return $request->url() === 'http://127.0.0.1:3001/publish'
                && $request->header('X-Realtime-Token') === [self::TOKEN]
                && ($data['jenis'] ?? null) === 'laporan_baru'
                && ($data['public_id'] ?? null) === $report->public_id
                && ($data['judul'] ?? null) === $report->title
                && ($data['status'] ?? null) === Report::STATUS_BARU
                && is_int($data['antrean'] ?? null);
        });

        // Seluruh body yang terkirim tidak memuat data pribadi.
        foreach (Http::recorded() as [$request]) {
            $body = $request->body();
            $this->assertStringNotContainsString('Pelapor Rahasia Realtime', $body);
            $this->assertStringNotContainsString('0812999888777', $body);
            $this->assertStringNotContainsString($report->tracking_code, $body);
            $this->assertStringNotContainsString('reporter', $body);
        }
    }

    public function test_status_berubah_diterbitkan_ke_node(): void
    {
        $report = $this->createReport();
        Http::fake(['127.0.0.1:3001/*' => Http::response(['ok' => true])]);

        $report->forceFill(['status' => Report::STATUS_ADMIN])->save();

        Http::assertSent(fn (HttpRequest $request) => ($request->data()['jenis'] ?? null) === 'status_berubah'
            && ($request->data()['status'] ?? null) === Report::STATUS_ADMIN
            && ($request->data()['public_id'] ?? null) === $report->public_id);
    }

    public function test_laporan_demo_tidak_dikabarkan(): void
    {
        // Fixture menandai is_demo sesudah create (persis seeder
        // demo); di produksi seeder berjalan di console dan kabar
        // laporan_baru dari console memang tidak diterbitkan.
        // Yang dikunci di sini: sesudah bertanda demo, perubahan
        // statusnya tidak pernah dikabarkan.
        $report = $this->createReport(['is_demo' => true]);
        Http::fake();
        $report->forceFill(['status' => Report::STATUS_ADMIN])->save();
        Http::assertNothingSent();
    }

    public function test_token_kosong_fitur_mati_total_dan_tiket_nonaktif(): void
    {
        config(['services.realtime.token' => null]);
        Http::fake();

        $this->createReport();
        Http::assertNothingSent();
        $this->assertFalse(app(RealtimePublisher::class)->aktif());

        $this->loginAdmin();
        $this->getJson(route('admin.realtime.tiket'))
            ->assertOk()
            ->assertExactJson(['aktif' => false]);
    }

    public function test_node_mati_tidak_menggagalkan_alur(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        // Laporan tetap tersimpan dan status tetap bisa berubah
        // walau Node mati — dashboard kembali ke polling.
        $report = $this->createReport();
        $this->assertDatabaseHas('reports', ['id' => $report->id]);

        $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        $this->assertSame(Report::STATUS_TERUSKAN, $report->fresh()->status);

        $this->assertFalse(app(RealtimePublisher::class)->terbitkan('laporan_baru', $report));
    }

    public function test_tiket_menolak_publik_dan_peran_tanpa_antrean(): void
    {
        // Publik: tidak pernah menerima tiket.
        $respons = $this->getJson(route('admin.realtime.tiket'));
        $this->assertContains($respons->status(), [302, 401, 403]);
        $this->assertStringNotContainsString('ticket=', (string) $respons->getContent());

        // Petugas Lapangan tidak punya kemampuan laporan.antrean.
        $petugas = $this->buatStaf(User::PERAN_PETUGAS);
        $this->actingAs($petugas, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);
        $this->getJson(route('admin.realtime.tiket'))->assertForbidden();
    }

    public function test_tiket_admin_sah_dan_token_tidak_bocor(): void
    {
        $this->loginAdmin();

        $respons = $this->getJson(route('admin.realtime.tiket'))
            ->assertOk()
            ->assertJson(['aktif' => true]);

        $url = $respons->json('url');
        $this->assertIsString($url);
        $this->assertStringStartsWith('http://127.0.0.1:3001/events?ticket=', $url);
        // Token rahasia tidak pernah sampai ke browser.
        $this->assertStringNotContainsString(self::TOKEN, (string) $respons->getContent());

        // Tiket benar-benar ditandatangani HMAC dengan token itu
        // (persis yang diverifikasi node-realtime/server.js).
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        [$muatan, $tanda] = explode('.', $query['ticket']);
        $harapan = rtrim(strtr(base64_encode(hash_hmac('sha256', $muatan, self::TOKEN, true)), '+/', '-_'), '=');
        $this->assertSame($harapan, $tanda);

        $isi = json_decode(base64_decode(strtr($muatan, '-_', '+/')), true);
        $this->assertSame('laporan.antrean', $isi['kemampuan']);
        $this->assertGreaterThan(now()->timestamp, $isi['exp']);
        $this->assertLessThanOrEqual(now()->addMinutes(5)->timestamp, $isi['exp']);
    }

    public function test_pengamat_boleh_tiket_sesuai_hak_antrean(): void
    {
        $pengamat = $this->buatStaf(User::PERAN_PENGAMAT);
        $this->actingAs($pengamat, 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        $this->getJson(route('admin.realtime.tiket'))
            ->assertOk()
            ->assertJson(['aktif' => true]);
    }

    public function test_csp_connect_src_hanya_memuat_node_bila_aktif(): void
    {
        $csp = $this->get('/admin/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'self' http://127.0.0.1:3001", (string) $csp);

        config(['services.realtime.token' => null]);
        $cspMati = $this->get('/admin/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'self';", (string) $cspMati);
        $this->assertStringNotContainsString('3001', (string) $cspMati);
    }

    public function test_server_node_tanpa_dependensi_dan_catatan_ada(): void
    {
        $this->assertFileExists(base_path('node-realtime/server.js'));
        $this->assertFileExists(base_path('node-realtime/jalankan-realtime.bat'));
        $this->assertFileExists(base_path('CATATAN-NODEJS.md'));

        $paket = json_decode((string) file_get_contents(base_path('node-realtime/package.json')), true);
        $this->assertArrayNotHasKey('dependencies', $paket);

        $server = (string) file_get_contents(base_path('node-realtime/server.js'));
        $this->assertStringContainsString("require('http')", $server);
        $this->assertStringNotContainsString("require('express')", $server);
    }
}
