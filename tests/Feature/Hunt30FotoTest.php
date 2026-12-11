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

/** Hunt Putaran 30 — gelombang 1 area FOTO: B-S2 migrasi berkas hilang,
 * A-r06/B-r08 path tak-aman + subfolder, B-r07 sweeper yatim,
 * B-r09/C-r04 foto cerita fail-open, C-r03 public_id kosong. */
class Hunt30FotoTest extends TestCase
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
            'title' => 'Cerita warga hunt30',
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
            'name' => 'Staf Hunt30 Foto',
            'email' => 'hunt30foto-'.uniqid().'@contoh.id',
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

    // B-S2: berkas tercatat hilang di kedua disk bukan kegagalan —
    // penanda v2 tetap tertulis (pindai penuh tidak jalan selamanya
    // di setiap request), log peringatan sekali per path, perintah
    // manual sukses dan melaporkan hilang terpisah dari gagal.
    public function test_s2_berkas_hilang_kedua_disk_tidak_menahan_penanda(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'reports/hilang-laporan.jpg']);
        $this->buatCerita('stories/hilang-cerita.jpg');
        $this->buatCerita('stories/masih-ada.jpg');
        Storage::disk('public')->put('stories/masih-ada.jpg', 'isi-ada');

        $pesanLog = [];
        Log::listen(function ($kejadian) use (&$pesanLog) {
            $pesanLog[] = $kejadian->message;
        });

        app(PhotoStorage::class)->migrasiOtomatisKePrivat();

        Storage::disk('foto')->assertExists(PhotoStorage::PENANDA_MIGRASI_PRIVAT);
        Storage::disk('foto')->assertExists('stories/masih-ada.jpg');
        Storage::disk('public')->assertMissing('stories/masih-ada.jpg');

        $logHilang = array_filter($pesanLog, fn ($p) => str_contains($p, 'Hunt 30 B-S2'));
        $this->assertCount(2, $logHilang, 'log hilang sekali per path (laporan + cerita)');

        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat();
        $this->assertSame(['dipindah' => 0, 'gagal' => 0, 'hilang' => 2], $hasil);

        $this->artisan('foto:pindah-privat')
            ->expectsOutputToContain('2 berkas tercatat tidak ditemukan di kedua disk')
            ->assertExitCode(0);
    }

    // A-r06/B-r08: path rujukan subfolder/berspasi/awalan '_' dan
    // penulisan tak rapi (spasi tepi, '//', './') serta yatim
    // subfolder benar-benar dipindah (URL lama mati); path rujukan
    // tak-aman (traversal / di luar reports|stories) dihitung gagal
    // + log dan menahan penanda — tidak lagi dilewati diam-diam.
    public function test_r06_path_subfolder_berspasi_pindah_dan_tak_aman_gagal(): void
    {
        $this->buatCerita('stories/sub folder/foto lama.jpg');
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => 'reports/_awal-strip-.jpg']);
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => ' /reports//./spasi-tepi.jpg ']);
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => '../rahasia.jpg']);
        $this->buatCerita('lain/foto.jpg');

        foreach (['stories/sub folder/foto lama.jpg', 'reports/_awal-strip-.jpg',
            'reports/spasi-tepi.jpg', 'reports/arsip/yatim-sub.jpg'] as $path) {
            Storage::disk('public')->put($path, 'isi-'.$path);
        }

        $pesanLog = [];
        Log::listen(function ($kejadian) use (&$pesanLog) {
            $pesanLog[] = $kejadian->message;
        });

        $hasil = app(PhotoStorage::class)->pindahkanSemuaFotoKePrivat();

        $this->assertSame(['dipindah' => 4, 'gagal' => 2, 'hilang' => 0], $hasil);
        foreach (['stories/sub folder/foto lama.jpg', 'reports/_awal-strip-.jpg',
            'reports/spasi-tepi.jpg', 'reports/arsip/yatim-sub.jpg'] as $path) {
            Storage::disk('foto')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
        }

        $logTakAman = array_filter($pesanLog, fn ($p) => str_contains($p, 'tak-aman'));
        $this->assertCount(2, $logTakAman);

        // Penanda tertahan selama path tak-aman belum ditangani.
        app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        Storage::disk('foto')->assertMissing(PhotoStorage::PENANDA_MIGRASI_PRIVAT);

        $this->artisan('foto:pindah-privat')->assertExitCode(1);
    }

    // B-r07 (+ rekursif A-r06): rujukan ber-spasi/backslash/'//'/'./'
    // tidak dianggap yatim; yatim subfolder dibersihkan.
    public function test_r07_sweeper_normalisasi_rujukan_dan_rekursif(): void
    {
        $this->createReport(['status' => Report::STATUS_TERUSKAN, 'photo_path' => ' reports//./dirujuk.jpg ']);
        $this->buatCerita('stories\\dirujuk-cerita.jpg');

        foreach (['reports/dirujuk.jpg', 'stories/dirujuk-cerita.jpg',
            'reports/sub/yatim-sub.jpg', 'stories/yatim.jpg'] as $path) {
            Storage::disk('foto')->put($path, 'isi');
            touch(Storage::disk('foto')->path($path), now()->subHours(2)->timestamp);
        }

        $this->artisan('foto:bersihkan-yatim', ['--dry-run' => true])
            ->expectsOutputToContain('YATIM (dry-run): reports/sub/yatim-sub.jpg')
            ->doesntExpectOutputToContain('dirujuk.jpg')
            ->doesntExpectOutputToContain('dirujuk-cerita.jpg')
            ->assertExitCode(0);

        $this->artisan('foto:bersihkan-yatim')->assertExitCode(0);

        Storage::disk('foto')->assertExists('reports/dirujuk.jpg');
        Storage::disk('foto')->assertExists('stories/dirujuk-cerita.jpg');
        Storage::disk('foto')->assertMissing('reports/sub/yatim-sub.jpg');
        Storage::disk('foto')->assertMissing('stories/yatim.jpg');
    }

    // B-r07: lastModified gagal = lewati + laporkan (tidak dihapus);
    // gagal hapus = exit non-nol.
    public function test_r07_sweeper_metadata_gagal_dilewati_dan_gagal_hapus_exit_non_nol(): void
    {
        $foto = Mockery::mock(FilesystemAdapter::class);
        $foto->shouldReceive('allFiles')->with('reports')
            ->andReturn(['reports/metadata-rusak.jpg', 'reports/gagal-hapus.jpg']);
        $foto->shouldReceive('allFiles')->with('stories')->andReturn([]);
        $foto->shouldReceive('allFiles')->with('avatars')->andReturn([]);
        $foto->shouldReceive('lastModified')->with('reports/metadata-rusak.jpg')->andReturn(false);
        $foto->shouldReceive('lastModified')->with('reports/gagal-hapus.jpg')
            ->andReturn(now()->subHours(2)->timestamp);
        // delete HANYA boleh dipanggil untuk gagal-hapus.jpg —
        // panggilan untuk metadata-rusak.jpg akan melempar Mockery.
        $foto->shouldReceive('delete')->with('reports/gagal-hapus.jpg')->andReturn(false);

        $publik = Mockery::mock(FilesystemAdapter::class);
        $publik->shouldReceive('allFiles')->andReturn([]);

        Storage::set('foto', $foto);
        Storage::set('public', $publik);

        $this->artisan('foto:bersihkan-yatim')
            ->expectsOutputToContain('DILEWATI reports/metadata-rusak.jpg')
            ->expectsOutputToContain('GAGAL menghapus reports/gagal-hapus.jpg')
            ->assertExitCode(1);
    }

    // B-r09/C-r04 + Hunt 31 C-r06: gangguan storage (exists
    // melempar) tidak dituduh berkas hilang/rusak di form admin
    // (catatan gangguan storage), dan foto cerita publik
    // DISEMBUNYIKAN selama keadaan tidak diketahui — bukan gambar
    // rusak ber-alt (keadaan ketiga Story::keadaanFoto()).
    public function test_r09_gangguan_storage_tidak_dituduh_berkas_hilang(): void
    {
        $story = $this->buatCerita('stories/ada-hunt30.jpg', terbit: true);
        Storage::disk('foto')->put('stories/ada-hunt30.jpg', 'isi-foto');

        $this->masukSebagaiWarga();

        $rusak = Mockery::mock(FilesystemAdapter::class)->shouldIgnoreMissing();
        $rusak->shouldReceive('exists')->andThrow(new \RuntimeException('storage gangguan'));
        Storage::set('foto', $rusak);

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);
        $this->get(route('stories.index'))
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);
        $this->get('/')
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);

        $this->loginStaf();
        $this->get('/admin/cerita/'.$story->id.'/ubah')
            ->assertOk()
            ->assertSee('gangguan storage')
            ->assertDontSee('alt="Foto cerita saat ini"', false)
            ->assertDontSee('berkas foto cerita ini hilang/rusak');
    }

    // C-r03: public_id kosong + berkas ada = tidak ada <img src="">
    // rusak ber-alt / figcaption mengklaim foto di kartu, lacak,
    // detail admin (catatan jujur), dan detail publik (gerbang di
    // Blade — rute detail sendiri butuh public_id sehingga keadaan
    // ini tidak terjangkau lewat URL; kontrol positif membuktikan
    // foto tampil lagi begitu public_id ada).
    public function test_r03_public_id_kosong_tidak_gambar_rusak(): void
    {
        $report = $this->createReport([
            'status' => Report::STATUS_TERUSKAN,
            'photo_path' => 'reports/ada-r03.jpg',
        ]);
        Storage::disk('foto')->put('reports/ada-r03.jpg', 'isi-foto');
        $report->forceFill(['public_id' => null])->save();

        $this->masukSebagaiWarga();

        $this->get('/permasalahan')
            ->assertOk()
            ->assertDontSee('src=""', false)
            ->assertDontSee('alt="Foto laporan '.$report->title.'"', false);

        $this->get('/lacak/'.$report->tracking_code)
            ->assertOk()
            ->assertDontSee('src=""', false)
            ->assertDontSee('class="track-photo"', false);

        $detailPublik = file_get_contents(resource_path('views/reports/show.blade.php'));
        $this->assertStringContainsString(
            // Hunt 32 C-r03: tiga keadaan — img hanya bila terbukti ada.
            '$report->keadaanFoto() === \'ada\' && $report->fotoUrl()',
            $detailPublik
        );

        // Kontrol positif: public_id ada = foto + figcaption tampil.
        $report->forceFill(['public_id' => 'AbCdEfGh12345678'])->save();
        $this->get('/permasalahan/AbCdEfGh12345678')
            ->assertOk()
            ->assertSee('/foto-laporan/AbCdEfGh12345678', false)
            ->assertSee('Foto kondisi lapangan');

        // Detail admin: catatan jujur, bukan gambar rusak/figcaption.
        $report->forceFill(['public_id' => null])->save();
        $this->loginStaf();
        $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->assertDontSee('src=""', false)
            ->assertDontSee('Foto terlampir dari pelapor')
            ->assertSee('tautan fotonya belum bisa dibuat');
    }
}
