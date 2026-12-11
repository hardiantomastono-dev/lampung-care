<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ZIP #126: rapihkan struktur kode (clean look) + catatan lengkap.
 * Hanya dokumen & komentar penanda — perilaku tidak berubah.
 * Tes ini mengunci keberadaan panduan, README folder kunci, dan
 * penanda bagian di file yang paling mungkin dibuka pemilik/guru,
 * supaya tidak hilang diam-diam di rilis berikutnya.
 */
class Zip126PanduanStrukturTest extends TestCase
{
    public function test_panduan_lengkap_hadir_dan_mencakup_bab_kunci(): void
    {
        $panduan = file_get_contents(base_path('PANDUAN-LENGKAP.md'));

        foreach ([
            'Peta folder',
            'Di mana mengubah TEKS',
            'GAMBAR, MASKOT, WARNA, FONT',
            'routes → controller → view → model',
            'Laravel (utama) + Node.js',
            'Agen AI: 4 tools',
            'Human-in-the-loop',
            'Keamanan (yang menjaga data warga)',
            'Database & migrasi',
            'optimize:clear',
            'Jawaban siap pakai untuk guru / juri',
            'Daftar berkas penting per fitur',
        ] as $bab) {
            $this->assertStringContainsString($bab, $panduan, "Bab hilang dari PANDUAN-LENGKAP.md: {$bab}");
        }
    }

    public function test_readme_folder_kunci_hadir(): void
    {
        foreach ([
            'resources/views/README.md',
            'public/images/README.md',
            'app/Services/AiAgent/README.md',
        ] as $berkas) {
            $this->assertFileExists(base_path($berkas), "README folder kunci hilang: {$berkas}");
        }
    }

    public function test_penanda_bagian_di_file_kunci(): void
    {
        foreach ([
            'resources/views/layouts/app.blade.php',
            'resources/views/layouts/admin.blade.php',
            'resources/views/home.blade.php',
            'resources/views/auth/login-register.blade.php',
            'resources/views/admin/dashboard.blade.php',
            'resources/views/admin/login.blade.php',
            'routes/web.php',
            'public/css/app/01-base.css',
            'public/css/public/01-preview.css',
        ] as $berkas) {
            $this->assertStringContainsString(
                'PENANDA ZIP #126',
                file_get_contents(base_path($berkas)),
                "Penanda bagian hilang: {$berkas}"
            );
        }
    }

    public function test_penanda_tidak_bocor_ke_halaman_masuk(): void
    {
        // Komentar Blade tidak boleh tampil ke pengunjung.
        $this->get('/masuk')->assertOk()->assertDontSee('PENANDA ZIP #126');
    }
}
