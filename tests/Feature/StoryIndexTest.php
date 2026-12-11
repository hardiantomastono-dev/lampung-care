<?php

namespace Tests\Feature;

use App\Models\Story;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Daftar cerita publik /cerita (S-04, daftar kekurangan #8):
 * halaman daftar yang menampilkan SEMUA cerita warga yang sudah
 * diterbitkan, terbaru dulu, 12 per halaman. Draf dan jadwal masa
 * depan TIDAK tampil — scope published() yang sama seperti detail
 * dan beranda. Route publik stories.index TIDAK bentrok dengan
 * admin.stories.index (/admin/cerita).
 */
class StoryIndexTest extends TestCase
{
    use RefreshDatabase;

    private function buatCerita(array $overrides = []): Story
    {
        // Hunt 29 C-r11: berkas foto harus benar-benar ada agar img tampil.
        Storage::disk('foto')->put('stories/jembatan.jpg', 'isi-foto');

        return Story::create(array_merge([
            'title' => 'Menyeberang Jembatan Setiap Pagi',
            'body' => "Setiap pagi anak-anak menyeberang jembatan gantung menuju sekolah.\n\nJembatan itu dibangun warga secara gotong royong.",
            'author_name' => 'Warga Way Bungur',
            'photo_path' => 'stories/jembatan.jpg',
            'published_at' => now()->subDay(),
        ], $overrides));
    }

    public function test_daftar_menampilkan_cerita_terbit_dan_menyembunyikan_draf(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $terbit = $this->buatCerita();
        $this->buatCerita([
            'title' => 'Draf Belum Terbit',
            'published_at' => null,
        ]);
        $this->buatCerita([
            'title' => 'Cerita Masa Depan',
            'published_at' => now()->addDay(),
        ]);

        $this->get(route('stories.index'))
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee($terbit->title)
            ->assertSee('Warga Way Bungur')
            ->assertSee('Setiap pagi anak-anak menyeberang jembatan gantung menuju sekolah.')
            ->assertSee('/foto-cerita/', false)
            ->assertDontSee('Draf Belum Terbit')
            ->assertDontSee('Cerita Masa Depan');
    }

    public function test_daftar_urut_terbaru_dulu(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $lama = $this->buatCerita([
            'title' => 'Cerita Lama Sekali',
            'published_at' => now()->subDays(10),
        ]);
        $baru = $this->buatCerita([
            'title' => 'Cerita Paling Baru',
            'published_at' => now()->subHour(),
        ]);

        $html = $this->get(route('stories.index'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($html, $lama->title),
            strpos($html, $baru->title),
            'Cerita dengan published_at terbaru harus tampil sebelum yang lama.'
        );
    }

    public function test_tautan_kartu_mengarah_ke_detail_dan_detail_bisa_dibuka(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $story = $this->buatCerita();

        $html = $this->get(route('stories.index'))->assertOk()->getContent();

        $this->assertStringContainsString(
            'href="'.route('stories.show', $story).'"',
            $html,
            'Judul/foto kartu daftar harus menaut ke stories.show.'
        );

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee($story->title);
    }

    public function test_daftar_kosong_tampil_pesan_ramah(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get(route('stories.index'))
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Belum ada cerita yang diterbitkan.');
    }

    public function test_paginasi_dua_belas_per_halaman(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        for ($i = 1; $i <= 13; $i++) {
            $this->buatCerita([
                // Nomor zero-padded: 'Cerita Terbit 01' bukan substring
                // dari 'Cerita Terbit 13' (asersi halaman 2 di bawah
                // akan gagal palsu bila memakai nomor tanpa padding).
                'title' => 'Cerita Terbit '.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'published_at' => now()->subMinutes($i),
            ]);
        }

        $halaman1 = $this->get(route('stories.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Cerita Terbit 01', $halaman1);
        $this->assertStringNotContainsString('Cerita Terbit 13', $halaman1);

        $halaman2 = $this->get(route('stories.index', ['page' => 2]))->assertOk()->getContent();
        $this->assertStringContainsString('Cerita Terbit 13', $halaman2);
        $this->assertStringNotContainsString('Cerita Terbit 01', $halaman2);
    }

    public function test_route_publik_tidak_bentrok_dengan_admin(): void
    {
        $this->assertSame(url('/cerita'), route('stories.index'));
        $this->assertSame(url('/admin/cerita'), route('admin.stories.index'));

        // Daftar admin tetap butuh login admin (bukan halaman publik).
        $this->get('/admin/cerita')->assertRedirect(route('admin.login'));
    }
}
