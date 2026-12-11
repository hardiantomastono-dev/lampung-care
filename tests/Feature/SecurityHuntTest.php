<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt adversarial Tahap 1 — test pengunci untuk temuan yang sudah diperiksa.
 * CSRF tidak bisa diuji in-process (Laravel menonaktifkan VerifyCsrfToken saat
 * unit test) — verifikasi CSRF dilakukan lewat HTTP sungguhan (curl) di laporan.
 */
class SecurityHuntTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    public function test_mass_assignment_status_is_demo_urgency_tidak_ikut_tersimpan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'status' => 'selesai',
            'is_demo' => true,
            'urgency' => 'tinggi',
            'institution_id' => 1,
            'ai_recommendation' => 'Rekomendasi palsu dari penyerang',
        ]))->assertStatus(302);

        $report = Report::first();
        // Agen AI Tahap 2 (Langkah 4): analisis jalan sinkron sesudah
        // laporan tersimpan — status 'selesai' yang disuntik penyerang
        // TETAP diabaikan; status akhirnya menunggu_admin karena
        // agen yang memajukannya, bukan karena input penyerang.
        $this->assertSame('menunggu_admin', $report->status);
        $this->assertFalse((bool) $report->is_demo);
        // 'tinggi' yang disuntik penyerang DIABAIKAN — server memakai
        // default 'sedang' untuk laporan baru non-darurat.
        $this->assertSame('sedang', $report->urgency);
        $this->assertNull($report->institution_id);
        // 'Rekomendasi palsu dari penyerang' TIDAK ikut tersimpan —
        // yang tersimpan adalah rekomendasi yang disusun agen sendiri
        // dari hasil tools (bukan dari input form).
        $this->assertNotSame('Rekomendasi palsu dari penyerang', $report->ai_recommendation);
        $this->assertNotNull($report->ai_recommendation);
    }

    /**
     * Jalur internal TETAP bisa menulis ketiga kolom yang dijaga:
     * ai_recommendation (lapisan analisis AI), institution_id
     * (persetujuan admin — instansi saran AI), is_demo (seeder).
     * Mass assignment diblokir, assignment langsung / tulisKolomInternal
     * tidak.
     */
    public function test_pengisian_internal_ai_rekomendasi_institusi_demo_tetap_bisa(): void
    {
        $this->seed(\Database\Seeders\InstitutionSeeder::class);
        $institution = \App\Models\Institution::firstOrFail();

        $report = $this->createReport();

        // Assignment langsung per properti (jalur seeder / service).
        $report->ai_recommendation = 'Rekomendasi dari lapisan analisis AI.';
        $report->is_demo = true;
        $report->save();

        // Helper model (jalur persetujuan admin / Agen AI).
        $report->tulisKolomInternal(['institution_id' => $institution->id]);

        $report->refresh();
        $this->assertSame('Rekomendasi dari lapisan analisis AI.', $report->ai_recommendation);
        $this->assertSame($institution->id, $report->institution_id);
        $this->assertTrue((bool) $report->is_demo);
    }

    /**
     * Jalur internal TETAP bisa menulis is_demo pada Story (seeder demo):
     * mass assignment diblokir di level model (Story::create tidak
     * menyimpan is_demo), assignment langsung / tulisKolomInternal tidak.
     * Blokir lewat form admin sudah dikunci tes terpisah
     * (test_hunt_cerita_admin_tidak_bisa_set_is_demo).
     */
    public function test_pengisian_internal_is_demo_cerita_tetap_bisa(): void
    {
        $story = Story::create([
            'title' => 'Cerita contoh untuk uji is_demo',
            'body' => str_repeat('Isi cerita contoh. ', 10),
            'author_name' => 'Warga',
            'published_at' => now(),
            'is_demo' => true,
        ]);

        // Mass assignment diblokir: is_demo tidak ikut tersimpan.
        $this->assertFalse((bool) $story->is_demo);

        // Assignment langsung per properti (jalur seeder).
        $story->is_demo = true;
        $story->save();
        $this->assertTrue((bool) $story->fresh()->is_demo);

        // Helper model (jalur internal resmi): balik ke false dulu,
        // lalu tulis lewat helper.
        $story->is_demo = false;
        $story->save();
        $story->tulisKolomInternal(['is_demo' => true]);
        $this->assertTrue((bool) $story->fresh()->is_demo);
    }

    public function test_mass_assignment_is_demo_tidak_menyembunyikan_laporan_dari_home(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['is_demo' => true]));

        // Karena is_demo tidak ikut tersimpan, laporan tetap tampil di daftar laporan.
        // Agen AI Tahap 2 (Langkah 4): analisis sinkron sesudah kirim
        // memajukan status ke menunggu_admin — dan aturan tampil
        // publik yang disetujui user (opsi 1, 2026-12-07, 18:26)
        // menyatakan konten penuh baru tampil sesudah DITERUSKAN:
        // laporan menunggu_admin tampil di daftar, tapi judul +
        // deskripsinya disembunyikan (teks pengganti "Menunggu
        // verifikasi admin."). Keputusan opsi 1 inilah yang menutup
        // celah opsi 2 — konten laporan tidak lagi tampil publik
        // sebelum admin meninjau.
        $this->get('/permasalahan')->assertOk()
            ->assertDontSee('Jalan rusak parah di depan balai desa')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('Belum ada laporan.');
    }

    public function test_upload_svg_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $svg = UploadedFile::fake()->createWithContent(
            'gambar.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $this->post('/lapor', $this->validPayload(['photo' => $svg]))
            ->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_upload_double_extension_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // 'bukti.jpg.php' — ekstensi akhir .php tidak diizinkan.
        $file = UploadedFile::fake()->create('bukti.jpg.php', 10, 'application/x-php');

        $this->post('/lapor', $this->validPayload(['photo' => $file]))
            ->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);

        // 'bukti.php.jpg' berisi teks (bukan gambar) juga ditolak.
        $file2 = UploadedFile::fake()->create('bukti.php.jpg', 10, 'text/plain');
        $this->post('/lapor', $this->validPayload(['photo' => $file2]))
            ->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_upload_nama_file_path_traversal_disimpan_sebagai_hash(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $file = UploadedFile::fake()->image('../../evil.jpg', 50, 50);

        $this->post('/lapor', $this->validPayload(['photo' => $file]))->assertStatus(302);

        $report = Report::first();
        $this->assertMatchesRegularExpression('#^reports/[A-Za-z0-9]{40}\.jpg$#', $report->photo_path);
        $this->assertStringNotContainsString('..', $report->photo_path);
        $this->assertStringNotContainsString('evil', $report->photo_path);
        $this->assertFalse(Storage::disk('public')->exists('evil.jpg'));
    }

    public function test_tebak_tracking_code_orang_lain_dialihkan_ke_form_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport();

        // Penebak tanpa kode yang benar tidak mendapat apa-apa:
        // kembali ke form lacak dengan pesan, bukan halaman laporan.
        $this->from('/lacak')->get('/lacak/LC-AAAAAAAA')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
        $this->from('/lacak')->get('/lacak/LC-00000000')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
    }

    public function test_rate_limit_lapor_10_per_menit_lalu_429(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 0; $i < 10; $i++) {
            // WA BERBEDA tiap kiriman: batas harian 5 laporan/WA/hari
            // (A40) akan mengembalikan 429 pada kiriman ke-6 bila WA-nya
            // sama — test ini menguji throttle 10/menit, bukan batas harian.
            $this->post('/lapor', $this->validPayload(['title' => "Laporan rate limit ke-{$i} — jalan rusak", 'reporter_wa' => '08120000000'.$i]))
                ->assertStatus(302);
        }

        $this->post('/lapor', $this->validPayload(['title' => 'Laporan rate limit ke-11 jalan rusak']))
            ->assertStatus(429);
        $this->assertDatabaseCount('reports', 10);
    }

    public function test_api_desa_tidak_membocorkan_data_pelapor_atau_wilayah_lain(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport();
        $response = $this->getJson('/api/desa/'.$this->district->id);

        $response->assertOk();
        $this->assertStringNotContainsString('reporter', $response->getContent());
        $this->assertStringNotContainsString('0812', $response->getContent());
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2 (2026-12-04): SQL injection
    // ------------------------------------------------------------------

    public function test_sql_injection_pencarian_tidak_membocorkan_semua_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // R11-17/H11-01: laporan disetujui (diteruskan) supaya pencarian normal
        // tetap teruji (judul laporan baru_masuk tidak bisa dicari).
        $this->createReport(['status' => 'diteruskan']);

        foreach (["' OR '1'='1", "' OR 1=1 --", "' UNION SELECT * FROM reports --", '%', '_', '100\\%', "'; DROP TABLE reports; --"] as $payload) {
            $this->get('/permasalahan?q='.urlencode($payload))
                ->assertOk()
                ->assertDontSee('Jalan rusak parah di depan balai desa');
        }

        // Tabel masih utuh dan laporan masih ada.
        $this->assertDatabaseCount('reports', 1);
        // Pencarian normal tetap bekerja — laporan yang sudah
        // disetujui ditemukan lewat judulnya dan judulnya tampil.
        $this->get('/permasalahan?q='.urlencode('jalan rusak'))->assertOk()
            ->assertDontSee('Belum ada laporan.')
            ->assertSee('Jalan rusak parah di depan balai desa');
    }

    public function test_sql_injection_filter_id_kode_lacak_dan_api_desa_aman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport();

        $this->get('/permasalahan?category_id=1%20OR%201=1')->assertOk();
        $this->get('/permasalahan?district_id=abc')->assertOk();
        $this->get('/permasalahan?category_id=1;DROP TABLE reports;--')->assertOk();
        $this->assertDatabaseCount('reports', 1);

        // Format tidak valid (termasuk upaya injeksi) kini dialihkan ke form
        // lacak dengan pesan ramah (perbaikan hunt putaran 8 No.19), bukan
        // 404 — injeksinya tetap netral: tidak ada laporan yang tampil dan
        // tabel reports utuh (assertDatabaseCount di atas).
        $this->from('/lacak')->get("/lacak/LC-' OR '1'='1")
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Format kode lacak tidak valid. Kode lacak berbentuk LC- diikuti 8 huruf atau angka, contoh: LC-AB12CD34.');
        // Huruf kecil DINORMALISASI ke huruf besar dulu (TrackController):
        // 'lc-ab12cd34' adalah kode berformat valid yang tidak ada —
        // dialihkan ke form lacak, bukan 404.
        $this->from('/lacak')->get('/lacak/lc-ab12cd34')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
        $this->from('/lacak')->get('/lacak/LC-AB12CD34%20OR%201=1')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Format kode lacak tidak valid. Kode lacak berbentuk LC- diikuti 8 huruf atau angka, contoh: LC-AB12CD34.');

        $this->get('/api/desa/1%20OR%201=1')->assertNotFound();
        $this->get('/api/desa/abc')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2: XSS (stored + reflected + old input)
    // ------------------------------------------------------------------

    public function test_xss_tersimpan_judul_dan_deskripsi_di_escape_di_home_dan_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'title' => 'Jalan "rusak" <script>alert(1)</script> parah',
            'description' => '<img src=x onerror=alert(2)> Jalan di depan balai desa rusak parah dan membahayakan warga.',
        ]))->assertStatus(302);

        $report = Report::first();

        // Status disetujui (diteruskan — opsi 1, 2026-12-07): deskripsi hanya tampil
        // di halaman lacak sesudah disetujui — tanpa ini, yang diuji
        // escape-nya hanya judulnya.
        $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

        // Judul tampil di daftar laporan & lacak — harus ter-escape di keduanya.
        foreach (['/permasalahan', '/lacak/'.$report->tracking_code] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
            // Tanda kutip di dalam atribut alt juga harus ter-escape.
            $this->assertStringNotContainsString('alt="Foto laporan Jalan "rusak"', $html);
            $this->assertStringContainsString('&quot;rusak&quot;', $html);
        }

        // Deskripsi hanya tampil di halaman lacak.
        $track = $this->get('/lacak/'.$report->tracking_code)->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x onerror=alert(2)>', $track);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $track);
    }

    public function test_xss_reflected_parameter_q_di_escape(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $response = $this->get('/permasalahan?q='.urlencode('<script>alert(1)</script>'))->assertOk();
        $html = $response->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_xss_old_input_di_escape_saat_validasi_gagal(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // GET dulu supaya redirect back() kembali ke /lapor (bawa old input).
        $this->get('/lapor')->assertOk();

        $response = $this->post('/lapor', $this->validPayload([
            'title' => '"><script>alert(1)</script> Jalan rusak',
            'description' => 'terlalu pendek',
        ]));
        $response->assertRedirect('/lapor');

        // Redirect diikuti MANUAL (bukan followingRedirects()):
        // validPayload() mengambil jawaban captcha lewat GET /lapor
        // SEBELUM post(), dan GET itu menghabiskan flag
        // followingRedirects() — post() sesudahnya tidak lagi
        // mengikuti redirect. Hasil akhirnya sama: form /lapor
        // dengan old input yang ter-escape.
        $html = $this->get('/lapor')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2: bocor data pelapor di halaman publik
    // ------------------------------------------------------------------

    public function test_data_pelapor_tidak_bocor_di_halaman_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        foreach (['/', '/lacak/'.$report->tracking_code, '/api/desa/'.$this->district->id] as $url) {
            $response = $this->get($url)->assertOk();
            $body = $response->getContent();
            $this->assertStringNotContainsString('Budi Santoso', $body, "Data pelapor bocor di {$url}");
            $this->assertStringNotContainsString('081234567890', $body, "No WA bocor di {$url}");
            $this->assertStringNotContainsString('RT 03 RW 01', $body, "Alamat detail bocor di {$url}");
        }

        // Form lacak sesudah pengalihan kode tidak ditemukan juga
        // tidak membocorkan apa-apa.
        $this->from('/lacak')->get('/lacak/LC-AAAAAAAA')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
        $this->get('/lacak')
            ->assertOk()
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890');

        // Sanity: laporan memang tampil di daftar laporan (itu data publik).
        // H10-10(a): judul laporan baru_masuk disembunyikan — yang
        // tampil teks pengganti.
        $this->get('/permasalahan')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('Jalan rusak parah di depan balai desa');
    }

    public function test_public_id_sebagai_slug_detail_tanpa_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // DIUBAH (B9, 2026-12-06): public_id kini adalah slug URL
        // publik halaman Detail Permasalahan (/permasalahan/{public_id})
        // — kode lacak TIDAK LAGI tampil sebagai slug publik (kode
        // lacak itu rahasia, hanya pelapor yang tahu). Sifat keamanan
        // yang TETAP dijaga: halaman publik mana pun (beranda, daftar,
        // detail, lacak) TIDAK PERNAH menampilkan data pelapor (nama,
        // WA, alamat detail). Halaman lacak sendiri juga tidak
        // menampilkan data pelapor, jadi public_id yang terlihat publik
        // tidak membuka akses ke data privat apa pun.
        $report = $this->createReport();

        $this->get('/permasalahan')->assertOk()
            // H10-10(a): judul laporan baru_masuk disembunyikan.
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('Jalan rusak parah di depan balai desa')
            ->assertSee('/permasalahan/'.$report->public_id, false)
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee('RT 03 RW 01')
            ->assertDontSee($report->tracking_code);

        // ZIP #102 (keputusan user 9 Des 09:41): laporan belum
        // disetujui tidak masuk seksi Laporan Terbaru beranda sama
        // sekali — tautan detailnya pun tidak tampil di beranda.
        $this->get('/')->assertOk()
            ->assertDontSee('/permasalahan/'.$report->public_id, false)
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee($report->tracking_code);

        $this->get('/permasalahan/'.$report->public_id)->assertOk()
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee('RT 03 RW 01')
            ->assertDontSee($report->tracking_code);

        $this->get('/lacak/'.$report->tracking_code)->assertOk()
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('081234567890')
            ->assertDontSee('RT 03 RW 01');
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2: upload foto — EXIF/GPS, polyglot, orientasi, dimensi
    // ------------------------------------------------------------------

    public function test_upload_foto_exif_gps_dihapus(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $file = new UploadedFile(
            base_path('tests/Fixtures/foto-exif-gps.jpg'), 'bukti.jpg', 'image/jpeg', null, true
        );

        $this->post('/lapor', $this->validPayload(['photo' => $file]))->assertStatus(302);

        $report = Report::first();
        $stored = Storage::disk('foto')->path($report->photo_path); // H20-r06 disk privat
        $this->assertNotFalse(@getimagesize($stored), 'File tersimpan harus tetap gambar valid');
        // Tanpa ext-exif, fungsi baca EXIF tidak ada — @ TIDAK menahan
        // Error fungsi tak dikenal, jadi baca EXIF di sini di-guard
        // (sama seperti guard B3 di PhotoStorage): yang diuji di
        // lingkungan tanpa exif adalah foto tetap tersimpan valid;
        // hilangnya tag GPS dibuktikan penuh di PHP dengan exif.
        $exif = function_exists('exif_read_data') ? @exif_read_data($stored) : false;
        $this->assertTrue($exif === false || empty($exif['GPSLatitude'] ?? null), 'EXIF GPS harus hilang dari file tersimpan');
    }

    public function test_upload_foto_polyglot_php_dihapus(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $file = new UploadedFile(
            base_path('tests/Fixtures/foto-polyglot.jpg'), 'bukti.jpg', 'image/jpeg', null, true
        );

        $this->post('/lapor', $this->validPayload(['photo' => $file]))->assertStatus(302);

        $report = Report::first();
        $content = Storage::disk('foto')->get($report->photo_path);
        $this->assertStringNotContainsString('<?php', $content);
        $this->assertStringNotContainsString('system(', $content);
        $this->assertNotFalse(@getimagesize(Storage::disk('foto')->path($report->photo_path)));
    }

    public function test_upload_foto_orientasi_exif_diterapkan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Test ini HANYA bermakna bila ext-exif terpasang: tanpa exif,
        // PhotoStorage sengaja memakai orientasi default 1 (B3, ZIP
        // #34) dan foto 40x20 tetap 40x20 — bukan bug. Di VM tanpa
        // exif test di-skip; di deploy dengan ext-exif (composer.json,
        // pekerja E) test ini berjalan penuh.
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('ext-exif tidak terpasang di PHP ini — rotasi EXIF tidak bisa diuji.');
        }

        // Fixture 40x20 dengan Orientation=6: setelah dikoreksi jadi 20x40.
        $file = new UploadedFile(
            base_path('tests/Fixtures/foto-orientasi-6.jpg'), 'bukti.jpg', 'image/jpeg', null, true
        );

        $this->post('/lapor', $this->validPayload(['photo' => $file]))->assertStatus(302);

        $report = Report::first();
        [$width, $height] = getimagesize(Storage::disk('foto')->path($report->photo_path));
        $this->assertSame(20, $width);
        $this->assertSame(40, $height);
        // GD menulis segmen COMMENT ("CREATOR: gd-jpeg ...") — itu bukan
        // EXIF. Yang harus hilang: tag Orientation (dan GPS/Make/Model).
        $exif = @exif_read_data(Storage::disk('foto')->path($report->photo_path));
        $this->assertTrue($exif === false || empty($exif['Orientation'] ?? null), 'Tag EXIF Orientation harus hilang setelah koreksi diterapkan');
    }

    public function test_upload_foto_dimensi_raksasa_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // PNG 9000x10: file kecil, lebar raksasa (decompression bomb).
        $lebar = sys_get_temp_dir().'/'.uniqid('lc-test-', true).'.png';
        $img = imagecreatetruecolor(9000, 10);
        imagefill($img, 0, 0, imagecolorallocate($img, 10, 200, 60));
        imagepng($img, $lebar);
        imagedestroy($img);

        $this->post('/lapor', $this->validPayload([
            'photo' => new UploadedFile($lebar, 'lebar.png', 'image/png', null, true),
        ]))->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);

        // JPEG 5000x5000 = 25 megapiksel (di atas batas 24 MP).
        $besar = sys_get_temp_dir().'/'.uniqid('lc-test-', true).'.jpg';
        $img2 = imagecreatetruecolor(5000, 5000);
        imagefill($img2, 0, 0, imagecolorallocate($img2, 200, 30, 30));
        imagejpeg($img2, $besar, 85);
        imagedestroy($img2);

        $this->post('/lapor', $this->validPayload([
            'photo' => new UploadedFile($besar, 'besar.jpg', 'image/jpeg', null, true),
        ]))->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_upload_foto_12mp_masih_diterima(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Foto HP 4000x3000 (12 MP) harus tetap lolos — batas 24 MP.
        $path = sys_get_temp_dir().'/'.uniqid('lc-test-', true).'.jpg';
        $img = imagecreatetruecolor(4000, 3000);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 120, 200));
        imagejpeg($img, $path, 85);
        imagedestroy($img);

        $this->post('/lapor', $this->validPayload([
            'photo' => new UploadedFile($path, 'foto-hp.jpg', 'image/jpeg', null, true),
        ]))->assertStatus(302);
        $this->assertDatabaseCount('reports', 1);
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2: throttle — bucket terpisah & X-Forwarded-For
    // ------------------------------------------------------------------

    public function test_throttle_bucket_lapor_dan_login_terpisah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 0; $i < 10; $i++) {
            // WA BERBEDA tiap kiriman (lihat test_rate_limit_lapor):
            // batas harian 5/WA/hari bukan yang diuji di sini.
            $this->post('/lapor', $this->validPayload(['title' => "Laporan bucket ke-{$i} jalan rusak", 'reporter_wa' => '08120000010'.$i]))->assertStatus(302);
        }
        $this->post('/lapor', $this->validPayload(['title' => 'Laporan bucket ke-11 jalan rusak']))->assertStatus(429);

        // Bucket login admin tidak ikut habis — login gagal biasa (302), bukan 429.
        // CAPTCHA admin (2026-12-06): tiap POST butuh jawaban soal baru.
        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah', 'captcha' => $this->captchaJawaban('/admin/login')])
            ->assertStatus(302)
            ->assertSessionHasErrors('email');
    }

    public function test_throttle_tidak_bisa_dibobol_lewat_x_forwarded_for(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // B2 (ZIP #34): X-Forwarded-For dari IP PUBLIK diabaikan —
        // penyerang terhubung langsung (REMOTE_ADDR = IP publiknya),
        // jadi ganti IP palsu tidak mereset bucket. REMOTE_ADDR
        // sengaja disetel publik di sini: 127.0.0.1 adalah proxy
        // lokal tepercaya (masuk daftar trusted proxies), sehingga
        // XFF dari localhost MEMANG dihormati — lihat
        // DeploySecurityTest untuk kedua sisi perilaku itu.
        for ($i = 0; $i < 10; $i++) {
            // WA BERBEDA tiap kiriman (lihat test_rate_limit_lapor):
            // batas harian 5/WA/hari bukan yang diuji di sini.
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
                ->withHeaders(['X-Forwarded-For' => '203.0.113.1'])
                ->post('/lapor', $this->validPayload(['title' => "Laporan XFF ke-{$i} jalan rusak", 'reporter_wa' => '08120000020'.$i]))
                ->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.2'])
            ->post('/lapor', $this->validPayload(['title' => 'Laporan XFF ke-11 jalan rusak']))
            ->assertStatus(429);
    }

    public function test_throttle_lacak_60_per_menit_lalu_429(): void
    {
        // Kode BERBEDA tiap request: lockout per kode+IP (OWASP #19,
        // ZIP #34) mengunci satu kode sesudah 5 gagal — test ini
        // menguji throttle route 60/menit/IP, bukan lockout itu, jadi
        // tiap tebakan memakai kode lain (tetap dialihkan ke form
        // lacak, bukan 429).
        for ($i = 0; $i < 60; $i++) {
            $this->get('/lacak/LC-'.str_pad((string) $i, 8, '0', STR_PAD_LEFT))->assertRedirect();
        }

        $this->get('/lacak/LC-99999999')->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // Hunt ronde 2: seeder admin & sesi
    // ------------------------------------------------------------------

    public function test_seeder_admin_tidak_memakai_kata_sandi_default(): void
    {
        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@lampungcare.local')->first();
        $this->assertNotNull($admin);
        $this->assertFalse(Hash::check('admin123', $admin->password));
        $this->assertFalse(Hash::check('password', $admin->password));
        $this->assertFalse(Hash::check('admin', $admin->password));
    }

    public function test_session_id_berganti_setelah_login(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Akun HARUS ber-role admin: login admin menolak akun warga
        // (cek role A18). Role tidak ada di $fillable, ditulis lewat
        // assignment langsung (jalur tepercaya).
        $admin = User::create([
            'name' => 'Admin Lampung Care',
            'email' => 'admin@lampungcare.local',
            'password' => Hash::make('admin123'),
        ]);
        $admin->role = 'admin';
        $admin->save();

        $this->get('/admin/login')->assertOk();
        $sebelum = session()->getId();
        $this->assertNotEmpty($sebelum);

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'admin123', 'captcha' => $this->captchaJawaban('/admin/login')]))
            ->assertRedirect('/admin');
        $this->assertAuthenticated('admin');

        $this->assertNotSame($sebelum, session()->getId());
    }

    public function test_login_email_tidak_ada_pesan_generik_sama(): void
    {
        // Pesan & status sama persis untuk email tak dikenal dan password salah
        // (tidak ada enumerasi akun lewat isi respons).
        // CAPTCHA admin (2026-12-06): tiap POST butuh jawaban soal baru.
        $tidakAda = $this->post('/admin/login', ['email' => 'tidakada@lampungcare.local', 'password' => 'salah-salah', 'captcha' => $this->captchaJawaban('/admin/login')]);
        $tidakAda->assertSessionHasErrors('email');
        $this->assertSame('Email atau kata sandi salah.', session('errors')->get('email')[0]);
        $this->assertGuest();
    }

    // ------------------------------------------------------------------
    // Hunt integrasi brief (2026-12-04): endpoint peta + popup Leaflet
    // ------------------------------------------------------------------

    public function test_api_peta_markers_hanya_data_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'latitude' => -5.0310,
            'longitude' => 105.5750,
        ]);

        $response = $this->getJson('/api/peta/markers')->assertOk();
        $markers = $response->json('markers');
        $this->assertCount(1, $markers);

        $marker = $markers[0];
        // Kunci publik yang diizinkan (tanpa nama/WA/alamat detail).
        // 'id' DIHAPUS dari respons (2026-12-07, opsi 2): ID berurutan
        // membocorkan jumlah total laporan — diganti 'public_id'.
        foreach (['public_id', 'judul', 'kategori', 'kecamatan', 'desa', 'deskripsi', 'foto', 'status', 'lat', 'lng', 'warna', 'is_demo'] as $key) {
            $this->assertArrayHasKey($key, $marker);
        }
        $this->assertArrayNotHasKey('id', $marker);
        // Kunci privat tidak boleh ada, dalam bentuk apa pun.
        foreach (['reporter_name', 'reporter_wa', 'reporter', 'wa', 'address_detail', 'alamat'] as $key) {
            $this->assertArrayNotHasKey($key, $marker);
        }
        $body = $response->getContent();
        $this->assertStringNotContainsString('Budi Santoso', $body);
        $this->assertStringNotContainsString('081234567890', $body);
        $this->assertStringNotContainsString('RT 03 RW 01', $body);
    }

    public function test_popup_peta_escape_tanda_kutip_di_atribut_alt(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // TEMUAN hunt integrasi: escapeHtml() di map/index.blade.php dulu
        // hanya mengandalkan div.innerHTML, yang TIDAK meng-escape tanda
        // kutip — judul berisi `" onerror="alert(1)` lolos menjadi atribut
        // onerror hidup di popup Leaflet (stored XSS). Perbaikan: escape
        // juga " dan '. Kunci di sini: kode escape yang diperkuat harus
        // ada di JS peta yang dimuat beranda (peta kini di beranda sejak
        // /peta dihapus A31, 2026-12-06). Sejak rebuild publik
        // (2026-12-05) JS itu tinggal di public/js/preview-map.js
        // (bukan lagi inline di Blade), jadi yang diperiksa adalah isi
        // file JS tersebut + tag <script>-nya di halaman.
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('js/preview-map.js', $html);
        $js = file_get_contents(public_path('js/preview-map.js'));
        $this->assertStringContainsString("replace(/\"/g, '&quot;')", $js);
        $this->assertStringContainsString("replace(/'/g, '&#39;')", $js);
    }

    public function test_laporan_anonim_tidak_menampilkan_nama_di_admin_dan_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Nama TETAP opsional, WA WAJIB (keputusan user 5 Des 2026):
        // laporan tanpa nama tapi WA terisi tersimpan (nama null, WA
        // tersimpan), nama tidak boleh bocor ke mana pun dan tidak
        // boleh merusak dasbor admin (tampil 'Anonim' di admin, tetap
        // tidak tampil di publik).
        $this->post('/lapor', array_merge(
            $this->validPayload(),
            ['reporter_name' => null]
        ))->assertStatus(302);

        $report = Report::first();
        $this->assertNull($report->reporter_name);
        $this->assertSame('081234567890', $report->reporter_wa);

        $this->get('/lacak/'.$report->tracking_code)->assertOk()
            ->assertDontSee('Anonim');
        $this->get('/permasalahan')->assertOk()
            ->assertDontSee('Anonim');
    }

    public function test_admin_tidak_menampilkan_wa_lengkap_di_semua_halaman_admin(): void
    {
        // Nomor WA lengkap TIDAK BOLEH muncul di halaman admin mana pun
        // — dasbor, daftar, detail, aspirasi, peta (JSON marker ikut
        // diperiksa karena disisipkan ke halaman), maupun pengaturan.
        $this->seed([\Database\Seeders\AdminSeeder::class, \Database\Seeders\InstitutionSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);

        $report = $this->createReport([
            'reporter_wa' => '081234567890',
            'aspirasi' => 'Warga berharap jalan segera diaspal ulang.',
        ]);
        $report->forceFill(['latitude' => -5.05, 'longitude' => 105.75])->save();

        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        // Halaman yang menampilkan WA: wajib tersamar.
        foreach (['/admin', '/admin/laporan', '/admin/laporan/'.$report->id, '/admin/aspirasi'] as $uri) {
            $this->get($uri)->assertOk()
                ->assertSee('08123****67890')
                ->assertDontSee('081234567890');
        }

        // Halaman yang tidak menampilkan WA: nomor lengkap tetap tidak
        // boleh bocor (mis. lewat JSON marker peta).
        foreach (['/admin/laporan/hari-ini', '/admin/peta', '/admin/pengaturan'] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('081234567890');
        }
    }

    public function test_detail_admin_xss_judul_di_escape(): void
    {
        $this->seed([\Database\Seeders\AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);

        $report = $this->createReport(['title' => '<script>alert(1)</script> Jalan Rusak']);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        $this->get('/admin/laporan/'.$report->id)->assertOk()
            // Argumen kedua false: jangan escape lagi — kita memeriksa
            // HTML mentah. Tanpa false, assertDontSee meng-escape inputnya
            // sendiri sehingga justru menegaskan bentuk ter-escape TIDAK ada.
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_pencarian_admin_sql_injection_tidak_membocorkan_semua(): void
    {
        $this->seed([\Database\Seeders\AdminSeeder::class]);
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);

        $this->createReport(['title' => 'Jembatan Kaliwungu Retak Parah']);
        $this->createReport(['title' => 'Drainase Pasar Tersumbat']);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        $this->get('/admin/laporan?q='.urlencode("' OR '1'='1"))->assertOk()
            ->assertDontSee('Jembatan Kaliwungu Retak Parah')
            ->assertDontSee('Drainase Pasar Tersumbat');
    }
}
