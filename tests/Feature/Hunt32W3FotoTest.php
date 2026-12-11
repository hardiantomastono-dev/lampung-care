<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\PhotoStorage;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt 32 wilayah 3 — FOTO + PUBLIC_ID: A-r01/B32-r12 gerbang
 * prefix path foto + satu definisi public_id kosong, B32-r10
 * foto cerita disk privat gangguan vs salinan publik + log
 * dedup, C-r03 foto laporan tiga keadaan, C-r05 affordance
 * tautan public_id kosong. */
class Hunt32W3FotoTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, InstitutionSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
        Storage::fake('foto');
        // Ratelimit log gangguan storage (5 menit) tidak boleh
        // membuat hitungan log tes ini bergantung jalan sebelumnya.
        foreach (['foto', 'public'] as $disk) {
            Cache::forget('foto-storage-gangguan-log:'.$disk.':RuntimeException');
        }
    }

    private function buatCerita(?string $photoPath, bool $terbit = false): Story
    {
        $cerita = new Story([
            'title' => 'Cerita warga hunt32w3',
            'body' => str_repeat('isi cerita warga ', 10),
            'published_at' => $terbit ? now()->subDay() : null,
        ]);
        $cerita->photo_path = $photoPath;
        $cerita->save();

        return $cerita;
    }

    private function loginStaf(): User
    {
        $staf = new User([
            'name' => 'Staf Hunt32W3 Foto',
            'email' => 'hunt32w3foto-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = User::PERAN_ADMIN;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    private function diskGangguan(): FilesystemAdapter
    {
        $rusak = Mockery::mock(FilesystemAdapter::class)->shouldIgnoreMissing();
        $rusak->shouldReceive('exists')->andThrow(new \RuntimeException('storage gangguan'));

        return $rusak;
    }

    // A-r01/B32-r12: route foto + keadaan + fotoUrl hanya
    // menjangkau folder jenisnya — avatar staf, foto jenis lain,
    // dan penanda/cap migrasi (termasuk varian tak rapi yang
    // ternormalisasi) tidak tersaji; foto sah tetap tersaji.
    public function test_a_r01_route_foto_dan_keadaan_gerbang_prefix(): void
    {
        Storage::disk('foto')->put('avatars/staf.jpg', 'foto-staf');
        Storage::disk('foto')->put('reports/belum-disetujui.jpg', 'foto-laporan');
        Storage::disk('foto')->put(PhotoStorage::PENANDA_MIGRASI_PRIVAT, 'penanda');
        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, 'cap');
        Storage::disk('foto')->put('reports/sah.jpg', 'foto-sah');
        Storage::disk('foto')->put('stories/sah.jpg', 'cerita-sah');

        $this->masukSebagaiWarga();

        foreach ([' avatars//staf.jpg ', 'avatars\\staf.jpg',
            PhotoStorage::PENANDA_MIGRASI_PRIVAT,
            ' '.PhotoStorage::CAP_PERCOBAAN_MIGRASI.' ',
            'stories/sah.jpg'] as $pathAnomali) {
            $report = $this->createReport([
                'status' => Report::STATUS_TERUSKAN,
                'photo_path' => $pathAnomali,
            ]);
            $this->assertSame('hilang', $report->keadaanFoto(), $pathAnomali);
            $this->assertFalse($report->hasRealPhoto(), $pathAnomali);
            $this->assertNull($report->fotoUrl(), $pathAnomali);
            $this->get('/foto-laporan/'.$report->public_id)->assertNotFound();
        }

        foreach (['reports\\belum-disetujui.jpg', 'avatars/staf.jpg',
            PhotoStorage::PENANDA_MIGRASI_PRIVAT] as $pathAnomali) {
            $cerita = $this->buatCerita($pathAnomali, terbit: true);
            $this->assertSame('hilang', $cerita->keadaanFoto(), $pathAnomali);
            $this->assertNull($cerita->fotoUrl(), $pathAnomali);
            $this->get('/foto-cerita/'.$cerita->id)->assertNotFound();
        }

        // Kontrol sah + helper adaFotoLaporan ikut bergerbang.
        $sah = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/sah.jpg',
        ]);
        $this->assertSame('ada', $sah->keadaanFoto());
        $this->get('/foto-laporan/'.$sah->public_id)->assertOk();

        $ceritaSah = $this->buatCerita('stories/sah.jpg', terbit: true);
        $this->assertSame('ada', $ceritaSah->keadaanFoto());
        $this->get('/foto-cerita/'.$ceritaSah->id)->assertOk();

        $storage = app(PhotoStorage::class);
        $this->assertTrue($storage->adaFotoLaporan('reports/sah.jpg'));
        $this->assertFalse($storage->adaFotoLaporan('avatars/staf.jpg'));
        $this->assertFalse($storage->adaFotoLaporan('reports/../avatars/staf.jpg'));
    }

    // A-r01: hapus() hanya folder foto sah (reports|stories|
    // avatars) — penanda/cap migrasi, file luar folder, dan
    // traversal tidak terhapus; avatar staf yang sah tetap bisa.
    public function test_a_r01_hapus_hanya_folder_foto_sah(): void
    {
        foreach (['avatars/staf.jpg', 'reports/a.jpg', 'stories/b.jpg',
            'luar/file.jpg', PhotoStorage::PENANDA_MIGRASI_PRIVAT,
            PhotoStorage::CAP_PERCOBAAN_MIGRASI] as $path) {
            Storage::disk('foto')->put($path, 'isi');
            Storage::disk('public')->put($path, 'isi');
        }

        $storage = app(PhotoStorage::class);
        $storage->hapus(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        $storage->hapus(' '.PhotoStorage::CAP_PERCOBAAN_MIGRASI.' ');
        $storage->hapus('luar/file.jpg');
        $storage->hapus('reports/../avatars/staf.jpg');
        $storage->hapus('..\\'.PhotoStorage::PENANDA_MIGRASI_PRIVAT);

        foreach ([PhotoStorage::PENANDA_MIGRASI_PRIVAT,
            PhotoStorage::CAP_PERCOBAAN_MIGRASI, 'luar/file.jpg',
            'avatars/staf.jpg'] as $path) {
            Storage::disk('foto')->assertExists($path);
            Storage::disk('public')->assertExists($path);
        }

        $storage->hapus('avatars\\staf.jpg');
        $storage->hapus(' reports//a.jpg ');
        $storage->hapus('stories/b.jpg');
        foreach (['avatars/staf.jpg', 'reports/a.jpg', 'stories/b.jpg'] as $path) {
            Storage::disk('foto')->assertMissing($path);
            Storage::disk('public')->assertMissing($path);
        }
    }

    // B32-r12: satu definisi public_id kosong — '0' terisi
    // (marker + kartu bertautan), ' ' kosong (tanpa tautan).
    public function test_b32_r12_public_id_satu_definisi_marker_dan_kartu(): void
    {
        foreach ([['0', true], [' ', false], ['', false], [null, false], [' x ', true]] as [$nilai, $terisi]) {
            $probe = new Report;
            $probe->forceFill(['public_id' => $nilai]);
            $this->assertSame($terisi, $probe->publicIdTerisi(), var_export($nilai, true));
        }

        $nol = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan kode nol hunt32w3',
        ]);
        $nol->forceFill(['public_id' => '0'])->save();
        $spasi = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan kode spasi hunt32w3',
        ]);
        $spasi->forceFill(['public_id' => ' '])->save();

        $this->masukSebagaiWarga();

        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $markerNol = $markers->firstWhere('judul', 'Laporan kode nol hunt32w3');
        $this->assertNotNull($markerNol);
        $this->assertStringEndsWith('/permasalahan/0', (string) $markerNol['detail_url']);
        $markerSpasi = $markers->firstWhere('judul', 'Laporan kode spasi hunt32w3');
        $this->assertNotNull($markerSpasi);
        $this->assertNull($markerSpasi['detail_url']);

        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Lihat detail laporan Laporan kode nol hunt32w3')
            ->assertDontSee('Lihat detail laporan Laporan kode spasi hunt32w3')
            ->assertDontSee('>Laporan kode spasi hunt32w3</a>', false);
    }

    // B32-r12 + C-r05: "Juga Banyak Didukung" — '0' bertautan,
    // ' ' judul teks biasa ber-kelas mini-title (bukan span
    // metadata kecil-abu).
    public function test_b32_r12_c_r05_juga_banyak_didukung(): void
    {
        $utama = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Detail utama hunt32w3 didukung',
        ]);
        $nol = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Lain kode nol hunt32w3',
        ]);
        $nol->forceFill(['public_id' => '0'])->save();
        $spasi = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Lain kode spasi hunt32w3',
        ]);
        $spasi->forceFill(['public_id' => ' '])->save();

        $this->masukSebagaiWarga();

        $this->get('/permasalahan/'.$utama->public_id)
            ->assertOk()
            ->assertSee('Juga Banyak Didukung')
            ->assertSee('>Lain kode nol hunt32w3</a>', false)
            ->assertSee('<span class="mini-title">Lain kode spasi hunt32w3</span>', false)
            ->assertDontSee('>Lain kode spasi hunt32w3</a>', false);
    }

    // B32-r10: gangguan disk privat tidak menyembunyikan salinan
    // publik cerita yang masih terbaca (keadaan 'ada', img tampil,
    // route menyajikan); cerita tanpa salinan terbukti =
    // 'tidak_diketahui'; log gangguan sekali, bukan per cerita.
    public function test_b32_r10_cerita_salinan_publik_dan_log_dedup(): void
    {
        $salinan = $this->buatCerita('stories/salinan.jpg', terbit: true);
        Storage::disk('public')->put('stories/salinan.jpg', 'isi-salinan');
        $tanpaSalinan = $this->buatCerita('stories/tanpa-salinan.jpg', terbit: true);
        $lain = $this->buatCerita('stories/lain.jpg', terbit: true);

        $pesanLog = [];
        Log::listen(function ($kejadian) use (&$pesanLog) {
            $pesanLog[] = $kejadian->message;
        });

        Storage::set('foto', $this->diskGangguan());

        $this->assertSame('ada', $salinan->keadaanFoto());
        $this->assertSame('tidak_diketahui', $tanpaSalinan->keadaanFoto());
        $this->assertSame('tidak_diketahui', $lain->keadaanFoto());
        $this->assertSame('tidak_diketahui', $tanpaSalinan->keadaanFoto());

        $this->masukSebagaiWarga();
        $this->get(route('stories.show', $salinan))
            ->assertOk()
            ->assertSee('/foto-cerita/'.$salinan->id, false);
        $this->get('/foto-cerita/'.$salinan->id)->assertOk();
        $this->get(route('stories.index'))->assertOk();

        $logGangguan = count(array_filter(
            $pesanLog,
            fn ($p) => str_contains($p, 'storage tidak terbaca saat memeriksa foto')
        ));
        $this->assertSame(1, $logGangguan, 'log gangguan di-ratelimit, bukan per cerita per render');
    }

    // C-r03: foto laporan tiga keadaan di permukaan publik +
    // admin — gangguan storage: tanpa img rusak ber-alt, tanpa
    // klaim "berkasnya ada"/✓ "Foto ada", catatan gangguan jujur;
    // yang terbukti ada (salinan publik) tetap tampil.
    public function test_c_r03_laporan_tiga_keadaan_permukaan(): void
    {
        $ada = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan foto ada hunt32w3',
            'photo_path' => 'reports/ada32.jpg',
        ]);
        Storage::disk('public')->put('reports/ada32.jpg', 'isi-ada');
        $tidak = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan foto tidak diketahui hunt32w3',
            'photo_path' => 'reports/tidak32.jpg',
        ]);
        Storage::disk('foto')->put('reports/tidak32.jpg', 'isi-tidak');
        $hilang = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan foto hilang hunt32w3',
            'photo_path' => 'reports/hilang32.jpg',
        ]);

        $this->assertSame('ada', $ada->keadaanFoto());
        $this->assertSame('hilang', $hilang->keadaanFoto());

        Storage::set('foto', $this->diskGangguan());

        $this->assertSame('ada', $ada->keadaanFoto(), 'salinan publik terbukti ada');
        $this->assertSame('tidak_diketahui', $tidak->keadaanFoto());
        $this->assertTrue($tidak->hasRealPhoto(), 'boolean lama tetap fail-open non-render');

        $this->masukSebagaiWarga();

        // Detail publik.
        $this->get('/permasalahan/'.$tidak->public_id)
            ->assertOk()
            ->assertSee('tidak dapat ditampilkan karena penyimpanan')
            ->assertDontSee('<figcaption>Foto kondisi lapangan', false)
            ->assertDontSee('alt="Foto kondisi lapangan:', false);
        $this->get('/permasalahan/'.$ada->public_id)
            ->assertOk()
            ->assertSee('alt="Foto kondisi lapangan: Laporan foto ada hunt32w3"', false);

        // Kartu daftar: tanpa img rusak ber-alt untuk yang tidak
        // diketahui, img tetap untuk yang terbukti ada.
        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('alt="Foto laporan Laporan foto tidak diketahui hunt32w3"', false)
            ->assertSee('alt="Foto laporan Laporan foto ada hunt32w3"', false);

        // Marker peta: foto null saat tidak diketahui.
        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));
        $this->assertNull($markers->firstWhere('judul', 'Laporan foto tidak diketahui hunt32w3')['foto']);
        $this->assertNotNull($markers->firstWhere('judul', 'Laporan foto ada hunt32w3')['foto']);

        // Partial lacak: catatan jujur, bukan img rusak.
        $htmlLacak = view('partials.track-detail', [
            'report' => $tidak,
            'histories' => collect(),
            'statusLabels' => Report::publicStatusLabels(),
            'stages' => $tidak->displayStages(),
        ])->render();
        $this->assertStringContainsString('tidak dapat ditampilkan karena penyimpanan', $htmlLacak);
        $this->assertStringNotContainsString('class="track-photo"', $htmlLacak);

        // Admin show + edit: tanpa klaim berkas ada / ✓ Foto ada.
        $this->loginStaf();
        $this->get('/admin/laporan/'.$tidak->id)
            ->assertOk()
            ->assertSee('tidak dapat dipastikan karena penyimpanan')
            ->assertSee('Foto tidak dapat dipastikan (gangguan penyimpanan)')
            ->assertDontSee('Foto terlampir dari pelapor')
            ->assertDontSee('berkasnya ada')
            ->assertDontSee('✓</span> Foto ada', false);
        $this->get('/admin/laporan/'.$tidak->id.'/ubah')
            ->assertOk()
            ->assertSee('tidak dapat dipastikan karena penyimpanan')
            ->assertDontSee('berkasnya ada')
            ->assertDontSee('alt="Foto laporan saat ini"', false);
    }

    // C-r05: panah "go" kartu peta hanya bila bertautan, dan
    // gaya mini-title ada di partial CSS + bundle (termasuk dark).
    public function test_c_r05_affordance_peta_dan_mini_title(): void
    {
        $js = file_get_contents(public_path('js/preview-map.js'));
        $this->assertStringContainsString("(detail ? '<span class=\"go\">", $js);
        $this->assertStringNotContainsString("'</div><span class=\"go\">", $js);

        foreach (['css/public/02-laravel.css', 'css/public.css'] as $berkas) {
            $css = file_get_contents(public_path($berkas));
            $this->assertStringContainsString('.mini-list .mini-title{font-size:13px;font-weight:600', $css, $berkas);
            $this->assertStringContainsString('html[data-theme="dark"] .mini-list .mini-title{color:#e9eee4}', $css, $berkas);
        }
    }
}
