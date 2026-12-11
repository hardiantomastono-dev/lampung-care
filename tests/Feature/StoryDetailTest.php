<?php

namespace Tests\Feature;

use App\Models\Story;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Detail cerita publik (2026-12-06): foto cerita di beranda hanya
 * <img> polos tanpa tautan — kartu kini mengarah ke /cerita/{story}.
 * Hanya cerita terbit yang boleh dibuka; draf dan jadwal masa depan
 * 404 (scope published() yang sama seperti index dan beranda).
 */
class StoryDetailTest extends TestCase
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

    public function test_detail_cerita_terbit_bisa_dibuka(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $story = $this->buatCerita();

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee($story->title)
            ->assertSee('Warga Way Bungur')
            ->assertSee('Setiap pagi anak-anak menyeberang jembatan gantung menuju sekolah.')
            ->assertSee('Jembatan itu dibangun warga secara gotong royong.')
            ->assertSee('/foto-cerita/', false)
            ->assertSee('Kembali ke Beranda')
            ->assertSee('href="'.route('home').'"', false);
    }

    public function test_detail_cerita_belum_terbit_404(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $draf = $this->buatCerita([
            'title' => 'Draf Belum Terbit',
            'published_at' => null,
        ]);
        $masaDepan = $this->buatCerita([
            'title' => 'Cerita Masa Depan',
            'published_at' => now()->addDay(),
        ]);

        $this->get(route('stories.show', $draf))->assertNotFound();
        $this->get(route('stories.show', $masaDepan))->assertNotFound();
    }

    public function test_tautan_dari_beranda_mengarah_ke_detail_cerita(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $story = $this->buatCerita();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(
            'href="'.route('stories.show', $story).'"',
            $html,
            'Foto/judul kartu Cerita Warga di beranda harus menaut ke stories.show.'
        );
    }

    public function test_route_cerita_index_kini_ada_dan_show_tetap(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // /cerita (index) DIHAPUS (A31, 2026-12-06) lalu DIKEMBALIKAN
        // (S-04, daftar kekurangan #8) — kini halaman daftar 200
        // dengan pesan kosong bila belum ada cerita terbit.
        // Detail /cerita/{story} tetap hidup (diuji
        // test_detail_cerita_* di atas).
        $this->get('/cerita')
            ->assertOk()
            ->assertSee('Cerita Lampung Care')
            ->assertSee('Belum ada cerita yang diterbitkan.');

        // /cerita/{id} yang tidak ada tetap 404, bukan halaman lain.
        $this->get('/cerita/999999')->assertNotFound();
    }
}
