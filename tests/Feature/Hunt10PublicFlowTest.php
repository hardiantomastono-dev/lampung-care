<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportSupport;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt putaran 10 — KELOMPOK 1 "Alur publik": H10-01, H10-10(a),
 * H10-09, S-07, S-06 (jalur /lapor), H10-R12, H10-R13, H10-R11.
 */
class Hunt10PublicFlowTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    /**
     * Hash IP klien tes (127.0.0.1) untuk tabel laporan_ip
     * (ZIP #71: satu baris per kiriman, jendela geser 24 jam —
     * sebelumnya counter agregat laporan_harian_ip, H12-M4;
     * lihat isiKuotaIp() / hitunganKuotaIp()).
     */
    private function hashIpLapor(): string
    {
        return hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));
    }

    /** Isi kuota kiriman IP langsung di tabel laporan_ip (ZIP #71). */
    private function isiKuotaIp(int $jumlah): void
    {
        for ($i = 0; $i < $jumlah; $i++) {
            DB::table('laporan_ip')->insert([
                'ip_hash' => $this->hashIpLapor(),
                'created_at' => now(),
            ]);
        }
    }

    /** Hitungan kiriman IP ini dalam 24 jam terakhir (0 bila belum ada baris). */
    private function hitunganKuotaIp(): int
    {
        return (int) DB::table('laporan_ip')
            ->where('ip_hash', $this->hashIpLapor())
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    private function beriDukungan(Report $report, int $jumlah): void
    {
        $ipHash = hash_hmac('sha256', '127.0.0.1', (string) config('app.key'));

        for ($i = 0; $i < $jumlah; $i++) {
            ReportSupport::create([
                'report_id' => $report->id,
                'token_hash' => hash_hmac('sha256', 'token-'.$report->id.'-'.$i, (string) config('app.key')),
                'ip_hash' => $ipHash,
            ]);
        }
    }

    // ------------------------------------------------------------------
    // H10-01 — pencarian server tidak boleh menjadi oracle atas
    // deskripsi laporan yang belum disetujui.
    // ------------------------------------------------------------------

    public function test_h10_01_pencarian_tidak_mencocokkan_deskripsi_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jalan Rusak ZEBRAKATA Di Sukadana',
            'description' => 'DESKRIPSI-TERSEMBUNYI-UNIK-777',
            'status' => Report::STATUS_BARU,
        ]);

        // Kata yang HANYA ada di deskripsi tersembunyi: tidak ketemu.
        $this->get('/permasalahan?q='.urlencode('DESKRIPSI-TERSEMBUNYI-UNIK-777'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');

        // H11-01 (menggantikan perilaku H10-01): kata yang HANYA ada
        // di JUDUL tersembunyi juga TIDAK ketemu — judul laporan
        // baru_masuk / diperiksa_ai ikut disembunyikan (H10-10a),
        // jadi pencarian judulnya adalah oracle yang sama dengan
        // deskripsi. Dulu test ini meng-assert judul "tetap bisa
        // dicari"; perilaku itu yang diperbaiki H11-01.
        $this->get('/permasalahan?q='.urlencode('ZEBRAKATA'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');
    }

    public function test_h10_01_pencarian_deskripsi_laporan_disetujui_tetap_jalan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'DESKRIPSI-DISETUJUI-UNIK-777',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->get('/permasalahan?q='.urlencode('DESKRIPSI-DISETUJUI-UNIK-777'))
            ->assertOk()
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-777');
    }

    // ------------------------------------------------------------------
    // H10-10(a) — judul laporan belum disetujui ikut disembunyikan di
    // semua permukaan publik; pemilik terverifikasi tetap melihatnya.
    // ------------------------------------------------------------------

    public function test_h10_10a_judul_disembunyikan_di_daftar_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);
        $this->createReport([
            'title' => 'JUDUL-DISETUJUI-UNIK-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('JUDUL-TERSEMBUNYI-UNIK-888')
            ->assertSee('JUDUL-DISETUJUI-UNIK-888')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    public function test_h10_10a_judul_disembunyikan_di_api_peta(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'status' => Report::STATUS_BARU,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);
        $disetujui = $this->createReport([
            'title' => 'JUDUL-DISETUJUI-UNIK-888',
            'status' => Report::STATUS_TERUSKAN,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
        ]);

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));

        $this->assertSame(
            Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI,
            $markers->firstWhere('public_id', $baru->public_id)['judul']
        );
        $this->assertSame(
            'JUDUL-DISETUJUI-UNIK-888',
            $markers->firstWhere('public_id', $disetujui->public_id)['judul']
        );
    }

    public function test_h10_10a_judul_disembunyikan_di_detail_publik_dan_bagikan_wa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);

        $this->get('/permasalahan/'.$baru->public_id)
            ->assertOk()
            ->assertDontSee('JUDUL-TERSEMBUNYI-UNIK-888')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    public function test_h10_10a_judul_disembunyikan_di_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);

        $this->get('/lacak/'.$baru->tracking_code)
            ->assertOk()
            ->assertDontSee('JUDUL-TERSEMBUNYI-UNIK-888')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    public function test_h10_10a_judul_disembunyikan_di_daftar_juga_banyak_didukung(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $tersembunyi = $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_BARU,
        ]);
        $this->beriDukungan($tersembunyi, 2);

        $utama = $this->createReport([
            'title' => 'JUDUL-UTAMA-DISETUJUI-888',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_SELESAI,
        ]);

        // Detail laporan utama memuat "Juga Banyak Didukung" — judul
        // laporan tersembunyi di sana tidak boleh bocor.
        $this->get('/permasalahan/'.$utama->public_id)
            ->assertOk()
            ->assertDontSee('JUDUL-TERSEMBUNYI-UNIK-888');
    }

    public function test_h10_10a_pemilik_terverifikasi_tetap_melihat_judul_sendiri(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->createReport([
            'title' => 'JUDUL-TERSEMBUNYI-UNIK-888',
            'description' => 'DESKRIPSI-MILIK-SAYA-888',
            'status' => Report::STATUS_BARU,
        ]);

        $this->withSession([
            'riwayat_verified:'.$baru->tracking_code => true,
            'riwayat_verified_at:'.$baru->tracking_code => now()->timestamp,
        ])->get('/riwayat/'.$baru->tracking_code)
            ->assertOk()
            ->assertSee('JUDUL-TERSEMBUNYI-UNIK-888')
            ->assertSee('DESKRIPSI-MILIK-SAYA-888')
            ->assertDontSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    // ------------------------------------------------------------------
    // H10-09 — pesan 429 batas harian generik (per WA = per IP).
    // ------------------------------------------------------------------

    public function test_h10_09_pesan_batas_harian_wa_generik_sama_dengan_per_ip(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Isi batas 5 laporan/hari untuk satu nomor WA.
        for ($i = 0; $i < 5; $i++) {
            $this->createReport(['reporter_wa' => '081234567890', 'title' => "Laporan WA ke-{$i} jalan rusak"]);
        }

        $response = $this->post('/lapor', $this->validPayload(['reporter_wa' => '081234567890']));

        // Pesan generik yang sama dengan batas per IP — tanpa menyebut
        // nomor WA maupun angka batasnya (oracle H10-09 tertutup).
        $response->assertStatus(429)
            ->assertSessionHasErrors(['reporter_wa' => 'Batas laporan (24 jam) sudah tercapai. Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah laporan tertua Anda dalam jendela itu.']);
    }

    public function test_h10_09_pesan_batas_harian_ip_sama_generiknya(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Isi batas 20 laporan/jendela-24-jam/IP langsung di tabel
        // kiriman (ZIP #71: satu baris per kiriman di laporan_ip —
        // sebelumnya counter agregat laporan_harian_ip, H12-M4).
        $this->isiKuotaIp(20);

        $response = $this->post('/lapor', $this->validPayload(['reporter_wa' => '081299999999']));

        $response->assertStatus(429)
            ->assertSessionHasErrors(['reporter_wa' => 'Batas laporan (24 jam) sudah tercapai. Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah laporan tertua Anda dalam jendela itu.']);
    }

    // ------------------------------------------------------------------
    // S-07 — hit batas harian per IP hanya untuk kiriman sukses, dan
    // tercatat di dalam transaksi simpan (bukan sesudahnya).
    // ------------------------------------------------------------------

    public function test_s07_kiriman_sukses_menghabiskan_satu_kuota_ip(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload())->assertStatus(302);

        // ZIP #71: kuota kini tercatat sebagai baris kiriman di
        // tabel laporan_ip, bukan counter agregat (H12-M4) maupun
        // RateLimiter.
        $this->assertSame(1, $this->hitunganKuotaIp());
        $this->assertDatabaseCount('reports', 1);
    }

    public function test_s07_kiriman_gagal_batas_wa_tidak_menghabiskan_kuota_ip(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 0; $i < 5; $i++) {
            $this->createReport(['reporter_wa' => '081234567890', 'title' => "Laporan WA ke-{$i} jalan rusak"]);
        }

        // Kiriman ke-6 nomor yang sama: ditolak 429 (pemeriksaan
        // kedua di dalam transaksi melempar sebelum hit) — kuota IP
        // tetap utuh, jadi kiriman lain dari IP ini masih bisa masuk.
        $this->post('/lapor', $this->validPayload(['reporter_wa' => '081234567890']))
            ->assertStatus(429);

        $this->assertSame(0, $this->hitunganKuotaIp());

        $this->post('/lapor', $this->validPayload(['reporter_wa' => '081299999999']))
            ->assertStatus(302);
        $this->assertSame(1, $this->hitunganKuotaIp());
    }

    // ------------------------------------------------------------------
    // S-06 (jalur /lapor) — pesan captcha kedaluwarsa dibedakan.
    // ------------------------------------------------------------------

    public function test_s06_lapor_captcha_kedaluwarsa_pesan_kedaluwarsa(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $payload = $this->validPayload();
        $payload['captcha'] = '12';

        // Tantangan kedaluwarsa di session (jawaban '12' benar untuk
        // soal '6 + 6', tapi soalnya sudah lewat masa berlaku).
        $this->withSession([
            'captcha_soal:lapor' => '6 + 6',
            'captcha_hash:lapor' => Hash::make('12'),
            'captcha_kadaluarsa:lapor' => now()->subMinute()->timestamp,
        ])->post('/lapor', $payload)
            ->assertStatus(422)
            ->assertSessionHasErrors(['captcha' => 'Soal sudah kedaluwarsa, soal baru ditampilkan.']);

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_s06_lapor_captcha_salah_tetap_pesan_salah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Tantangan harus ada dulu di session (GET /lapor) — tanpa
        // tantangan, periksaDenganPesan mengembalikan PESAN_KEDALUWARSA
        // (sesi hilang = soal kedaluwarsa), bukan PESAN_SALAH.
        $this->get('/lapor')->assertOk();

        $this->post('/lapor', $this->validPayload(['captcha' => '999']))
            ->assertStatus(422)
            ->assertSessionHasErrors(['captcha' => 'Jawaban hitungan salah. Coba lagi.']);
        $this->assertDatabaseCount('reports', 0);
    }

    // ------------------------------------------------------------------
    // H10-R12 — pencarian "lampung" / "timur" konsisten beranda vs
    // /permasalahan (server ikut mencocokkan).
    // ------------------------------------------------------------------

    public function test_h10_r12_pencarian_lampung_dan_timur_menemukan_laporan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        $this->get('/permasalahan?q='.urlencode('lampung'))
            ->assertOk()
            ->assertSee('Jalan Rusak Di Sukadana')
            ->assertDontSee('Belum ada laporan.');

        $this->get('/permasalahan?q='.urlencode('timur'))
            ->assertOk()
            ->assertSee('Jalan Rusak Di Sukadana')
            ->assertDontSee('Belum ada laporan.');

        $this->get('/permasalahan?q='.urlencode('Lampung Timur'))
            ->assertOk()
            ->assertSee('Jalan Rusak Di Sukadana');
    }

    // ------------------------------------------------------------------
    // H10-R13 — detail vs kartu disamakan.
    // ------------------------------------------------------------------

    public function test_h10_r13_detail_sembunyikan_dukungan_bila_nol(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);

        // Kartu (daftar) sudah menyembunyikan bila 0; detail kini sama.
        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('0 dukungan');
        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            ->assertDontSee('0 dukungan');
    }

    public function test_h10_r13_detail_tampilkan_dukungan_bila_ada_dan_dinas_tujuan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TERUSKAN,
        ]);
        $this->beriDukungan($report, 2);

        $this->get('/permasalahan/'.$report->public_id)
            ->assertOk()
            // Angka dukungan dirender "<strong>2</strong> dukungan"
            // (tag di tengah) — assertSeeText memeriksa teks polos.
            ->assertSeeText('2 dukungan')
            ->assertSee('Dinas tujuan: Menunggu penentuan admin');

        // Kartu juga menampilkan dinas tujuan (sudah sejak dulu).
        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Dinas tujuan: Menunggu penentuan admin');
    }

    public function test_h10_r13_lacak_label_ditolak_bukan_dibatalkan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->createReport([
            'title' => 'Jalan Rusak Di Sukadana',
            'description' => 'Deskripsi biasa yang cukup panjang.',
            'status' => Report::STATUS_TOLAK,
        ]);

        $this->get('/lacak/'.$ditolak->tracking_code)
            ->assertOk()
            ->assertSee('Ditolak')
            ->assertDontSee('Dibatalkan');
    }

    // ------------------------------------------------------------------
    // H10-R11 — peta beranda gagal dimuat menampilkan pesan gagal
    // (penjaga statis: tidak ada lagi .catch yang menelan error
    // diam-diam; tidak ada harness JS di suite ini).
    // ------------------------------------------------------------------

    public function test_h10_r11_preview_map_menampilkan_pesan_gagal_bukan_menelan_error(): void
    {
        $js = file_get_contents(public_path('js/preview-map.js'));

        $this->assertStringContainsString('Gagal memuat penanda peta. Coba muat ulang halaman.', $js);
        $this->assertStringContainsString('tampilkanGalatPeta', $js);
        $this->assertStringNotContainsString('peta tetap tampil tanpa pin', $js);
    }
}
