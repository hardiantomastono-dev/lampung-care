<?php

namespace Tests\Feature;

use App\Models\Report;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * ZIP #102 — BERANDA: peta proporsional + aturan sembunyi foto.
 *
 * Laporan user 9 Des 09:36: (1) peta beranda FULL selebar layar
 * dan terlalu besar (efek ZIP #98: .mp aspect-ratio 1275/948 di
 * lebar kontainer 1240px = tinggi ~920px); (2) screenshot kartu
 * "Baru Masuk"/"Menunggu Verifikasi" DATA DEMO menampilkan foto
 * + judul asli di beranda publik.
 *
 * Penyelidikan foto: di kode, kartu publik (partials/report-card)
 * menyembunyikan foto + judul laporan belum disetujui lewat
 * Report::kontenPublikDisembunyikan() tanpa pengecualian demo,
 * dan label dinasnya "Ditentukan sesudah verifikasi" (ZIP #97).
 * Screenshot user justru menampilkan label lama "Menunggu
 * penentuan admin" — tanda view lama (cache Blade) di laptop,
 * pola yang sama seperti temuan ZIP #100/#101. Tes ini mengunci
 * perilaku benar khusus untuk data DEMO baru_masuk/diperiksa_ai
 * (persis screenshot) supaya tidak ada pengecualian diam-diam,
 * dan install ZIP #102 wajib optimize:clear.
 */
class BerandaZip102Test extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        // Disk 'foto' sudah di-fake TestCase (H20-r06).
    }

    private function laporanDemoBerfoto(string $status, string $judul): Report
    {
        $path = 'reports/foto-zip102-'.uniqid().'.jpg';
        Storage::disk('foto')->put($path, 'isi-foto-zip102');

        return $this->createReport([
            'status' => $status,
            'photo_path' => $path,
            'title' => $judul,
            'is_demo' => true,
        ]);
    }

    public function test_laporan_terbaru_hanya_yang_fotonya_tampil_belum_disetujui_tidak_masuk(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Urutan take(3): terbaru dulu — diteruskan dibuat pertama.
        $diteruskan = $this->laporanDemoBerfoto(Report::STATUS_TERUSKAN, 'Demo diteruskan berfoto zip102');
        $baru = $this->laporanDemoBerfoto(Report::STATUS_BARU, 'Demo baru masuk rahasia zip102');
        $ai = $this->laporanDemoBerfoto(Report::STATUS_AI, 'Demo diperiksa rahasia zip102');
        $menunggu = $this->laporanDemoBerfoto(Report::STATUS_ADMIN, 'Demo menunggu admin rahasia zip102');
        // Selesai tapi file foto tidak ada: fotonya tidak tampil,
        // jadi tidak masuk seksi juga (jangan isi placeholder).
        $selesaiTanpaFile = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/file-hilang-zip102.jpg',
            'title' => 'Demo selesai tanpa file zip102',
            'is_demo' => true,
        ]);

        $html = $this->get('/')->assertOk()->getContent();

        // Kartu diteruskan: foto tampil + route melayani publik.
        $this->assertStringContainsString('<img src="/foto-laporan/'.$diteruskan->public_id.'"', $html);
        $this->get('/foto-laporan/'.$diteruskan->public_id)->assertOk();

        // Kartu demo belum disetujui (baru_masuk + diperiksa_ai,
        // persis screenshot user): TIDAK ada URL foto, TIDAK ada
        // judul asli, route foto 404 untuk publik. Demo bukan
        // pengecualian aturan sembunyi.
        foreach ([$baru, $ai, $menunggu] as $tersembunyi) {
            $this->assertStringNotContainsString('/foto-laporan/'.$tersembunyi->public_id, $html);
            $this->assertStringNotContainsString($tersembunyi->title, $html);
            $this->get('/foto-laporan/'.$tersembunyi->public_id)->assertNotFound();
        }

        // Keputusan user 9 Des 09:41: seksi Laporan Terbaru hanya
        // berisi kartu ber-img foto — tidak ada placeholder inisial,
        // tidak ada kartu belum disetujui, tidak ada selesai tanpa
        // file. Kurang dari 3 tampil apa adanya (di sini 1 kartu).
        $awalRep = strpos($html, '<section class="rep">');
        $seksiRep = substr($html, $awalRep, strpos($html, '</section>', $awalRep) - $awalRep);
        $this->assertStringContainsString('<img src="/foto-laporan/'.$diteruskan->public_id.'"', $seksiRep);
        $this->assertStringNotContainsString('class="ph np">', $seksiRep);
        $this->assertStringNotContainsString($selesaiTanpaFile->title, $seksiRep);
        $this->assertSame(1, substr_count($seksiRep, '<article class="card"'));
        $this->assertStringContainsString('DATA DEMO', $seksiRep);
    }

    public function test_css_dua_kolom_peta_kiri_laporan_kanan_kartu_3_saf(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $css = file_get_contents(public_path('css/public.css'));

        // Aturan lama penyebab peta raksasa masih ada di bundle…
        $posLama = strpos($css, '.mp{height:auto;aspect-ratio:1275/948}');
        $this->assertNotFalse($posLama);

        // …dan blok ZIP #102 sesudahnya menang cascade: dua kolom
        // dalam kontainer 1240px (peta kiri 360px, Laporan Terbaru
        // kanan), tinggi strip satelit dibatasi 520px, citra tidak
        // terpotong (100% 100% supaya pin persen tetap sejajar).
        $posBaru = strrpos($css, '.mp{height:520px;max-height:520px;aspect-ratio:auto}');
        $this->assertNotFalse($posBaru);
        $this->assertGreaterThan($posLama, $posBaru);
        $this->assertStringContainsString('.main{width:min(1240px,calc(100% - 48px));margin-inline:auto;display:grid;grid-template-columns:minmax(0,360px) minmax(0,1fr);gap:24px;align-items:start}', $css);
        $this->assertStringContainsString('.map{max-width:360px;margin-inline:0}', $css);
        $this->assertStringContainsString('.mp .stage{background-size:100% 100%}', $css);

        // Laporan Terbaru di kolom kanan: 3 kartu satu saf desktop.
        // DOM: seksi peta sebelum seksi Laporan Terbaru (kiri→kanan).
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertGreaterThan(strpos($html, 'id="peta"'), strpos($html, '<section class="rep">'));
        $this->assertStringContainsString('.rg{grid-template-columns:repeat(3,minmax(0,1fr))}', $css);
    }
}
