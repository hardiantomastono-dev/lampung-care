<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\SupportService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 21 kelompok C: M7 akun terikat laporan/Riwayat + panel
 * Masuk/Daftar jujur, M9 Laporan Terverifikasi Terbaru, M10
 * peralihan demo->asli, r12 dukungan per akun, r07 pencarian
 * kata utuh semedan, r08 peta (batas pin + jitter + chip data),
 * r16 pil hero Dashboard + pin demo berlabel.
 */
class Hunt21KelompokCTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function warga(string $nama = 'Warga Uji', string $wa = '081298765432'): User
    {
        $warga = User::factory()->create(['name' => $nama]);
        $warga->whatsapp = $wa;
        $warga->save();

        return $warga;
    }

    // ---------- M7 ----------

    public function test_m7_form_lapor_prefill_nama_wa_akun_dan_user_id_tersimpan(): void
    {
        $warga = $this->warga();
        $this->actingAs($warga);

        $this->get('/lapor')->assertOk()
            ->assertSee('value="Warga Uji"', false)
            ->assertSee('value="081298765432"', false)
            ->assertSee('Terisi dari akun Anda');

        // WA boleh diubah (tidak dikunci keras ke akun);
        // user_id suntikan form diabaikan (dari sesi server).
        $this->post('/lapor', $this->validPayload([
            'reporter_name' => 'Nama Lain',
            'reporter_wa' => '081311122233',
            'user_id' => 999999,
        ]))->assertStatus(302);

        $report = Report::firstOrFail();
        $this->assertSame($warga->id, $report->user_id);
        $this->assertSame('081311122233', $report->reporter_wa);
    }

    public function test_m7_riwayat_menampilkan_laporan_akun_tanpa_kode_wa(): void
    {
        $warga = $this->warga();
        $milik = $this->createReport(['title' => 'Laporan milik akun saya']);
        $milik->forceFill(['user_id' => $warga->id])->save();
        $lama = $this->createReport(['title' => 'Laporan lama tanpa akun']);
        $orangLain = $this->createReport(['title' => 'Laporan akun orang lain']);
        $orangLain->forceFill(['user_id' => $this->warga('Orang Lain', '081300011122')->id])->save();

        $this->actingAs($warga);
        $this->get('/riwayat')->assertOk()
            ->assertSee('Laporan dari Akun Anda')
            ->assertSee('Laporan milik akun saya')
            ->assertDontSee('Laporan lama tanpa akun')
            ->assertDontSee('Laporan akun orang lain')
            // Form kode+WA tetap ada untuk laporan lama.
            ->assertSee('Laporan Lama (Belum Terikat Akun)');

        // Detail riwayat milik akun terbuka tanpa verifikasi kode+WA.
        $this->get('/riwayat/'.$milik->tracking_code)->assertOk()
            ->assertSee('Laporan milik akun saya');

        // Laporan orang lain / lama tetap tertutup tanpa kode+WA,
        // walau WA pelapornya sama dengan WA akun (K-1 tetap).
        $this->get('/riwayat/'.$orangLain->tracking_code)
            ->assertRedirect(route('riwayat.index'));
        $this->get('/riwayat/'.$lama->tracking_code)
            ->assertRedirect(route('riwayat.index'));

        // Jalur lama kode+WA tetap bekerja.
        $this->post('/riwayat', [
            'kode' => $lama->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect(route('riwayat.show', ['kode' => $lama->tracking_code]));
        $this->get('/riwayat/'.$lama->tracking_code)->assertOk();
    }

    public function test_m7_panel_masuk_daftar_jujur(): void
    {
        $this->get('/masuk')->assertOk()
            ->assertSee('laporan yang Anda kirim dari akun ini di Riwayat Saya')
            ->assertSee('Setiap kali masuk, kode verifikasi dikirim ke email Anda');

        $this->get('/daftar')->assertOk()
            ->assertSee('verifikasi email Anda dengan kode yang kami kirim')
            ->assertSee('kode verifikasi di setiap login')
            ->assertSee('Nomor WhatsApp dipakai untuk pemulihan akun');
    }

    // ---------- M9 ----------

    public function test_m9_saring_foto_berjenjang_sampai_dapat_yang_berfoto(): void
    {
        $this->masukSebagaiWarga();
        $berfoto = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan berfoto lebih lama',
        ]);
        // 55 kandidat lebih baru tanpa file foto: dulu take(50)
        // mengosongkan seksi.
        for ($i = 0; $i < 55; $i++) {
            $this->createReport([
                'status' => Report::STATUS_TERUSKAN,
                'title' => 'Tanpa file foto '.$i,
                'photo_path' => 'reports/hilang-'.$i.'.jpg',
            ]);
        }

        $response = $this->get('/')->assertOk();
        $terbaru = $response->viewData('latestReports');
        $this->assertCount(1, $terbaru);
        $this->assertSame($berfoto->id, $terbaru->first()->id);
        $response->assertSee('Laporan Terverifikasi Terbaru')
            ->assertSee('Laporan berfoto lebih lama');
    }

    public function test_m9_urutan_murni_terbaru_darurat_selesai_tidak_menempel(): void
    {
        $this->masukSebagaiWarga();
        $darurat = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'title' => 'Darurat selesai lama',
            'is_darurat' => true,
        ]);
        $darurat->forceFill(['created_at' => now()->subDays(30)])->save();
        foreach (['Biasa satu', 'Biasa dua', 'Biasa tiga'] as $judul) {
            $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => $judul]);
        }

        $judul = $this->get('/')->assertOk()->viewData('latestReports')
            ->pluck('title')->all();
        $this->assertSame(['Biasa tiga', 'Biasa dua', 'Biasa satu'], $judul);
    }

    public function test_m9_kosong_dan_pencarian_jujur(): void
    {
        $this->masukSebagaiWarga();
        // Ada laporan menunggu, belum ada yang terverifikasi berfoto.
        $this->createReport(['status' => Report::STATUS_ADMIN]);

        $this->get('/')->assertOk()
            ->assertSee('Laporan Terverifikasi Terbaru')
            ->assertSee('Belum ada laporan terverifikasi berfoto saat ini.')
            ->assertDontSee('Belum ada laporan terbaru saat ini.')
            // Kotak saring tidak tampil di atas seksi kosong.
            ->assertDontSee('id="repSearch"', false);
    }

    // ---------- M10 ----------

    public function test_m10_peralihan_demo_dipicu_diteruskan_dan_konsisten(): void
    {
        $this->masukSebagaiWarga();
        $demo = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Demo diteruskan']);
        $demo->forceFill(['is_demo' => true])->save();
        // Laporan asli baru masuk: demo masih tampil di tiga tempat.
        $this->createReport(['status' => Report::STATUS_BARU, 'title' => 'Asli baru masuk']);

        $response = $this->get('/')->assertOk();
        $this->assertTrue($response->viewData('statsIsDemo'));
        // Label DATA DEMO di tiap angka (4) + badge pojok (1).
        $this->assertGreaterThanOrEqual(5, substr_count($response->getContent(), 'DATA DEMO'));
        $this->assertTrue($response->viewData('latestReports')->contains('id', $demo->id));
        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');
        $this->assertTrue(collect($markers)->contains('is_demo', true));

        // ZIP #130: laporan asli diteruskan, demo tetap tampil berlabel.
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Asli diteruskan']);

        $response = $this->get('/')->assertOk();
        $this->assertTrue($response->viewData('statsIsDemo'));
        $this->assertTrue($response->viewData('latestReports')->contains('id', $demo->id));
        $response->assertSee('Disetujui/Diteruskan')
            ->assertDontSee('Ditindaklanjuti');
        $markers = $this->getJson('/api/peta/markers')->assertOk()->json('markers');
        $this->assertTrue(collect($markers)->contains('is_demo', true));
    }

    public function test_m10_tersembunyi_tidak_ikut_statistik_dan_tidak_memicu(): void
    {
        // Hunt 22 r11+M2 membalik definisi lama: laporan tersembunyi admin
        // tetap tampil di kartu/pin/daftar, jadi statistik ikut
        // menghitungnya dan ia ikut memicu latch demo-keluar.
        $this->masukSebagaiWarga();
        $demo = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $demo->forceFill(['is_demo' => true])->save();
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'is_hidden' => true,
            'district_id' => $this->otherDistrict->id,
            'village_id' => $this->otherVillage->id,
        ]);
        $response = $this->get('/')->assertOk();
        // ZIP #130: demo tetap tampil, statistik menghitung demo.
        $this->assertTrue($response->viewData('statsIsDemo'));
        $stats = $response->viewData('stats');
        $this->assertSame(1, $stats['total']['nilai']);
        $this->assertSame(1, $stats['wilayah']['nilai']);
        $this->assertSame(1, $stats['ditindaklanjuti']['nilai']);

        // Laporan asli kedua tidak menggeser demo (ZIP #130).
        $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $stats = $this->get('/')->assertOk()->viewData('stats');
        $this->assertSame(1, $stats['total']['nilai']);
        $this->assertSame(1, $stats['ditindaklanjuti']['nilai']);
    }

    // ---------- r12 ----------

    public function test_r12_dukungan_terikat_akun_bukan_browser(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $satu = $this->warga('Pendukung Satu', '081300000001');
        $dua = $this->warga('Pendukung Dua', '081300000002');

        $this->actingAs($satu);
        $respons = $this->post('/permasalahan/'.$report->public_id.'/dukung');
        $respons->assertSessionHas('support_success');
        $token = $respons->getCookie('lc_support')->getValue();
        $this->assertSame($satu->id, ReportSupport::firstOrFail()->user_id);

        // Akun sama, browser lain (cookie baru, IP lain): tetap
        // sudah mendukung — ikatan akun, bukan browser/IP.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->withCookie('lc_support', str_repeat('x', 64))
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Anda sudah mendukung laporan ini sebelumnya.');
        $this->assertSame(1, ReportSupport::count());

        // Akun kedua di browser yang sama (cookie sama): boleh
        // mendukung sendiri sesudah jendela IP 24 jam lewat.
        ReportSupport::query()->update(['created_at' => now()->subDays(2)]);
        $this->actingAs($dua);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->withCookie('lc_support', $token)
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(2, ReportSupport::count());
        $this->assertSame(
            [$satu->id, $dua->id],
            ReportSupport::orderBy('id')->pluck('user_id')->all()
        );
    }

    public function test_r12_cookie_lama_dihormati_tanpa_duplikat(): void
    {
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $tokenLama = str_repeat('a', 64);
        // Baris era tamu: user_id NULL, token cookie lama.
        ReportSupport::create([
            'report_id' => $report->id,
            'token_hash' => app(SupportService::class)->hashToken($tokenLama),
            'ip_hash' => hash_hmac('sha256', '10.0.0.1', (string) config('app.key')),
        ]);

        // Hunt 23 B-r3: akun yang masuk tidak dikunci baris era tamu di
        // browser bersama — dukungan per akun yang menahan.
        $this->actingAs($this->warga());
        $this->withCookie('lc_support', $tokenLama)
            ->post('/permasalahan/'.$report->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(2, ReportSupport::count());

        // Detail menampilkan Sudah Didukung (dukungan akun sendiri).
        $this->withCookie('lc_support', $tokenLama)
            ->get('/permasalahan/'.$report->public_id)
            ->assertOk()->assertSee('Sudah Didukung');
    }

    // ---------- r07 ----------

    public function test_r07_pencarian_kata_utuh_semedan(): void
    {
        $this->masukSebagaiWarga();
        $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Jalan rusak parah di desa',
        ]);

        // Server: potongan kata tidak ketemu, kata utuh ketemu.
        $this->get('/permasalahan?q='.urlencode('jalan rus'))
            ->assertOk()->assertDontSee('Jalan rusak parah di desa');
        $this->get('/permasalahan?q='.urlencode('jalan rusak'))
            ->assertOk()->assertSee('Jalan rusak parah di desa');

        // Beranda: JS kata utuh per token, bukan substring frasa.
        $js = file_get_contents(public_path('js/home-search.js'));
        $this->assertStringContainsString('function kataUtuh', $js);
        $this->assertStringNotContainsString("indexOf(q)", $js);
        $this->get('/')->assertOk()
            ->assertSee('Saring laporan di bawah (kata utuh)');
    }

    // ---------- r08 ----------

    public function test_r08_chip_dari_data_dan_peta_tidak_memotong_diam_diam(): void
    {
        $this->masukSebagaiWarga();
        Category::create(['name' => 'Kategori Baru Uji', 'slug' => 'kategori-baru-uji']);

        $html = $this->get('/')->assertOk()->getContent();
        // Chip kategori baru tampil di kedua baris (desktop + HP).
        $this->assertSame(2, substr_count($html, 'data-category-name="Kategori Baru Uji"'));
        $this->assertStringContainsString('id="home-map-count-dm"', $html);
        $this->assertStringContainsString('id="home-map-count-mw"', $html);

        $js = file_get_contents(public_path('js/preview-map.js'));
        $this->assertStringContainsString('BATAS_PIN_BERANDA = 100', $js);
        $this->assertStringNotContainsString('slice(0, 40)', $js);
        $this->assertStringContainsString('dari ', $js);
        $this->assertStringContainsString('function jitterPin', $js);

        $adminJs = file_get_contents(public_path('js/admin-map.js'));
        $this->assertStringContainsString('function jitterPin', $adminJs);
    }

    // ---------- r16 ----------

    public function test_r16_pil_hero_dan_pin_demo_berlabel(): void
    {
        $this->createReport(['status' => Report::STATUS_BARU]);
        $this->createReport(['status' => Report::STATUS_SELESAI]);
        $demo = $this->createReport(['status' => Report::STATUS_TERUSKAN, 'title' => 'Demo pin uji']);
        $demo->forceFill(['is_demo' => true])->save();

        $admin = User::factory()->create(['name' => 'Admin Uji']);
        $admin->role = 'admin';
        $admin->is_super_admin = true;
        $admin->save();
        auth('admin')->logout();
        $this->actingAs($admin, 'admin');
        $this->withSession(['admin_login_at' => now()->addMinutes(2)->timestamp]);

        $response = $this->get('/admin')->assertOk();
        $stats = $response->viewData('stats');
        // ZIP #131: mode demo sama website.
        $this->assertSame(1, $stats['total_titik']);
        $this->assertSame(0, $stats['total_titik_demo']);
        $response->assertSee('Memantau 1 titik laporan di peta')
            ->assertSee('DATA DEMO');

        // Pin admin demo berlabel di JS + CSS pembeda.
        $js = file_get_contents(public_path('js/admin-map.js'));
        $this->assertStringContainsString('lc-pin--demo', $js);
        $this->assertStringContainsString('(DATA DEMO)', $js);
        $this->assertStringContainsString('.lc-pin--demo', file_get_contents(public_path('css/app.css')));

        // Drawer mengambil lencana dari .lc-report-top halaman
        // detail — pastikan lencana DATA DEMO ada di sana.
        $this->get('/admin/laporan/'.$demo->id)->assertOk()
            ->assertSee('DATA DEMO');
    }
}
