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
 * ZIP #98 — BERANDA (perintah user 8 Des malam + laporan 9 Des):
 *
 * 1. "Laporan Terbaru" di bawah peta full width, kartu 3 kolom
 *    satu saf (CSS .main satu kolom + .rg repeat(3,...)).
 * 2. Space antara Cerita Warga (.sukses) dan banner Generasi
 *    Muda (.gen).
 * 3. Foto kartu: diteruskan/selesai berfoto tampil sebagai <img>
 *    (bukan background-image yang menyisakan kotak kosong polos
 *    bila gagal dimuat), placeholder berinisial bila file tidak
 *    ada, dan laporan belum disetujui TIDAK menampilkan foto
 *    (aturan sembunyi publik opsi 1 tidak dilanggar).
 *
 * Verifikasi render: HTML beranda hasil GET / + isi bundle
 * public.css yang benar-benar dimuat layout.
 */
class BerandaZip98Test extends TestCase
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

    private function laporanBerfoto(string $status, string $judul): Report
    {
        $path = 'reports/foto-zip98-'.uniqid().'.jpg';
        Storage::disk('foto')->put($path, 'isi-foto-zip98');

        return $this->createReport([
            'status' => $status,
            'photo_path' => $path,
            'title' => $judul,
        ]);
    }

    public function test_beranda_laporan_terbaru_di_bawah_peta_dan_foto_kartu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Urutan tampil: terbaru dulu — buat menunggu_admin paling
        // akhir supaya ketiga laporan masuk take(3) beranda.
        $diteruskan = $this->laporanBerfoto(Report::STATUS_TERUSKAN, 'Laporan diteruskan berfoto');
        // Selesai TANPA file foto (path menunjuk file yang tidak
        // ada): harus placeholder berinisial, bukan kotak kosong.
        $selesai = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/file-sudah-tidak-ada.jpg',
            'title' => 'Laporan selesai tanpa file foto',
        ]);
        $menunggu = $this->laporanBerfoto(Report::STATUS_ADMIN, 'Laporan menunggu admin berfoto');

        $html = $this->get('/')->assertOk()->getContent();

        // (b) Seksi Laporan Terbaru SESUDAH seksi peta di DOM —
        // di bawah peta/legenda, bukan kolom kanan peta.
        $posPeta = strpos($html, 'id="peta"');
        $posRep = strpos($html, '<section class="rep">');
        $this->assertNotFalse($posPeta);
        $this->assertNotFalse($posRep);
        $this->assertGreaterThan($posPeta, $posRep);
        $this->assertStringContainsString('Laporan Terverifikasi Terbaru', $html);
        $this->assertStringContainsString('id="repSearch"', $html);
        $this->assertStringContainsString('<div class="rg">', $html);

        // Foto diteruskan: <img> ke route bergerbang + inisial di
        // belakangnya (placeholder terlihat bila gambar gagal).
        $this->assertStringContainsString(
            '<img src="'.'/foto-laporan/'.$diteruskan->public_id.'"',
            $html
        );
        $this->assertStringContainsString('ph np ph-foto', $html);
        // Dan URL fotonya benar-benar melayani gambar ke publik.
        $this->get('/foto-laporan/'.$diteruskan->public_id)->assertOk();

        // Selesai tanpa file: TIDAK ada <img> foto untuknya,
        // placeholder inisial kategori tampil.
        $this->assertStringNotContainsString(
            '/foto-laporan/'.$selesai->public_id,
            $html
        );

        // Belum disetujui: foto TIDAK tampil sama sekali di
        // beranda (aturan sembunyi publik), route-nya 404 publik.
        $this->assertStringNotContainsString(
            '/foto-laporan/'.$menunggu->public_id,
            $html
        );
        $this->get('/foto-laporan/'.$menunggu->public_id)->assertNotFound();

        // ZIP #102 (keputusan user 9 Des 09:41) menggantikan
        // perilaku placeholder di seksi ini: Laporan Terbaru hanya
        // menampilkan laporan yang fotonya benar-benar tampil,
        // jadi selesai-tanpa-file dan menunggu tidak masuk seksi
        // dan tidak ada placeholder inisial di sana.
        $awalRep = strpos($html, '<section class="rep">');
        $seksiRep = substr($html, $awalRep, strpos($html, '</section>', $awalRep) - $awalRep);
        $this->assertStringNotContainsString('class="ph np">', $seksiRep);
        $this->assertSame(1, substr_count($seksiRep, '<article class="card"'));
    }

    public function test_css_beranda_tiga_kolom_satu_saf_dan_space_cerita_warga(): void
    {
        $css = file_get_contents(public_path('css/public.css'));

        // (a) Desktop: .main satu kolom (peta full width, Laporan
        // Terbaru di bawahnya) + .rg 3 kolom satu saf. Blok ZIP
        // #98 harus SESUDAH aturan lama 42fr/58fr + 2 kolom supaya
        // menang cascade.
        $posLama = strpos($css, '.main{grid-template-columns:minmax(0,42fr) minmax(0,58fr)');
        $posBaru = strrpos($css, '.main{grid-template-columns:minmax(0,1fr);gap:28px}');
        $this->assertNotFalse($posLama);
        $this->assertNotFalse($posBaru);
        $this->assertGreaterThan($posLama, $posBaru);
        $this->assertStringContainsString('.rg{grid-template-columns:repeat(3,minmax(0,1fr))}', $css);

        // (c) Space Cerita Warga → banner Generasi Muda.
        $this->assertStringContainsString('.sukses{padding-bottom:40px}', $css);
        $this->assertStringContainsString('.gen{margin-top:48px}', $css);

        // Foto kartu menutupi placeholder inisial penuh.
        $this->assertStringContainsString('.ph-foto img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover', $css);
    }

    public function test_statistik_hanya_demo_berlabel_lalu_asli_tanpa_label(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Keadaan 1: HANYA laporan demo → statistik menghitung
        // demo + label DATA DEMO tampil di seksi statistik.
        $demo = $this->createReport(['status' => Report::STATUS_TERUSKAN]);
        $demo->forceFill(['is_demo' => true])->save();

        $response = $this->get('/')->assertOk();
        $response->assertViewHas('statsIsDemo', true);
        $this->assertSame(1, $response->viewData('stats')['total']['nilai']);
        $this->assertSame(1, $response->viewData('stats')['ditindaklanjuti']['nilai']);
        $this->assertStringContainsString(
            '<span class="badge-demo stats-demo">DATA DEMO</span>',
            $response->getContent()
        );

        // ZIP #130: ada laporan asli pun demo tetap tampil berlabel.
        $this->createReport(['status' => Report::STATUS_ADMIN]);
        $this->createReport(['status' => Report::STATUS_SELESAI]);

        $response = $this->get('/')->assertOk();
        $response->assertViewHas('statsIsDemo', true);
        $this->assertSame(1, $response->viewData('stats')['total']['nilai']);
        $this->assertSame(1, $response->viewData('stats')['ditindaklanjuti']['nilai']);
        $this->assertStringContainsString('stats-demo', $response->getContent());
    }

    public function test_foto_lama_di_disk_public_tetap_tampil_lewat_route(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Laporan lama (sebelum ZIP #97): file foto masih di disk
        // public, belum termigrasi ke privat. Kartu beranda harus
        // menampilkan <img> URL RELATIF (same-origin, tidak
        // diblokir CSP bila APP_URL beda host) dan route harus
        // melayaninya — symlink public/storage tidak lagi
        // menentukan tampil/tidaknya foto laporan.
        Storage::disk('public')->put('reports/foto-lama-zip98.jpg', 'isi-foto-lama');
        $lama = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/foto-lama-zip98.jpg',
            'title' => 'Laporan lama foto di disk public',
        ]);

        $this->assertSame('/foto-laporan/'.$lama->public_id, $lama->fotoUrl());

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString(
            '<img src="/foto-laporan/'.$lama->public_id.'"',
            $html
        );
        $responsFoto = $this->get('/foto-laporan/'.$lama->public_id)->assertOk();
        $this->assertSame(
            'isi-foto-lama',
            file_get_contents($responsFoto->baseResponse->getFile()->getPathname())
        );
    }
}
