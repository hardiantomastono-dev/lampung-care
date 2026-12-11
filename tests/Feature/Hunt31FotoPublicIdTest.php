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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 31 — area FOTO + PUBLIC_ID + CERITA: SEDANG1 throttle
 * migrasi foto tak-aman, SEDANG2/C-S1 public_id kosong di peta +
 * "Juga Banyak Didukung" + kartu, C-r08 tombol bagikan WA, A-r01/B-r05
 * sentinel placeholder kanonis + sweeper metadata exit, B-r09 satu
 * normalisasi path, C-r06 keadaan ketiga foto cerita. */
class Hunt31FotoPublicIdTest extends TestCase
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
    }

    private function buatCerita(?string $photoPath, bool $terbit = false): Story
    {
        $cerita = new Story([
            'title' => 'Cerita warga hunt31',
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
            'name' => 'Staf Hunt31 Foto',
            'email' => 'hunt31foto-'.uniqid().'@contoh.id',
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

    // SEDANG1: satu path tak-aman tidak lagi memicu pindai penuh +
    // log di setiap request — percobaan gagal meninggalkan cap,
    // panggilan berikutnya dalam TTL dilewati diam-diam, sesudah TTL
    // dicoba lagi. Penanda v2 tetap tertahan dan perintah manual
    // tetap melaporkan kegagalan (tidak kena throttle). Log path
    // tak-aman yang sama didedup dalam satu jalan.
    public function test_s1_path_tak_aman_dithrottle_cap_dan_log_dedup(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'foto/lama.jpg']);
        $this->buatCerita('foto/lama.jpg');

        $pesanLog = [];
        Log::listen(function ($kejadian) use (&$pesanLog) {
            $pesanLog[] = $kejadian->message;
        });
        $logTakAman = function () use (&$pesanLog) {
            return count(array_filter($pesanLog, fn ($p) => str_contains($p, 'tak-aman')));
        };

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();

        Storage::disk('foto')->assertMissing(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        Storage::disk('foto')->assertExists(PhotoStorage::CAP_PERCOBAAN_MIGRASI);
        $this->assertSame(1, $logTakAman(), 'path tak-aman sama dirujuk 2 baris = 1 baris log');

        // Dalam TTL: tidak memindai ulang (yatim baru tidak ikut
        // pindah) dan tidak menulis log yang sama lagi.
        Storage::disk('public')->put('reports/yatim-baru.jpg', 'isi');
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('public')->assertExists('reports/yatim-baru.jpg');
        Storage::disk('foto')->assertMissing('reports/yatim-baru.jpg');
        $this->assertSame(1, $logTakAman());

        // Perintah manual tidak kena cap: tetap memindai + gagal.
        $this->artisan('foto:pindah-privat')->assertExitCode(1);
        Storage::disk('foto')->assertExists('reports/yatim-baru.jpg');

        // Sesudah TTL cap lewat, migrasi otomatis mencoba lagi
        // (log tak-aman muncul lagi sekali) dan penanda tetap
        // tertahan selama path tak-aman belum ditangani manusia.
        $cap = json_decode(Storage::disk('foto')->get(PhotoStorage::CAP_PERCOBAAN_MIGRASI), true);
        $cap['ts'] = now()->timestamp - ((int) $cap['ttl']) - 1;
        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, json_encode($cap));
        $sebelum = $logTakAman();
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        $this->assertSame($sebelum + 1, $logTakAman());
        Storage::disk('foto')->assertMissing(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
    }

    // SEDANG1: TTL cap dihormati apa adanya — cap kelas sementara
    // (300 dtk) yang sudah lewat membiarkan migrasi jalan dan cap
    // dibersihkan sesudah sukses; cap 1 jam yang belum lewat
    // menahan pindai. Berkas hilang tetap bukan kegagalan (Hunt 30
    // B-S2 tidak rusak).
    public function test_s1_ttl_cap_dihormati_dan_berkas_hilang_tetap_lolos(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'reports/hilang.jpg']);
        Storage::disk('public')->put('reports/yatim.jpg', 'isi');
        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, json_encode([
            'ts' => now()->timestamp - 301, 'ttl' => 3600,
        ]));

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('public')->assertExists('reports/yatim.jpg');
        Storage::disk('foto')->assertMissing(PhotoStorage::PENANDA_MIGRASI_PRIVAT);

        Storage::disk('foto')->put(PhotoStorage::CAP_PERCOBAAN_MIGRASI, json_encode([
            'ts' => now()->timestamp - 301, 'ttl' => 300,
        ]));
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('foto')->assertExists('reports/yatim.jpg');
        Storage::disk('foto')->assertExists(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        Storage::disk('foto')->assertMissing(PhotoStorage::CAP_PERCOBAAN_MIGRASI);
    }

    // SEDANG1: kegagalan salin/hapus publik masuk kelas sementara
    // (bisa sembuh sendiri), terpisah dari kelas tak-aman.
    public function test_s1_gagal_hapus_publik_kelas_sementara(): void
    {
        $publik = Mockery::mock(FilesystemAdapter::class);
        $publik->shouldReceive('allFiles')->with('reports')->andReturn(['reports/gagal-hapus.jpg']);
        $publik->shouldReceive('allFiles')->with('stories')->andReturn([]);
        $publik->shouldReceive('exists')->with('reports/gagal-hapus.jpg')->andReturn(true);
        $publik->shouldReceive('delete')->with('reports/gagal-hapus.jpg')->andReturn(false);

        $privat = Mockery::mock(FilesystemAdapter::class);
        $privat->shouldReceive('exists')->with('reports/gagal-hapus.jpg')->andReturn(true);

        Storage::set('public', $publik);
        Storage::set('foto', $privat);

        $rincian = null;
        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat($rincian);

        $this->assertSame(['dipindah' => 0, 'gagal' => 1, 'hilang' => 0], $hasil);
        $this->assertSame(['gagal_tak_aman' => 0, 'gagal_sementara' => 1], $rincian);
    }

    // SEDANG2/C-S1: marker peta public_id kosong detail_url null,
    // respons tetap 200 dan marker lain sehat.
    public function test_s2_marker_peta_public_id_kosong_detail_url_null(): void
    {
        $tanpaId = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan tanpa kode publik hunt31',
        ]);
        $tanpaId->forceFill(['public_id' => null])->save();
        $normal = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Laporan normal hunt31 peta',
        ]);

        $this->masukSebagaiWarga();
        $markers = collect($this->getJson('/api/peta/markers')->assertOk()->json('markers'));

        $markerTanpaId = $markers->firstWhere('judul', 'Laporan tanpa kode publik hunt31');
        $this->assertNotNull($markerTanpaId, 'marker public_id kosong tetap tampil');
        $this->assertNull($markerTanpaId['detail_url']);

        $markerNormal = $markers->firstWhere('judul', 'Laporan normal hunt31 peta');
        $this->assertNotNull($markerNormal);
        $this->assertStringContainsString($normal->public_id, (string) $markerNormal['detail_url']);
    }

    // SEDANG2/C-S1 + C-r08: kartu public_id kosong tanpa tautan
    // detail (bukan tautan daftar berlabel detail) dan tanpa tombol
    // bagikan WA; begitu public_id ada keduanya tampil lagi.
    public function test_s2_kartu_public_id_kosong_tanpa_tautan_detail_dan_bagikan(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Kartu tanpa kode publik hunt31',
        ]);
        $report->forceFill(['public_id' => null])->save();

        $this->masukSebagaiWarga();

        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Kartu tanpa kode publik hunt31')
            ->assertDontSee('Lihat detail laporan Kartu tanpa kode publik hunt31')
            ->assertDontSee('>Kartu tanpa kode publik hunt31</a>', false)
            ->assertDontSee('Bagikan ke WhatsApp');

        $report->forceFill(['public_id' => 'Hunt31KodePublik1'])->save();
        $this->get('/permasalahan')
            ->assertOk()
            ->assertSee('Lihat detail laporan Kartu tanpa kode publik hunt31')
            ->assertSee('Bagikan ke WhatsApp');
    }

    // SEDANG2/C-S1: daftar "Juga Banyak Didukung" berisi laporan
    // public_id kosong tidak mematikan halaman detail — judulnya
    // teks tanpa tautan.
    public function test_s2_juga_banyak_didukung_public_id_kosong_teks_saja(): void
    {
        $utama = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Detail utama hunt31 didukung',
        ]);
        $lain = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'title' => 'Lain tanpa kode publik hunt31',
        ]);
        $lain->forceFill(['public_id' => null])->save();

        $this->masukSebagaiWarga();

        $this->get('/permasalahan/'.$utama->public_id)
            ->assertOk()
            ->assertSee('Juga Banyak Didukung')
            ->assertSee('Lain tanpa kode publik hunt31')
            ->assertDontSee('>Lain tanpa kode publik hunt31</a>', false);
    }

    // A-r01/B-r05: sentinel hanya path kanonis — placeholder.jpg di
    // subfolder dimigrasi + dibersihkan sweeper seperti file biasa,
    // sentinel kanonis tidak pernah dipindah/dihapus.
    public function test_r01_placeholder_subfolder_file_biasa(): void
    {
        $this->buatCerita('stories/sub/placeholder.jpg');
        foreach (['reports/placeholder.jpg', 'stories/placeholder.jpg',
            'reports/sub/placeholder.jpg', 'stories/sub/placeholder.jpg'] as $path) {
            Storage::disk('public')->put($path, 'isi-'.$path);
        }

        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat();

        $this->assertSame(0, $hasil['gagal']);
        foreach (['reports/sub/placeholder.jpg', 'stories/sub/placeholder.jpg'] as $path) {
            Storage::disk('foto')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
        }
        foreach (['reports/placeholder.jpg', 'stories/placeholder.jpg'] as $path) {
            Storage::disk('public')->assertExists($path);
            Storage::disk('foto')->assertMissing($path);
        }

        // Sweeper: yatim subfolder placeholder dibersihkan, sentinel
        // kanonis di disk privat dipertahankan.
        Storage::disk('foto')->put('reports/placeholder.jpg', 'sentinel');
        touch(Storage::disk('foto')->path('reports/placeholder.jpg'), now()->subHours(2)->timestamp);
        touch(Storage::disk('foto')->path('reports/sub/placeholder.jpg'), now()->subHours(2)->timestamp);

        $this->artisan('foto:bersihkan-yatim')->assertExitCode(0);
        Storage::disk('foto')->assertExists('reports/placeholder.jpg');
        Storage::disk('foto')->assertMissing('reports/sub/placeholder.jpg');
        // Yang masih dirujuk cerita tidak ikut terhapus.
        Storage::disk('foto')->assertExists('stories/sub/placeholder.jpg');
    }

    // B-r05: metadata gagal saja (tanpa gagal hapus) = exit non-nol
    // pada jalan sungguhan; --dry-run tetap sukses.
    public function test_r05_sweeper_metadata_gagal_exit_non_nol(): void
    {
        $foto = Mockery::mock(FilesystemAdapter::class);
        $foto->shouldReceive('allFiles')->with('reports')->andReturn(['reports/metadata-rusak.jpg']);
        $foto->shouldReceive('allFiles')->with('stories')->andReturn([]);
        $foto->shouldReceive('allFiles')->with('avatars')->andReturn([]);
        $foto->shouldReceive('lastModified')->with('reports/metadata-rusak.jpg')->andReturn(false);

        $publik = Mockery::mock(FilesystemAdapter::class);
        $publik->shouldReceive('allFiles')->andReturn([]);

        Storage::set('foto', $foto);
        Storage::set('public', $publik);

        $this->artisan('foto:bersihkan-yatim', ['--dry-run' => true])->assertExitCode(0);
        $this->artisan('foto:bersihkan-yatim')
            ->expectsOutputToContain('DILEWATI reports/metadata-rusak.jpg')
            ->assertExitCode(1);
    }

    // B-r09: satu normalisasi di hasRealPhoto/keadaanFoto + route
    // foto + hapus — path tercatat tak rapi yang berkas kanonisnya
    // ada benar-benar tampil dan terhapus; sentinel kanonis tetap
    // bukan foto asli walau berkasnya ada.
    public function test_r09_normalisasi_path_satu_definisi(): void
    {
        Storage::disk('foto')->put('reports/tak-rapi.jpg', 'isi-laporan');
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => ' reports//./tak-rapi.jpg ',
        ]);
        $this->assertTrue($report->hasRealPhoto());

        Storage::disk('foto')->put('stories/tak-rapi-cerita.jpg', 'isi-cerita');
        $cerita = $this->buatCerita('stories\\tak-rapi-cerita.jpg', terbit: true);
        $this->assertSame('ada', $cerita->keadaanFoto());
        $this->assertTrue($cerita->hasRealPhoto());

        $this->masukSebagaiWarga();
        $this->get('/foto-laporan/'.$report->public_id)->assertOk();
        $this->get('/foto-cerita/'.$cerita->id)->assertOk();

        // Sentinel kanonis tercatat (penulisan tak rapi) bukan foto
        // asli; placeholder subfolder tercatat + berkas ada = asli.
        Storage::disk('foto')->put('reports/placeholder.jpg', 'sentinel');
        $sentinel = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => ' reports//placeholder.jpg ',
        ]);
        $this->assertFalse($sentinel->photoPathTercatat());
        $this->assertFalse($sentinel->hasRealPhoto());

        Storage::disk('foto')->put('reports/sub/placeholder.jpg', 'asli');
        $sub = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/sub/placeholder.jpg',
        ]);
        $this->assertTrue($sub->hasRealPhoto());

        // hapus() menormalisasi + menjaga sentinel kanonis.
        app(PhotoStorage::class)->hapus(' reports//tak-rapi.jpg ');
        Storage::disk('foto')->assertMissing('reports/tak-rapi.jpg');
        app(PhotoStorage::class)->hapus('reports/placeholder.jpg');
        Storage::disk('foto')->assertExists('reports/placeholder.jpg');
        app(PhotoStorage::class)->hapus('reports\\sub\\placeholder.jpg');
        Storage::disk('foto')->assertMissing('reports/sub/placeholder.jpg');
    }

    // C-r06: keadaan ketiga foto cerita — ada/hilang/tidak
    // diketahui. Publik menyembunyikan img saat tidak diketahui,
    // form admin menampilkan catatan gangguan storage (bukan
    // tuduhan hilang, bukan pratinjau rusak). Boolean hasRealPhoto
    // tetap fail-open untuk pemanggil lama.
    public function test_r06_keadaan_ketiga_foto_cerita(): void
    {
        $cerita = $this->buatCerita('stories/ada-hunt31.jpg', terbit: true);
        Storage::disk('foto')->put('stories/ada-hunt31.jpg', 'isi-foto');
        $this->assertSame('ada', $cerita->keadaanFoto());

        $hilang = $this->buatCerita('stories/hilang-hunt31.jpg');
        $this->assertSame('hilang', $hilang->keadaanFoto());
        $this->assertSame('hilang', $this->buatCerita('placeholder.jpg')->keadaanFoto());
        $this->assertSame('hilang', $this->buatCerita(null)->keadaanFoto());

        $this->masukSebagaiWarga();

        $rusak = Mockery::mock(FilesystemAdapter::class)->shouldIgnoreMissing();
        $rusak->shouldReceive('exists')->andThrow(new \RuntimeException('storage gangguan'));
        Storage::set('foto', $rusak);

        $this->assertSame('tidak_diketahui', $cerita->keadaanFoto());
        $this->assertTrue($cerita->hasRealPhoto(), 'boolean lama tetap fail-open');

        $this->get(route('stories.show', $cerita))
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);
        $this->get(route('stories.index'))
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);
        $this->get('/')
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);

        $this->loginStaf();
        $this->get('/admin/cerita/'.$cerita->id.'/ubah')
            ->assertOk()
            ->assertSee('tidak dapat dipastikan')
            ->assertSee('gangguan storage')
            ->assertDontSee('alt="Foto cerita saat ini"', false)
            ->assertDontSee('berkas foto cerita ini hilang/rusak');
    }
}
