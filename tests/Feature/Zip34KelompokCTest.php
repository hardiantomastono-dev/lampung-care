<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\SimpleCaptcha;
use App\Services\SupportService;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Test pengunci perbaikan ZIP #34 — KELOMPOK C: Laporan, dukungan,
 * lacak, riwayat, foto (OWASP #3, #4, #6, #7, #19, B3, B4).
 * Setiap test di sini GAGAL sebelum perbaikannya dan LOLOS sesudahnya.
 *
 * Catatan lingkungan: suite ini berjalan di PHP TANPA ext-exif —
 * test foto di sini membuktikan kirim laporan tetap berhasil tanpa
 * exif (guard B3). Test rotasi EXIF sendiri di-skip bila exif tidak
 * ada (lihat SecurityHuntTest::test_upload_foto_orientasi_...).
 */
class Zip34KelompokCTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');

        // ZIP #71: TIDAK ada lagi pembekuan jam ke tengah hari di
        // sini. Pembekuan itu perbaikan H14-M2 untuk counter hari
        // kalender (run malam melewati tengah malam me-reset
        // counter — flake 429-vs-302). Batas kini jendela geser
        // 24 jam (relatif terhadap sekarang), jadi tengah malam
        // bukan lagi batas; tes yang butuh time travel membekukan
        // jamnya sendiri. tearDown() tetap mengembalikan jam normal.
    }

    protected function tearDown(): void
    {
        // Kembalikan jam normal bila ada test yang memakai time travel.
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // OWASP #4 — CAPTCHA di POST /lapor (kunci 'lapor')
    // ------------------------------------------------------------------

    public function test_lapor_tanpa_captcha_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $payload = $this->validPayload();
        unset($payload['captcha']);

        $this->post('/lapor', $payload)
            ->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_WAJIB]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_lapor_captcha_salah_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tantangan harus ada dulu di session (GET /lapor) — tanpa
        // tantangan, periksaDenganPesan (S-06) mengembalikan
        // PESAN_KEDALUWARSA, bukan PESAN_SALAH.
        $this->get('/lapor')->assertOk();

        $this->post('/lapor', $this->validPayload(['captcha' => '999']))
            ->assertSessionHasErrors(['captcha' => SimpleCaptcha::PESAN_SALAH]);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_lapor_captcha_kunci_lain_tidak_berlaku(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Jawaban soal form Riwayat TIDAK berlaku di form Lapor —
        // kunci captcha tiap form terpisah ('lapor' vs 'riwayat').
        $this->post('/lapor', $this->validPayload(['captcha' => $this->captchaJawaban('/riwayat')]))
            ->assertSessionHasErrors('captcha');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_lapor_captcha_benar_tersimpan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())->assertStatus(302);
        $this->assertDatabaseCount('reports', 1);
    }

    public function test_form_lapor_menampilkan_field_captcha(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/lapor')
            ->assertOk()
            ->assertSee('Bukti manusia')
            ->assertSee('name="captcha"', false);
    }

    // ------------------------------------------------------------------
    // OWASP #4 — batas laporan harian GLOBAL per IP (20/hari)
    // ------------------------------------------------------------------

    public function test_lapor_batas_harian_per_ip_20(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Throttle route 10/60 menit/IP membatasi laju sesaat — antar
        // batch, jam dimajukan 61 menit supaya yang diuji batas
        // jendelanya, bukan throttle-nya. WA BERBEDA tiap kiriman
        // (batas 5/WA/jendela bukan yang diuji di sini). Batas per IP
        // memakai JENDELA GESER 24 JAM (ZIP #71, keputusan user
        // 8 Des 2026 — sebelumnya hari kalender): yang dihitung
        // kiriman dalam 24 jam terakhir; lewat tengah malam TIDAK
        // me-reset hitungan (dibuktikan tes geser di bawah).
        for ($i = 0; $i < 10; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61));

        for ($i = 10; $i < 20; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61));

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan batas IP ke-21 jalan rusak',
            'reporter_wa' => '081299999999',
        ]))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        $this->assertSame(
            'Batas laporan (24 jam) sudah tercapai. Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah laporan tertua Anda dalam jendela itu.',
            session('errors')->get('reporter_wa')[0]
        );
        $this->assertDatabaseCount('reports', 20);
    }

    public function test_lapor_batas_ip_geser_24_jam_lewat_tengah_malam_tetap_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #71: 20 kiriman dalam 24 jam terakhir TETAP dihitung
        // walau melewati tengah malam — jendela geser, bukan tanggal.
        // (Dulu hari kalender: 20 jam 23:30 + 20 jam 00:30 lolos.)
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 23, 0, 0));

        for ($i = 0; $i < 10; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61)); // 00:01 keesokan hari

        for ($i = 10; $i < 20; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61)); // 01:02

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan batas IP ke-21 jalan rusak',
            'reporter_wa' => '081299999999',
        ]))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        $this->assertDatabaseCount('reports', 20);
    }

    public function test_lapor_batas_ip_geser_24_jam_23_jam_masih_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #71: 23 jam sesudah kiriman pertama, ke-20 kiriman
        // masih dalam jendela 24 jam — kiriman ke-21 tetap ditolak.
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 12, 0, 0));

        for ($i = 0; $i < 10; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61)); // 13:01, kiriman ke-20

        for ($i = 10; $i < 20; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        // 23 jam sesudah kiriman pertama (12:00 → 11:00 besok):
        // batch pertama berumur 23 jam, batch kedua ~22 jam —
        // keduanya masih dalam jendela.
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 11, 0, 0));

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan batas IP ke-21 jalan rusak',
            'reporter_wa' => '081299999999',
        ]))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        $this->assertDatabaseCount('reports', 20);
    }

    public function test_lapor_batas_ip_geser_24_jam_25_jam_sesudah_kiriman_terakhir_boleh_lagi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #71: 25 jam sesudah kiriman ke-20, semua kiriman sudah
        // keluar dari jendela — kiriman ke-21 boleh lagi.
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 12, 0, 0));

        for ($i = 0; $i < 10; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(now()->addMinutes(61)); // 13:01, kiriman ke-20

        for ($i = 10; $i < 20; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan batas IP ke-{$i} jalan rusak",
                'reporter_wa' => '0812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
            ]))->assertStatus(302);
        }

        // 25 jam sesudah kiriman ke-20 (13:01 → 14:01 besok):
        // batch pertama berumur 26 jam, batch kedua 25 jam —
        // keduanya sudah keluar dari jendela.
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 14, 1, 0));

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan batas IP ke-21 jalan rusak',
            'reporter_wa' => '081299999999',
        ]))->assertStatus(302);

        $this->assertDatabaseCount('reports', 21);
    }

    public function test_lapor_batas_wa_geser_24_jam(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // ZIP #71: batas 5 per WA juga jendela geser 24 jam
        // (sebelumnya hari kalender). 5 kiriman nomor yang sama,
        // 23 jam kemudian kiriman ke-6 tetap ditolak; 25 jam
        // kemudian boleh lagi.
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 12, 0, 0));

        for ($i = 0; $i < 5; $i++) {
            $this->post('/lapor', $this->validPayload([
                'title' => "Laporan WA ke-{$i} jalan rusak",
                'reporter_wa' => '081234567890',
            ]))->assertStatus(302);
        }

        Carbon::setTestNow(Carbon::create(2026, 12, 8, 11, 0, 0)); // +23 jam

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan WA ke-6 jalan rusak',
            'reporter_wa' => '081234567890',
        ]))
            ->assertStatus(429)
            ->assertSessionHasErrors('reporter_wa');

        Carbon::setTestNow(Carbon::create(2026, 12, 8, 13, 0, 0)); // +25 jam

        $this->post('/lapor', $this->validPayload([
            'title' => 'Laporan WA ke-6 jalan rusak',
            'reporter_wa' => '081234567890',
        ]))->assertStatus(302);

        $this->assertDatabaseCount('reports', 6);
    }

    // ------------------------------------------------------------------
    // OWASP #7 — batas dukungan GLOBAL per IP per hari (20/hari)
    // ------------------------------------------------------------------

    /** Isi dukungan hari ini milik akun yang masuk (Hunt 22 M10: batas
     * global dihitung per akun, bukan per IP jaringan bersama). */
    private function isiDukunganHariIni(int $jumlah, array $reports, ?int $userId = null): void
    {
        $ipHash = hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));

        for ($i = 0; $i < $jumlah; $i++) {
            $dukungan = ReportSupport::create([
                'report_id' => $reports[$i]->id,
                'token_hash' => hash_hmac('sha256', str_repeat((string) ($i % 10), 64), (string) config('app.key')),
                'ip_hash' => $ipHash,
            ]);
            if ($userId !== null) {
                $dukungan->forceFill(['user_id' => $userId])->save();
            }
        }
    }

    public function test_dukung_batas_global_20_per_ip(): void
    {
        $warga = $this->masukSebagaiWarga(); // Hunt 22 M10: per akun
        $reports = [];
        for ($i = 0; $i < 21; $i++) {
            // R11-17: dukungan diblokir sampai laporan disetujui.
            $reports[] = $this->createReport(['title' => "Laporan dukung global {$i}", 'status' => 'diteruskan']);
        }

        $this->isiDukunganHariIni(20, $reports, $warga->id);

        $this->post('/permasalahan/'.$reports[20]->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Batas dukungan akun Anda sudah tercapai (maksimal '.SupportService::DUKUNGAN_HARIAN_PER_AKUN.' dukungan dalam 24 jam). Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah dukungan tertua Anda dalam jendela itu.');
        $this->assertSame(20, ReportSupport::count());
    }

    public function test_dukung_di_bawah_batas_global_boleh(): void
    {
        $warga = $this->masukSebagaiWarga();
        $reports = [];
        for ($i = 0; $i < 20; $i++) {
            // R11-17: dukungan diblokir sampai laporan disetujui.
            $reports[] = $this->createReport(['title' => "Laporan dukung global bawah {$i}", 'status' => 'diteruskan']);
        }

        // 19 dukungan hari ini: satu lagi masih di bawah batas 20.
        $this->isiDukunganHariIni(19, $reports, $warga->id);

        $this->post('/permasalahan/'.$reports[19]->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertSame(20, ReportSupport::count());
    }

    // ------------------------------------------------------------------
    // B4 — cookie dukungan Secure mengikuti APP_URL (via session.secure)
    // ------------------------------------------------------------------

    /**
     * Evaluasi ulang file config/session.php dengan variabel env yang
     * diubah — membuktikan logika default-nya (Secure mengikuti
     * APP_URL https), bukan nilai config yang sudah ter-resolve saat
     * boot. Disalin polanya dari SecurityHardeningTest.
     */
    private function evaluasiSessionConfig(array $set, array $unset): array
    {
        $asli = [];

        foreach (array_merge(array_keys($set), $unset) as $key) {
            $asli[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }

        try {
            foreach ($unset as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            }

            foreach ($set as $key => $value) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv($key.'='.$value);
            }

            return require config_path('session.php');
        } finally {
            foreach ($asli as $key => $nilai) {
                if ($nilai['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $nilai['env'];
                }

                if ($nilai['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $nilai['server'];
                }

                if ($nilai['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$nilai['getenv']);
                }
            }
        }
    }

    public function test_support_cookie_secure_mengikuti_app_url(): void
    {
        $service = new SupportService();

        // APP_URL https (tanpa SESSION_SECURE_COOKIE eksplisit):
        // session.secure turunan = true -> cookie dukungan Secure.
        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'https://lampungcare.example'],
            ['SESSION_SECURE_COOKIE']
        );
        $this->assertTrue($config['secure']);
        config()->set('session.secure', $config['secure']);
        app()->forgetInstance('cookie');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('cookie');
        $this->assertTrue($service->supportCookie(str_repeat('a', 64))->isSecure());

        // APP_URL http: session.secure turunan = false -> cookie
        // dukungan TIDAK Secure (tetap terkirim di deployment HTTP,
        // dedup per-browser jalan).
        $config = $this->evaluasiSessionConfig(
            ['APP_URL' => 'http://127.0.0.1:8000'],
            ['SESSION_SECURE_COOKIE']
        );
        $this->assertFalse($config['secure']);
        config()->set('session.secure', $config['secure']);
        app()->forgetInstance('cookie');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('cookie');
        $this->assertFalse($service->supportCookie(str_repeat('a', 64))->isSecure());
    }

    // ------------------------------------------------------------------
    // OWASP #19 — lockout /lacak per kode+IP + pencarian publik
    // ------------------------------------------------------------------

    public function test_lacak_lockout_setelah_5_gagal_kode_sama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        // 5 tebakan gagal untuk kode yang sama: tetap dialihkan ke
        // form lacak dengan pesan (kunci baru aktif untuk percobaan
        // berikutnya).
        for ($i = 0; $i < 5; $i++) {
            $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
        }

        // Ke-6: kunci aktif -> 429 (bukan pengalihan). Halaman 429 kustom
        // tidak menampilkan pesan exception-nya (teks tetap di
        // exception/log) — yang diassert di sini status + judul
        // halaman 429-nya.
        $this->get('/lacak/LC-AAAAAAAA')
            ->assertStatus(429)
            ->assertSee('Terlalu Banyak Percobaan');

        // Kunci itu per kode+IP: kode LAIN dari IP yang sama tetap
        // bisa dibuka, dan kode yang sama dari IP lain tetap
        // dialihkan ke form lacak.
        $this->get('/lacak/'.$report->tracking_code)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55'])
            ->get('/lacak/LC-AAAAAAAA')->assertRedirect();
    }

    public function test_lacak_kunjungan_sukses_menghapus_penghitung_gagal(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Penghitung gagal itu PER KODE: 4 gagal untuk satu kode,
        // lalu kode itu menjadi ADA (laporan dibuat) dan dibuka
        // sukses — penghitungnya dihapus. Bila penghitung tidak
        // dihapus, kunci sudah aktif di gagal ke-2 sesudah sukses
        // (4 + 1 = 5); dengan reset, 5 gagal sesudah sukses tetap
        // dialihkan ke form lacak dan baru percobaan ke-6 yang kena kunci.
        for ($i = 0; $i < 4; $i++) {
            $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
        }

        $report = $this->createReport(['tracking_code' => 'LC-AAAAAAAA']);
        $this->get('/lacak/LC-AAAAAAAA')->assertOk();

        // Laporan dialihkan ke kode lain supaya kode ini gagal lagi.
        $report->forceFill(['tracking_code' => 'LC-BBBBBBBB'])->save();

        for ($i = 0; $i < 5; $i++) {
            $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
        }
        $this->get('/lacak/LC-AAAAAAAA')->assertStatus(429);
    }

    public function test_lacak_backoff_progresif_kunci_kedua_lebih_lama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $t0 = now();

        try {
            // Siklus 1: 5 gagal -> kunci 15 menit.
            for ($i = 0; $i < 5; $i++) {
                $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
            }
            $this->get('/lacak/LC-AAAAAAAA')->assertStatus(429);

            // 16 menit kemudian kunci pertama habis: dialihkan lagi,
            // lalu 4 gagal berikutnya (total 5) -> kunci siklus ke-2.
            Carbon::setTestNow($t0->copy()->addMinutes(16));
            for ($i = 0; $i < 5; $i++) {
                $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
            }
            $this->get('/lacak/LC-AAAAAAAA')
                ->assertStatus(429); // kunci siklus ke-2 (30 menit)

            // 16 menit sesudah kunci ke-2 (30 menit) dipasang: kunci
            // masih aktif — kunci pertama yang 15 menit sudah habis
            // di titik ini, jadi ini membuktikan backoff-nya.
            Carbon::setTestNow($t0->copy()->addMinutes(32));
            $this->get('/lacak/LC-AAAAAAAA')->assertStatus(429);

            // 47 menit dari awal (31 menit sesudah kunci ke-2): habis.
            Carbon::setTestNow($t0->copy()->addMinutes(47));
            $this->get('/lacak/LC-AAAAAAAA')->assertRedirect();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pencarian_publik_tidak_mencocokkan_tracking_code(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H11-01: laporan disetujui supaya pencarian judul tetap
        // teruji (judul laporan baru_masuk tidak bisa dicari).
        $this->createReport([
            'title' => 'Jembatan Ambruk di Sungai',
            'tracking_code' => 'LC-AB12CD34',
            'status' => 'diteruskan',
        ]);

        // Awalan kode lacak: dulu mengembalikan laporan (oracle),
        // sekarang tidak ketemu.
        $this->get('/permasalahan?q='.urlencode('LC-AB12'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.')
            ->assertDontSee('Jembatan Ambruk di Sungai');

        // Kode lengkap pun tidak lagi bisa dipakai mencari.
        $this->get('/permasalahan?q='.urlencode('LC-AB12CD34'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.')
            ->assertDontSee('Jembatan Ambruk di Sungai');

        // Pencarian judul/deskripsi tetap jalan — laporan sudah
        // disetujui sehingga judulnya tampil (bukan teks pengganti).
        $this->get('/permasalahan?q='.urlencode('Jembatan'))
            ->assertOk()
            ->assertDontSee('Belum ada laporan.')
            ->assertSee('Jembatan Ambruk di Sungai');
    }

    // ------------------------------------------------------------------
    // B3 — kirim laporan tetap berhasil di PHP tanpa ext-exif
    // ------------------------------------------------------------------

    public function test_kirim_laporan_berhasil_tanpa_ext_exif(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // PHP di VM ini tidak punya ext-exif (lihat laporan ZIP #34):
        // sebelum guard B3, POST ini 500 (Error: Call to undefined
        // function exif_read_data()). Sesudah guard, laporan tersimpan
        // dan foto tetap dibersihkan — hanya rotasi EXIF yang tidak
        // diterapkan (orientasi dianggap 1).
        $this->post('/lapor', $this->validPayload())->assertStatus(302);

        $report = Report::first();
        $this->assertNotNull($report);
        Storage::disk('foto')->assertExists($report->photo_path); // H20-r06 disk privat
    }

    // ------------------------------------------------------------------
    // OWASP #3 — daftar Riwayat: user belum verifikasi email tidak
    // melihat laporan ditolak
    // ------------------------------------------------------------------

    /** Dua laporan milik satu WA: satu aktif, satu ditolak. */
    private function buatLaporanMilikWa(string $wa): array
    {
        return [
            $this->createReport(['title' => 'Laporan Aktif Milik Saya', 'reporter_wa' => $wa, 'status' => 'baru_masuk']),
            $this->createReport(['title' => 'Laporan Ditolak Milik Saya', 'reporter_wa' => $wa, 'status' => 'ditolak']),
        ];
    }

    public function test_riwayat_daftar_user_login_tanpa_verifikasi_tidak_melihat_apa_pun(): void
    {
        // K-1 (Opsi 1): jalur login-WA DIHAPUS. Warga login yang WA
        // akunnya cocok dengan WA pelapor TIDAK lagi melihat daftar
        // laporannya tanpa verifikasi kode — WA akun tidak pernah
        // diverifikasi, jadi login + WA akun bukan bukti kepemilikan.
        // Hunt 21 M5: sesi email belum terverifikasi bahkan tidak
        // boleh memakai situs publik sama sekali — diarahkan ke
        // verifikasi email, jadi daftar pun tidak terlihat.
        $this->buatLaporanMilikWa('081234567890');
        $belumVerifikasi = User::factory()->unverified()->create(['whatsapp' => '081234567890']);
        $terverifikasi = User::factory()->create(['whatsapp' => '081234567890']);

        $this->actingAs($belumVerifikasi)->get('/riwayat')
            ->assertRedirect(route('verification.notice'));

        $this->actingAs($terverifikasi)->get('/riwayat')
            ->assertOk()
            ->assertDontSee('Laporan Aktif Milik Saya')
            ->assertDontSee('Laporan Ditolak Milik Saya')
            ->assertSee('Kode lacak');
    }

    public function test_riwayat_login_dengan_wa_korban_tidak_bisa_melihat_laporan_korban(): void
    {
        // K-1: penyerang daftar akun dengan WA korban, lalu login —
        // tanpa kode lacak ia TIDAK boleh melihat laporan korban:
        // daftar kosong, dan show() mengarahkan kembali ke form.
        [$aktif, $ditolak] = $this->buatLaporanMilikWa('081234567890');
        $penyerang = User::factory()->create(['whatsapp' => '081234567890']);

        $this->actingAs($penyerang)->get('/riwayat')
            ->assertOk()
            ->assertDontSee('Laporan Aktif Milik Saya')
            ->assertDontSee('Laporan Ditolak Milik Saya');

        $this->actingAs($penyerang)->get('/riwayat/'.$aktif->tracking_code)
            ->assertRedirect('/riwayat');
        $this->actingAs($penyerang)->get('/riwayat/'.$ditolak->tracking_code)
            ->assertRedirect('/riwayat');
    }

    public function test_riwayat_tamu_tetap_bisa_melihat_laporan_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Alur TAMU (verifikasi kode+WA, tanpa login) TIDAK diubah:
        // tamu yang memegang kode lacak tetap melihat laporannya
        // sendiri, termasuk bila statusnya ditolak.
        [, $ditolak] = $this->buatLaporanMilikWa('081234567890');

        $this->post('/riwayat', [
            'kode' => $ditolak->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$ditolak->tracking_code);

        $this->get('/riwayat/'.$ditolak->tracking_code)
            ->assertOk()
            ->assertSee('Laporan Ditolak Milik Saya');
    }

    public function test_riwayat_show_user_login_tanpa_kode_tidak_bisa_melihat(): void
    {
        // K-1 (Opsi 1): login + WA akun cocok TIDAK lagi membuka
        // show() — semua orang wajib verifikasi kode+WA dulu.
        // Hunt 21 M5 menggantikan H12-r24: sesi email belum
        // terverifikasi tidak boleh memakai situs publik sama
        // sekali (diarahkan ke verifikasi email, termasuk POST
        // verifikasi Riwayat — kirimannya belum tersimpan). Sesudah
        // emailnya terverifikasi, jalur kode+WA yang sama terbuka
        // lagi untuknya.
        [, $ditolak] = $this->buatLaporanMilikWa('081234567890');
        $belumVerifikasi = User::factory()->unverified()->create(['whatsapp' => '081234567890']);
        $terverifikasi = User::factory()->create(['whatsapp' => '081234567890']);

        // Belum terverifikasi: show() dialihkan ke verifikasi email;
        // terverifikasi tanpa kode: dialihkan ke form Riwayat.
        $this->actingAs($belumVerifikasi)->get('/riwayat/'.$ditolak->tracking_code)
            ->assertRedirect(route('verification.notice'));
        $this->actingAs($terverifikasi)->get('/riwayat/'.$ditolak->tracking_code)
            ->assertRedirect('/riwayat');

        // POST kode+WA pun tertolak gerbang M5 selama email belum
        // terverifikasi (tidak membuka laporan apa pun; captcha
        // tidak sempat diperiksa — gerbang jalan lebih dulu).
        $this->actingAs($belumVerifikasi)->post('/riwayat', [
            'kode' => $ditolak->tracking_code,
            'wa' => '081234567890',
            'captcha' => '0',
        ])->assertRedirect(route('verification.notice'));

        // Sesudah email terverifikasi: verifikasi kode+WA membuka
        // laporan ditolaknya sendiri seperti warga lain.
        $belumVerifikasi->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($belumVerifikasi)->post('/riwayat', [
            'kode' => $ditolak->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$ditolak->tracking_code);
        $this->actingAs($belumVerifikasi)->get('/riwayat/'.$ditolak->tracking_code)
            ->assertOk()
            ->assertSee('Laporan Ditolak Milik Saya');

        // ...dan email terverifikasi tetap boleh.
        $this->actingAs($terverifikasi)->post('/riwayat', [
            'kode' => $ditolak->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect('/riwayat/'.$ditolak->tracking_code);
        $this->actingAs($terverifikasi)->get('/riwayat/'.$ditolak->tracking_code)
            ->assertOk()
            ->assertSee('Laporan Ditolak Milik Saya');
    }

    // ------------------------------------------------------------------
    // OWASP #6 — lockout Riwayat per kode+IP + backoff progresif
    // ------------------------------------------------------------------

    /** POST verifikasi Riwayat dengan captcha segar, dari IP tertentu. */
    private function postVerifikasiRiwayat(string $kode, string $wa, ?string $ip = null)
    {
        $jawaban = $this->captchaJawaban('/riwayat');

        $request = $ip !== null
            ? $this->withServerVariables(['REMOTE_ADDR' => $ip])
            : $this;

        return $request->post('/riwayat', [
            'kode' => $kode,
            'wa' => $wa,
            'captcha' => $jawaban,
        ]);
    }

    public function test_riwayat_lockout_per_kode_dan_ip(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);
        $ipKorban = '203.0.113.10';
        $ipLain = '203.0.113.11';

        // 5 gagal dari IP penyerang: pesan generik (kode/WA salah).
        for ($i = 0; $i < 5; $i++) {
            $response = $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ipKorban);
            $response->assertSessionHasErrors('kode');
            $this->assertSame(
                'Kode lacak atau nomor WhatsApp tidak cocok.',
                session('errors')->get('kode')[0]
            );
        }

        // Ke-6 dari IP yang sama: kunci aktif (15 menit).
        $response = $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ipKorban);
        $response->assertSessionHasErrors('kode');
        $this->assertSame(
            'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 15 menit.',
            session('errors')->get('kode')[0]
        );

        // IP lain TIDAK ikut terkunci: tetap pesan generik, dan
        // pemilik dari IP lain tetap bisa verifikasi dengan WA benar.
        $response = $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ipLain);
        $response->assertSessionHasErrors('kode');
        $this->assertSame(
            'Kode lacak atau nomor WhatsApp tidak cocok.',
            session('errors')->get('kode')[0]
        );

        $this->postVerifikasiRiwayat($report->tracking_code, '081234567890', $ipLain)
            ->assertRedirect('/riwayat/'.$report->tracking_code);
    }

    public function test_riwayat_backoff_progresif_kunci_kedua_lebih_lama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);
        $ip = '203.0.113.20';
        $t0 = now();

        try {
            // Siklus 1: 5 gagal -> kunci 15 menit.
            for ($i = 0; $i < 5; $i++) {
                $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip)
                    ->assertSessionHasErrors('kode');
            }
            $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip)
                ->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 15 menit.']);

            // 16 menit kemudian kunci habis: 5 gagal lagi -> kunci
            // siklus ke-2 (30 menit).
            Carbon::setTestNow($t0->copy()->addMinutes(16));
            for ($i = 0; $i < 5; $i++) {
                $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip)
                    ->assertSessionHasErrors('kode');
            }
            $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip)
                ->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 30 menit.']);

            // 16 menit sesudah kunci ke-2 dipasang: masih terkunci
            // (sisa ~14 menit) — kunci 15 menit sudah habis di titik ini.
            Carbon::setTestNow($t0->copy()->addMinutes(32));
            $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip)
                ->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 14 menit.']);

            // 47 menit dari awal: kunci ke-2 habis -> pesan generik lagi.
            Carbon::setTestNow($t0->copy()->addMinutes(47));
            $response = $this->postVerifikasiRiwayat($report->tracking_code, '089999999999', $ip);
            $response->assertSessionHasErrors('kode');
            $this->assertSame(
                'Kode lacak atau nomor WhatsApp tidak cocok.',
                session('errors')->get('kode')[0]
            );
        } finally {
            Carbon::setTestNow();
        }
    }
}
