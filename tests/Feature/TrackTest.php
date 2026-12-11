<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class TrackTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
    }

    public function test_halaman_lacak_tampil_200(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Perbaikan publik (2026-12-05): judul/label/tombol disamakan
        // dengan preview (v-lacak).
        $this->get('/lacak')->assertOk()->assertSee('Lacak Laporan')->assertSee('Kode laporan')->assertSee('Lacak Laporan');
    }

    public function test_lacak_via_post_tanpa_js_redirect_ke_show(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H12-r18: fallback tanpa JavaScript memakai POST (bukan GET
        // ?kode=... — kode lacak tidak boleh masuk query string).
        $report = $this->createReport();

        $this->post('/lacak', ['kode' => $report->tracking_code])
            ->assertRedirect('/lacak/'.$report->tracking_code);
    }

    public function test_lacak_via_post_kode_tidak_valid_kembali_ke_form(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H12-r18: POST dengan format kode tidak valid kembali ke
        // form dengan pesan (bukan 404 / bukan redirect buta).
        $this->post('/lacak', ['kode' => 'SALAH'])
            ->assertRedirect('/lacak')
            ->assertSessionHas('error');
    }

    public function test_lacak_via_query_tidak_lagi_redirect(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H12-r18: GET /lacak?kode=... TIDAK lagi memproses kode
        // (jalur query string ditutup) — hanya menampilkan form.
        $report = $this->createReport();

        $this->get('/lacak?kode='.$report->tracking_code)
            ->assertOk()
            ->assertSee('Lacak Laporan');
    }

    public function test_lacak_kode_benar_tampil_status_dan_riwayat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        // Laporan baru_masuk: status + riwayat tampil, tapi foto +
        // deskripsi DISEMBUNYIKAN dari halaman lacak publik
        // (opsi 1, 2026-12-07) — diganti teks penunggu verifikasi.
        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertSee($report->tracking_code)
            // H10-10(a): judul laporan baru_masuk ikut disembunyikan
            // di lacak — yang tampil teks pengganti, bukan judulnya.
            ->assertDontSee($report->title)
            ->assertSee('Baru Masuk')
            ->assertSee('Laporan diterima')
            ->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI)
            ->assertDontSee($report->description)
            ->assertDontSee('reports/contoh.jpg')
            ->assertSee($this->district->name)
            ->assertSee($this->village->name);
    }

    public function test_lacak_kode_format_benar_tapi_tidak_ada_kembali_ke_form_dengan_pesan(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Kode berformat valid tapi tidak ada: kembali ke form lacak
        // dengan pesan (bukan 404 polos). Pesan tampil di form dan
        // kode yang diketik tetap terisi (No.11 + No.14 hunt putaran 8:
        // redirect eksplisit ke track.index + withInput).
        $this->from('/lacak')->get('/lacak/LC-ZZZZZZZZ')
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Kode lacak tidak ditemukan. Periksa kembali kode Anda.');
        // GET susulan ke form: pesan tampil + kode yang diketik
        // tetap terisi (flash error + old input dari redirect).
        $this->get('/lacak')
            ->assertOk()
            ->assertSee('Kode lacak tidak ditemukan. Periksa kembali kode Anda.')
            ->assertSee('value="LC-ZZZZZZZZ"', false);
    }

    #[DataProvider('kodeFormatSalah')]
    public function test_lacak_kode_format_salah_kembali_ke_form_dengan_pesan(string $kode): void
    {
        $this->masukSebagaiWarga(); // ZIP #104
        // Format salah via URL langsung: redirect ramah ke form lacak
        // dengan pesan (bukan 404 polos) — No.19 hunt putaran 8.
        // Perilaku lama (404) sengaja diubah sesuai perbaikan ini.
        $this->get('/lacak/'.$kode)
            ->assertRedirect('/lacak')
            ->assertSessionHas('error', 'Format kode lacak tidak valid. Kode lacak berbentuk LC- diikuti 8 huruf atau angka, contoh: LC-AB12CD34.');
    }

    public static function kodeFormatSalah(): array
    {
        return [
            'terlalu pendek' => ['LC-123'],
            // Huruf kecil TIDAK di sini: TrackController menormalisasi
            // kode ke huruf besar dulu, jadi 'lc-...' adalah kode
            // berformat valid (dialihkan ke form bila tidak ada).
            'karakter ilegal' => ['LC-ABCD123!'],
            'tanpa prefix' => ['ABCD1234'],
            'hanya angka' => ['12345678901'],
            'prefix salah' => ['LX-ABCD1234'],
        ];
    }

    public function test_halaman_lacak_tidak_menampilkan_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport([
            'reporter_name' => 'Nama Rahasia Pelapor',
            'reporter_wa' => '081299988877',
            'address_detail' => 'Alamat Rahasia RT 09',
        ]);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('Nama Rahasia Pelapor')
            ->assertDontSee('081299988877')
            ->assertDontSee('Alamat Rahasia RT 09');
    }

    public function test_halaman_indeks_lacak_tidak_menampilkan_data_pelapor(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->createReport([
            'reporter_name' => 'Nama Rahasia Pelapor',
            'reporter_wa' => '081299988877',
        ]);

        $this->get('/lacak')
            ->assertOk()
            ->assertDontSee('Nama Rahasia Pelapor')
            ->assertDontSee('081299988877');
    }
}
