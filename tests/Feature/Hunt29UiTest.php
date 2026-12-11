<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 29 — klaster kejujuran UI/JS (ZIP #117). */
class Hunt29UiTest extends TestCase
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

    private function loginStaf(string $peran = User::PERAN_ADMIN): User
    {
        $staf = new User([
            'name' => 'Staf Hunt29 '.ucfirst(str_replace('_', ' ', $peran)),
            'email' => 'hunt29ui-'.$peran.'-'.uniqid().'@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $staf->role = 'admin';
        $staf->peran = $peran;
        $staf->is_super_admin = false;
        $staf->email_verified_at = now();
        $staf->save();

        $this->flushSession();
        $this->actingAs($staf->fresh(), 'admin');
        $this->withSession(['admin_login_at' => now()->timestamp]);

        return $staf->fresh();
    }

    // S1: timer cetak hanya pengingat + tombol manual, tanpa cetak ulang.
    public function test_s1_surat_timer_pengingat_dan_tombol_manual(): void
    {
        $this->loginStaf();
        $report = $this->createReport(['status' => Report::STATUS_TERUSKAN]);

        $this->get('/admin/laporan/'.$report->id.'/surat-pengantar')
            ->assertOk()
            ->assertSee('id="lc-catat-cetak-manual" hidden', false)
            ->assertSee('Catat cetakan ini')
            ->assertSee('Bila dialog cetak sudah selesai')
            ->assertSee('jangan cetak ulang hanya untuk pencatatan')
            ->assertSee('mintaKonfirmasiCetak', false)
            ->assertSee("window.addEventListener('afterprint', mintaKonfirmasiCetak)", false)
            ->assertDontSee('cetak ulang lewat tombol Cetak Surat')
            ->assertDontSee('browser ini tidak memberi sinyal selesai cetak');

        // Timer tidak mematikan keadaan menunggu: blok setTimeout
        // pengingat tidak berisi penugasan menungguDialogSelesai = false.
        $surat = file_get_contents(resource_path('views/admin/reports/surat-pengantar.blade.php'));
        $awalTimer = strpos($surat, 'pengingatAfterprint = setTimeout');
        $this->assertNotFalse($awalTimer);
        $blokTimer = substr($surat, $awalTimer, strpos($surat, '}, 60000);', $awalTimer) - $awalTimer);
        $this->assertStringNotContainsString('menungguDialogSelesai = false', $blokTimer);
        $this->assertStringContainsString('tombolManual.hidden = false', $blokTimer);
    }

    // C-r5: hint foto hilang tidak menyala untuk placeholder/spasi.
    public function test_r5_hint_foto_hilang_kecualikan_placeholder_dan_spasi(): void
    {
        $this->loginStaf();

        foreach (['placeholder.jpg', '   '] as $path) {
            $report = $this->createReport([
                'status' => Report::STATUS_SELESAI,
                'photo_path' => $path,
            ]);
            $this->get('/admin/laporan/'.$report->id.'/ubah')
                ->assertOk()
                ->assertDontSee('Foto tercatat tetapi berkas tidak ditemukan');
        }

        $hilang = $this->createReport([
            'status' => Report::STATUS_SELESAI,
            'photo_path' => 'reports/hilang-total.jpg',
        ]);
        $this->get('/admin/laporan/'.$hilang->id.'/ubah')
            ->assertOk()
            ->assertSee('Foto tercatat tetapi berkas tidak ditemukan');
    }

    // C-r6: label instansi per baris + catatan Gemini keadaan saat ini
    // + jendela berdekatan hanya sebelum/saat analisis.
    public function test_r6_kotak_analisis_label_per_baris_dan_gemini_jujur(): void
    {
        $this->loginStaf();
        config(['services.gemini.key' => '']);

        $report = $this->createReport([
            'status' => Report::STATUS_ADMIN,
            'category_id' => Category::where('slug', 'infrastruktur')->firstOrFail()->id,
        ]);
        $report->tulisKolomInternal([
            'ai_category_id' => Category::where('slug', 'lainnya')->firstOrFail()->id,
            'ai_urgency' => 'tinggi',
            'ai_mode' => 'aturan',
            'ai_analyzed_at' => now()->subMinutes(45),
        ]);

        // Instansi efektif terisi dari kategori laporan (Dinas PUPR),
        // kategori saran tidak punya instansi — labelnya per baris.
        $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->assertSee('Dinas PUPR')
            ->assertSee('kategori saran tidak punya instansi')
            ->assertDontSee('belum ada instansi otomatis')
            ->assertSee('kunci Gemini belum diisi saat ini')
            ->assertSee('belum tentu sebab Mode Aturan saat analisis ini dibuat');

        // Kegagalan Gemini 30 menit SESUDAH analisis bukan penyebab
        // dan tidak disebut berdekatan (dulu abs() <= 3600).
        config(['services.gemini.key' => 'kunci-uji-hunt29']);
        Cache::put('gemini:terakhir-gagal', [
            'status' => 429,
            'waktu' => now()->subMinutes(15)->toIso8601String(),
        ], now()->addDay());

        $this->get('/admin/laporan/'.$report->id)
            ->assertOk()
            ->assertSee('kegagalan ini terjadi sesudah analisis laporan ini, jadi bukan penyebab')
            ->assertDontSee('— berdekatan dengan waktu analisis laporan ini');
    }

    // C-r7: hint Ubah Email menyebut kuota 3 permintaan/10 menit.
    public function test_r7_hint_ubah_email_menyebut_kuota(): void
    {
        $this->loginStaf();

        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('maksimal 3 permintaan per 10 menit per akun')
            ->assertSee('percobaan yang gagal terkirim pun ikut terhitung');
    }

    // C-r8: catatan CSV Moderator menyebut baris CATATAN terpotong;
    // angka dari variabel controller. Hunt 30 C-r07: fallback angka
    // Blade (5.000/20/10) DICABUT — salinan kedua bisa drift.
    public function test_r8_catatan_csv_moderator_dan_angka_variabel(): void
    {
        $this->loginStaf();
        $this->get('/admin/laporan')
            ->assertOk()
            ->assertSee('Maksimal 5.000 baris')
            ->assertSee('kuota 20 kali per 10 menit per akun')
            ->assertSee('tanpa DATA DEMO');

        $this->loginStaf(User::PERAN_MODERATOR);
        $this->get('/admin/laporan')
            ->assertOk()
            ->assertSee('CSV Moderator hanya memuat laporan yang sudah disetujui')
            ->assertSee('Maksimal 5.000 baris')
            ->assertSee('kuota 20 kali per 10 menit per akun')
            ->assertSee('tanpa DATA DEMO');

        $index = file_get_contents(resource_path('views/admin/reports/index.blade.php'));
        $this->assertStringContainsString('$eksporMaksBaris', $index);
        $this->assertStringNotContainsString('?? 5000', $index);
        $this->assertStringNotContainsString('?? 20', $index);
        $this->assertStringContainsString('$eksporKuotaJendela', $index);
    }

    // C-r10: label subset di Dashboard/Hari Ini/Aspirasi/Daftar Laporan.
    public function test_r10_label_filter_subset_semua_permukaan(): void
    {
        $this->loginStaf();

        foreach (['/admin', '/admin/laporan/hari-ini', '/admin/aspirasi', '/admin/laporan'] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('Semua status (dalam daftar ini)');
        }
    }

    // C-r11: foto cerita hilang tidak tampil gambar rusak di publik;
    // form admin memberi catatan jujur; berkas ada = tampil lagi.
    public function test_r11_foto_cerita_hilang_tidak_tampil_rusak(): void
    {
        $story = Story::create([
            'title' => 'Cerita Foto Hilang Hunt29',
            'body' => "Isi cerita yang cukup panjang untuk tampil di halaman publik.\n\nParagraf kedua cerita ini.",
            'author_name' => 'Warga Way Bungur',
            'photo_path' => 'stories/hilang-hunt29.jpg',
            'published_at' => now()->subDay(),
        ]);

        $this->masukSebagaiWarga();
        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertDontSee('Foto cerita Cerita Foto Hilang Hunt29')
            ->assertDontSee('/foto-cerita/', false);
        $this->get(route('stories.index'))
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);
        $this->get('/')
            ->assertOk()
            ->assertDontSee('/foto-cerita/', false);

        // Berkas benar-benar ada di disk privat = foto tampil lagi.
        Storage::disk('foto')->put('stories/hilang-hunt29.jpg', 'isi-foto');
        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('/foto-cerita/', false);

        // Form admin: hilang = catatan jujur, placeholder = bukan hilang.
        Storage::disk('foto')->delete('stories/hilang-hunt29.jpg');
        $this->loginStaf();
        $this->get('/admin/cerita/'.$story->id.'/ubah')
            ->assertOk()
            ->assertSee('Foto cerita tercatat tetapi berkas tidak ditemukan')
            ->assertDontSee('alt="Foto cerita saat ini"', false);

        $placeholder = Story::create([
            'title' => 'Cerita Placeholder Hunt29',
            'body' => "Isi cerita placeholder yang cukup panjang untuk form admin.\n\nParagraf kedua.",
            'author_name' => 'Warga Way Bungur',
            'photo_path' => 'placeholder.jpg',
            'published_at' => null,
        ]);
        $this->get('/admin/cerita/'.$placeholder->id.'/ubah')
            ->assertOk()
            ->assertDontSee('Foto cerita tercatat tetapi berkas tidak ditemukan');
    }

    // C-r12: pesan kosong peta admin menyebut titik lokasi kecamatan/desa.
    public function test_r12_peta_admin_pesan_kosong_dua_sebab(): void
    {
        $this->loginStaf();

        $this->get('/admin/peta')
            ->assertOk()
            ->assertSee('laporan yang disembunyikan tidak ditampilkan di peta ini')
            ->assertSee('belum punya titik lokasi kecamatan/desa');
    }

    // Kontrak JS: C-r1 polling peran, C-r2 toast terpotong,
    // C-r3 aksen urutan + pulih, C-r4 suara/kurangi-gerakan,
    // C-r9 countdown target asli.
    public function test_kontrak_js_hunt29(): void
    {
        $admin = file_get_contents(public_path('js/admin.js'));
        $settings = file_get_contents(public_path('js/admin-settings.js'));
        $app = file_get_contents(public_path('js/app.js'));
        $authPanel = file_get_contents(public_path('js/auth-panel.js'));

        // C-r1: peran dicabut -> badge nol, chip sembunyi, pesan akses
        // sekali (pola 403) sebelum polling berhenti.
        $this->assertStringContainsString('data.boleh_antrean === false', $admin);
        $this->assertStringContainsString('setBadge(0);', $admin);
        $this->assertStringContainsString('chip.hidden = true;', $admin);
        $posisiPesan = strpos($admin, "tampilkanKeadaanGagal('akses');\n                    bolehAntrean = false;");
        $this->assertNotFalse($posisiPesan, 'pesan akses harus tampil sebelum bolehAntrean dimatikan');

        // C-r2: jumlah pendatang terpotong dibatasi + redaksi perkiraan.
        // Hunt 30 C-r06: cap hanya nilai tampil — jumlah terdeteksi
        // tidak lagi ditimpa Math.min permanen.
        $this->assertStringNotContainsString('toastPendatangJumlah = Math.min', $admin);
        $this->assertStringContainsString('Terakhir terdeteksi sekitar', $admin);
        $this->assertStringContainsString('jumlah pendatang ini perkiraan', $admin);
        $this->assertStringContainsString('tulisToastAntrean(Math.min(toastPendatangJumlah, count), count, true)', $admin);

        // C-r4: suara jujur saat localStorage gagal; catatan gagal
        // kurangi-gerakan tidak hilang 2,5 detik.
        $this->assertStringContainsString('soundSimpanGagal', $admin);
        $this->assertStringContainsString('gagal menyimpan di browser ini, pilihan ini hilang saat halaman dimuat ulang', $admin);
        $this->assertStringContainsString('if (reduceTersimpan) {', $admin);

        // C-r3: nomor urut klik aksen, respons basi diabaikan, gagal
        // mengembalikan pratinjau ke warna tersimpan terakhir.
        $this->assertStringContainsString('urutanKlikAksen', $settings);
        $this->assertStringContainsString('if (urutan !== urutanKlikAksen) return', $settings);
        $this->assertStringContainsString('warnaTersimpanTerakhir', $settings);
        $this->assertStringContainsString('Tidak terkonfirmasi tersimpan', $settings);
        $this->assertStringContainsString('pratinjau dikembalikan ke warna tersimpan terakhir', $settings);
        $this->assertStringNotContainsString('pratinjau ini belum tersimpan', $settings);

        // C-r9: margin 2 detik hanya angka tampil, "sudah lewat"
        // dari target asli. Hunt 31 C-r04: hanya auth-panel.js yang
        // memuat hitung mundur; salinan app.js dihapus.
        $this->assertStringContainsString('var sisaAsliMs = target - (Date.now() + selisihJam);', $authPanel);
        $this->assertStringContainsString('if (sisaAsliMs <= 0)', $authPanel);
        $this->assertStringContainsString('Math.round(sisaAsliMs / 1000) - 2', $authPanel);
        $this->assertStringNotContainsString('sisaAsliMs', $app);
    }
}
