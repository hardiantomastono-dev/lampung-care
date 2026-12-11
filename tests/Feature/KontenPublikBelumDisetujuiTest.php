<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Opsi 1 (keputusan user 2026-12-07, 18:26 — MENGGANTIKAN opsi 2):
 * konten penuh laporan tampil di publik HANYA sesudah admin
 * menyetujui (status diteruskan). Laporan berstatus baru_masuk,
 * diperiksa_ai, DAN menunggu_admin tetap tampil di publik, tapi
 * FOTO dan DESKRIPSINYA (dan kronologi/dampak/aspirasi)
 * DISEMBUNYIKAN sampai disetujui — yang tampil hanya judul +
 * status + teks "Menunggu verifikasi.".
 * Berlaku di daftar publik, API peta (+ kartu di bawah peta),
 * detail publik, dan halaman lacak. Pemilik TERVERIFIKASI di Riwayat
 * Saya tetap melihat foto + deskripsi laporannya sendiri.
 * Laporan ditolak tetap tidak menampilkan isinya di publik:
 * daftar, peta, dan detail hanya menampilkan halaman ramah
 * (S-03) tanpa judul, deskripsi, foto, maupun data pelapor.
 */
class KontenPublikBelumDisetujuiTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    private function buatLaporan(string $status, string $deskripsiUnik, string $judul = 'Jalan Rusak Di Sukadana'): Report
    {
        return $this->createReport([
            'title' => $judul,
            'description' => $deskripsiUnik,
            'status' => $status,
            'latitude' => -5.123456,
            'longitude' => 105.654321,
            'kronologi' => 'KRONOLOGI-UNIK-'.$status,
            'dampak' => 'DAMPAK-UNIK-'.$status,
            'aspirasi' => 'ASPIRASI-UNIK-'.$status,
        ]);
    }

    public function test_helper_konten_publik_disembunyikan(): void
    {
        // 'status' SENGAJA tidak ada di $fillable Report — jadi
        // assignment langsung, bukan lewat konstruktor (mass
        // assignment akan mengabaikannya dan status jadi null).
        $periksa = function (string $status): bool {
            $report = new Report;
            $report->status = $status;

            return $report->kontenPublikDisembunyikan();
        };

        $this->assertTrue($periksa(Report::STATUS_BARU));
        $this->assertTrue($periksa(Report::STATUS_AI));
        // Opsi 1 (2026-12-07, 18:26): menunggu_admin ikut
        // disembunyikan — konten penuh baru tampil sesudah
        // diteruskan (dulu, di bawah opsi 2, menunggu_admin tampil
        // penuh).
        $this->assertTrue($periksa(Report::STATUS_ADMIN));
        $this->assertFalse($periksa(Report::STATUS_TERUSKAN));
        $this->assertFalse($periksa(Report::STATUS_SELESAI));
        $this->assertFalse($periksa(Report::STATUS_TOLAK));
    }

    public function test_daftar_publik_sembunyikan_foto_dan_deskripsi_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345');
        $ai = $this->buatLaporan(Report::STATUS_AI, 'DESKRIPSI-AI-UNIK-12345');
        $menunggu = $this->buatLaporan(Report::STATUS_ADMIN, 'DESKRIPSI-MENUNGGU-UNIK-12345');
        $disetujui = $this->buatLaporan(Report::STATUS_TERUSKAN, 'DESKRIPSI-DISETUJUI-UNIK-12345');

        $response = $this->get('/permasalahan')->assertOk();

        // H10-10(a): JUDUL laporan yang belum disetujui ikut
        // disembunyikan — yang tampil teks pengganti. Judul laporan
        // yang sudah disetujui tetap tampil.
        $response->assertSee('Jalan Rusak Di Sukadana');
        $response->assertSee('Baru Masuk');
        $response->assertSee('Menunggu Verifikasi');

        // Foto + deskripsi laporan belum disetujui TIDAK tampil —
        // termasuk menunggu_admin (opsi 1).
        $response->assertDontSee('DESKRIPSI-BARU-UNIK-12345');
        $response->assertDontSee('DESKRIPSI-AI-UNIK-12345');
        $response->assertDontSee('DESKRIPSI-MENUNGGU-UNIK-12345');
        $response->assertDontSee('KRONOLOGI-UNIK-baru_masuk');
        $response->assertDontSee('KRONOLOGI-UNIK-diperiksa_ai');
        $response->assertDontSee('KRONOLOGI-UNIK-menunggu_admin');
        // Teks pengganti tampil.
        $response->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);

        // Laporan yang sudah disetujui tampil lengkap.
        $response->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345');
        $response->assertSee('foto-laporan/');
    }

    public function test_api_peta_sembunyikan_foto_dan_deskripsi_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345');
        $disetujui = $this->buatLaporan(Report::STATUS_TERUSKAN, 'DESKRIPSI-DISETUJUI-UNIK-12345');

        $response = $this->getJson('/api/peta/markers')->assertOk();
        $markers = collect($response->json('markers'));

        // ID berurutan TIDAK BOLEH bocor di respons peta.
        $this->assertFalse($markers->contains(fn ($m) => array_key_exists('id', $m)));
        $this->assertTrue($markers->contains(fn ($m) => ($m['public_id'] ?? null) === $baru->public_id));

        $markerBaru = $markers->firstWhere('public_id', $baru->public_id);
        $this->assertNotNull($markerBaru);
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $markerBaru['deskripsi']);
        $this->assertNull($markerBaru['foto']);
        // H10-10(a): judul laporan belum disetujui juga diganti teks
        // pengganti di marker peta (bukan judul aslinya); status
        // tetap tampil (label publik baru_masuk adalah 'Baru Masuk';
        // hanya diperiksa_ai yang berlabel 'Menunggu Verifikasi').
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $markerBaru['judul']);
        $this->assertSame('Baru Masuk', $markerBaru['status']);

        $markerDisetujui = $markers->firstWhere('public_id', $disetujui->public_id);
        $this->assertNotNull($markerDisetujui);
        $this->assertStringContainsString('DESKRIPSI-DISETUJUI-UNIK-12345', $markerDisetujui['deskripsi']);
        $this->assertStringContainsString('foto-laporan/', $markerDisetujui['foto']);
    }

    public function test_detail_publik_sembunyikan_foto_dan_deskripsi_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Judul laporan tersembunyi dibuat BERBEDA dari judul laporan
        // disetujui — keduanya tampil di "Juga Banyak Didukung" satu
        // sama lain, jadi judul yang sama tidak bisa dipakai untuk
        // membuktikan judul tersembunyi tidak bocor (H10-10(a)).
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345', 'JUDUL-BARU-TERSEMBUNYI-12345');
        $disetujui = $this->buatLaporan(Report::STATUS_SELESAI, 'DESKRIPSI-DISETUJUI-UNIK-12345', 'JUDUL-DISETUJUI-12345');
        $ditolak = $this->buatLaporan(Report::STATUS_TOLAK, 'DESKRIPSI-DITOLAK-UNIK-12345');

        $this->get('/permasalahan/'.$baru->public_id)
            ->assertOk()
            ->assertDontSee('JUDUL-BARU-TERSEMBUNYI-12345')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('DESKRIPSI-BARU-UNIK-12345')
            ->assertDontSee('KRONOLOGI-UNIK-baru_masuk')
            ->assertDontSee('DAMPAK-UNIK-baru_masuk')
            ->assertDontSee('ASPIRASI-UNIK-baru_masuk')
            ->assertDontSee('reports/contoh.jpg');

        $this->get('/permasalahan/'.$disetujui->public_id)
            ->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345')
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345')
            ->assertSee('foto-laporan/')
            ->assertSee('KRONOLOGI-UNIK-selesai');

        // Ditolak (S-03): BUKAN 404 — halaman ramah 200 yang
        // menjelaskan laporan ditolak, tanpa membocorkan isinya.
        $this->get('/permasalahan/'.$ditolak->public_id)
            ->assertOk()
            ->assertSee('Laporan Tidak Dapat Ditampilkan')
            ->assertSee('sudah ditolak')
            ->assertDontSee('DESKRIPSI-DITOLAK-UNIK-12345')
            ->assertDontSee('KRONOLOGI-UNIK-ditolak')
            ->assertDontSee('DAMPAK-UNIK-ditolak')
            ->assertDontSee('ASPIRASI-UNIK-ditolak')
            ->assertDontSee('reports/contoh.jpg');
    }

    public function test_lacak_publik_sembunyikan_foto_dan_deskripsi_laporan_belum_disetujui(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345', 'JUDUL-BARU-TERSEMBUNYI-12345');
        $disetujui = $this->buatLaporan(Report::STATUS_TERUSKAN, 'DESKRIPSI-DISETUJUI-UNIK-12345', 'JUDUL-DISETUJUI-12345');

        $this->get('/lacak/'.$baru->tracking_code)
            ->assertOk()
            ->assertDontSee('JUDUL-BARU-TERSEMBUNYI-12345')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('DESKRIPSI-BARU-UNIK-12345')
            ->assertDontSee('reports/contoh.jpg');

        $this->get('/lacak/'.$disetujui->tracking_code)
            ->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345')
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345')
            ->assertSee('foto-laporan/');
    }

    public function test_menunggu_admin_tersembunyi_di_semua_permukaan_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Opsi 1 (2026-12-07, 18:26): laporan menunggu_admin
        // (status yang didapat langsung sesudah kirim, lewat analisis
        // sinkron Agen AI) konten penuhnya TERSEMBUNYI di publik
        // sampai admin menyetujui (diteruskan).
        $menunggu = $this->buatLaporan(Report::STATUS_ADMIN, 'DESKRIPSI-MENUNGGU-UNIK-12345', 'JUDUL-MENUNGGU-TERSEMBUNYI-12345');

        // Daftar publik: judul + deskripsi + narasi tidak tampil.
        $this->get('/permasalahan')->assertOk()
            ->assertDontSee('JUDUL-MENUNGGU-TERSEMBUNYI-12345')
            ->assertDontSee('DESKRIPSI-MENUNGGU-UNIK-12345')
            ->assertDontSee('KRONOLOGI-UNIK-menunggu_admin')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);

        // Detail publik: judul + deskripsi + narasi + foto tidak tampil.
        $this->get('/permasalahan/'.$menunggu->public_id)->assertOk()
            ->assertDontSee('JUDUL-MENUNGGU-TERSEMBUNYI-12345')
            ->assertDontSee('DESKRIPSI-MENUNGGU-UNIK-12345')
            ->assertDontSee('KRONOLOGI-UNIK-menunggu_admin')
            ->assertDontSee('DAMPAK-UNIK-menunggu_admin')
            ->assertDontSee('ASPIRASI-UNIK-menunggu_admin')
            ->assertDontSee('reports/contoh.jpg')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);

        // Lacak publik: sama — konten penuh tersembunyi.
        $this->get('/lacak/'.$menunggu->tracking_code)->assertOk()
            ->assertDontSee('JUDUL-MENUNGGU-TERSEMBUNYI-12345')
            ->assertDontSee('DESKRIPSI-MENUNGGU-UNIK-12345')
            ->assertDontSee('KRONOLOGI-UNIK-menunggu_admin')
            ->assertDontSee('reports/contoh.jpg')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);

        // API peta: judul + deskripsi diganti teks pengganti, foto null.
        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $marker = $markers->firstWhere('public_id', $menunggu->public_id);
        $this->assertNotNull($marker);
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $marker['judul']);
        $this->assertSame(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI, $marker['deskripsi']);
        $this->assertNull($marker['foto']);

        // Pencarian publik: kata dari judul/deskripsi tersembunyi
        // tidak menemukan laporan (bukan oracle).
        $this->get('/permasalahan?q='.urlencode('JUDUL-MENUNGGU-TERSEMBUNYI-12345'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');
        $this->get('/permasalahan?q='.urlencode('DESKRIPSI-MENUNGGU-UNIK-12345'))
            ->assertOk()
            ->assertSee('Tidak ada laporan yang cocok dengan pencarian/filter ini.');

        // Dukungan diblokir sampai disetujui.
        $this->post('/permasalahan/'.$menunggu->public_id.'/dukung')
            ->assertSessionHas('support_error', 'Laporan ini masih menunggu verifikasi, sehingga belum dapat didukung.');
        $this->assertDatabaseCount('report_supports', 0);
    }

    public function test_diteruskan_tampil_penuh_di_semua_permukaan_publik(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Sisi lain opsi 1: begitu admin menyetujui (diteruskan),
        // konten penuh tampil di semua permukaan publik.
        $disetujui = $this->buatLaporan(Report::STATUS_TERUSKAN, 'DESKRIPSI-DISETUJUI-UNIK-12345', 'JUDUL-DISETUJUI-12345');

        $this->get('/permasalahan')->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345')
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345');

        $this->get('/permasalahan/'.$disetujui->public_id)->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345')
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345')
            ->assertSee('KRONOLOGI-UNIK-diteruskan')
            ->assertSee('DAMPAK-UNIK-diteruskan')
            ->assertSee('ASPIRASI-UNIK-diteruskan')
            ->assertSee('foto-laporan/');

        $this->get('/lacak/'.$disetujui->tracking_code)->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345')
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345')
            ->assertSee('KRONOLOGI-UNIK-diteruskan');

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $marker = $markers->firstWhere('public_id', $disetujui->public_id);
        $this->assertNotNull($marker);
        $this->assertSame('JUDUL-DISETUJUI-12345', $marker['judul']);
        $this->assertStringContainsString('DESKRIPSI-DISETUJUI-UNIK-12345', $marker['deskripsi']);
        $this->assertStringContainsString('foto-laporan/', $marker['foto']);

        // Pencarian menemukan lewat judul dan deskripsi.
        $this->get('/permasalahan?q='.urlencode('JUDUL-DISETUJUI-12345'))
            ->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345');
        $this->get('/permasalahan?q='.urlencode('DESKRIPSI-DISETUJUI-UNIK-12345'))
            ->assertOk()
            ->assertSee('JUDUL-DISETUJUI-12345');

        // Dukungan kini dibuka.
        $this->post('/permasalahan/'.$disetujui->public_id.'/dukung')
            ->assertSessionHas('support_success');
        $this->assertDatabaseCount('report_supports', 1);
    }

    public function test_teks_pengganti_hanya_tampil_sekali_per_kartu_dan_halaman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Teks pengganti "Menunggu verifikasi." boleh tampil
        // MAKSIMAL 1x per kartu/halaman (2026-12-07, permintaan user:
        // "pasang 1 aja jangan 2") — judul sudah memakai teks itu,
        // jadi baris deskripsi / seksi Deskripsi tidak dirender lagi.
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345', 'JUDUL-BARU-TERSEMBUNYI-12345');

        // Kartu di daftar publik: tidak ada lagi <small class="desc">
        // berisi teks pengganti; judul tetap teks pengganti.
        $this->get('/permasalahan')->assertOk()
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('<small class="desc">'.Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI.'</small>', false);

        // Detail publik: <h1> sudah teks pengganti; seksi
        // "Deskripsi Laporan" tidak dirender.
        $this->get('/permasalahan/'.$baru->public_id)->assertOk()
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('Deskripsi Laporan', false);

        // Lacak publik: <h2> sudah teks pengganti; paragraf
        // pengganti tidak dirender lagi.
        $this->get('/lacak/'.$baru->tracking_code)->assertOk()
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee('<p>'.Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI.'</p>', false);

        // Kontrol: laporan yang SUDAH disetujui tetap tampil lengkap —
        // seksi Deskripsi Laporan + deskripsi asli ada.
        $disetujui = $this->buatLaporan(Report::STATUS_TERUSKAN, 'DESKRIPSI-DISETUJUI-UNIK-12345', 'JUDUL-DISETUJUI-12345');
        $this->get('/permasalahan/'.$disetujui->public_id)->assertOk()
            ->assertSee('Deskripsi Laporan', false)
            ->assertSee('DESKRIPSI-DISETUJUI-UNIK-12345');
    }

    public function test_riwayat_pemilik_terverifikasi_tetap_melihat_konten_sendiri(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $baru = $this->buatLaporan(Report::STATUS_BARU, 'DESKRIPSI-BARU-UNIK-12345');

        $this->withSession([
            'riwayat_verified:'.$baru->tracking_code => true,
            'riwayat_verified_at:'.$baru->tracking_code => now()->timestamp,
        ])->get('/riwayat/'.$baru->tracking_code)
            ->assertOk()
            ->assertSee('DESKRIPSI-BARU-UNIK-12345')
            ->assertSee('foto-laporan/')
            ->assertDontSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
    }

    public function test_daftar_dan_peta_tidak_menampilkan_laporan_ditolak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $ditolak = $this->buatLaporan(Report::STATUS_TOLAK, 'DESKRIPSI-DITOLAK-UNIK-12345');

        $this->get('/permasalahan')->assertOk()->assertDontSee('DESKRIPSI-DITOLAK-UNIK-12345');

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $this->assertFalse($markers->contains(fn ($m) => ($m['public_id'] ?? null) === $ditolak->public_id));
    }
}
