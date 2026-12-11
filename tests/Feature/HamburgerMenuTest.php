<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menu hamburger — isi ulang total (2026-12-06, perintah user).
 * Desktop #dmenu + mobile #mmenu berisi PERSIS 8 item, dalam urutan
 * ini: 1. Cari laporan, 2. Permasalahan (ditambah 6 Des atas
 * permintaan user), 3. Cerita (ditambah 7 Des 2026, keputusan user —
 * posisi ke-3), 4. Nomor Darurat, 5. Bantuan, 6. Riwayat Saya,
 * 7. Masuk (Keluar bila sudah login), 8. Tentang Lampung Care.
 * Item lama (Peta Infrastruktur, Solusi, Sampaikan Aspirasi,
 * Beranda, Lacak, Laporkan Masalah, Tentang Kami) TIDAK boleh ada di
 * dropdown. Halaman Peta/Solusi DIHAPUS sebagai route (A31,
 * 2026-12-06); /cerita DIKEMBALIKAN (S-04) dan ditambahkan ke menu
 * (keputusan user 2026-12-07); Permasalahan + Tentang tetap ada
 * sebagai route.
 */
class HamburgerMenuTest extends TestCase
{
    use RefreshDatabase;

    /** @return string isi blok <div class="hdrop" id="$id"> */
    protected function hdropBlock(string $path, string $id, $user = null): string
    {
        $request = $user ? $this->actingAs($user) : $this;
        $content = $request->get($path)->assertOk()->getContent();

        $pattern = '#<div class="hdrop" id="' . $id . '"[^>]*>(.*?)</div>#s';
        $this->assertMatchesRegularExpression(
            $pattern,
            $content,
            "Blok hamburger #{$id} tidak ditemukan di halaman {$path}."
        );

        preg_match($pattern, $content, $m);

        return $m[1];
    }

    /** 8 label harus muncul berurutan di dalam blok. */
    protected function assertEightItemsInOrder(string $block, string $seventh): void
    {
        $labels = ['Cari laporan', 'Permasalahan', 'Cerita', 'Nomor Darurat', 'Bantuan', 'Riwayat Saya', $seventh, 'Tentang Lampung Care'];
        $pos = -1;
        foreach ($labels as $label) {
            $next = strpos($block, $label, $pos + 1);
            $this->assertNotFalse($next, "Label '{$label}' tidak ditemukan di menu hamburger.");
            $this->assertGreaterThan($pos, $next, "Label '{$label}' tidak berurutan di menu hamburger.");
            $pos = $next;
        }
    }

    /** Item lama tidak boleh ada di dalam blok dropdown. */
    protected function assertNoOldItems(string $block): void
    {
        foreach (['Peta Infrastruktur', 'Solusi', 'Sampaikan Aspirasi', 'Beranda', 'Lacak', 'Laporkan Masalah', 'Tentang Kami'] as $old) {
            $this->assertStringNotContainsString($old, $block, "Item lama '{$old}' masih ada di menu hamburger.");
        }
    }

    /** ZIP #104: beranda wajib masuk — dropdown warga berisi 8 item, urut, Keluar. */
    public function test_hamburger_tamu_berisi_8_item_urut(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        foreach (['dmenu', 'mmenu'] as $id) {
            $block = $this->hdropBlock('/', $id);
            $this->assertEightItemsInOrder($block, 'Keluar');
            $this->assertNoOldItems($block);
            $this->assertStringNotContainsString('>Masuk<', $block);
            $this->assertSame(7, substr_count($block, '<a '), "Dropdown #{$id} harus berisi 7 tautan + form Keluar untuk warga masuk.");
        }
    }

    /** Login: item ke-7 menjadi "Keluar" (form POST logout), bukan "Masuk". */
    public function test_hamburger_login_item_ketujuh_keluar(): void
    {
        $warga = User::factory()->create();

        foreach (['dmenu', 'mmenu'] as $id) {
            $block = $this->hdropBlock('/', $id, $warga);
            $this->assertEightItemsInOrder($block, 'Keluar');
            $this->assertNoOldItems($block);
            $this->assertStringNotContainsString('>Masuk<', $block);
            $this->assertSame(7, substr_count($block, '<a '), "Dropdown #{$id} harus berisi 7 tautan + 1 form Keluar saat login.");
            $this->assertStringContainsString('<form method="POST"', $block);
            $this->assertStringContainsString('action="' . url('/keluar') . '"', $block);
        }
    }

    /** Halaman yang dihapus dari menu: yang TETAP ADA sebagai route
     * tetap 200; yang DIHAPUS (A31) kini 404. /cerita DIKEMBALIKAN
     * (S-04) — pindah dari daftar 404 ke daftar 200; /peta dan
     * /solusi tetap dihapus. */
    public function test_halaman_yang_dihapus_dari_menu_tetap_ada(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        foreach (['/permasalahan', '/tentang', '/cerita'] as $path) {
            $this->get($path)->assertOk("Halaman {$path} harus tetap ada meski tidak lagi di menu hamburger.");
        }

        foreach (['/peta', '/solusi'] as $path) {
            $this->get($path)->assertNotFound("Halaman {$path} dihapus (A31) — tidak boleh lagi ada.");
        }
    }
}
