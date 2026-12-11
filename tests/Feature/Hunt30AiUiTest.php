<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiAgent\UrgencyAssessor;
use Database\Seeders\CategorySeeder;
use Database\Seeders\InstitutionSeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/** Hunt Putaran 30 gelombang 2 — A-r04=B-r01 negasi AI dua arah,
 * A-r05=B-r02 GLOB kata-utuh, B-r10=C-r01 aksen race,
 * C-r05 saklar gagal-baca, C-r06 toast cap tampilan,
 * C-r09 pesan kosong peta dashboard, C-r10 drawer/desa basi. */
class Hunt30AiUiTest extends TestCase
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
        Setting::flushCache();
    }

    private function loginStaf(): User
    {
        $staf = new User([
            'name' => 'Staf Hunt30',
            'email' => 'hunt30-'.uniqid().'@contoh.id',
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

    // --- A-r04 = B-r01: negasi AI dua arah ---

    public function test_negasi_penegasan_kalimat_ketiga_dan_sinonim_baru(): void
    {
        $assessor = new UrgencyAssessor;
        $kasus = [
            // Penegasan di kalimat ketiga (kalimat penyela di tengah).
            'Banjir tidak ada di desa sebelah. Warga waspada. Rumah kami tenggelam air masuk' => 'tinggi',
            'Banjir, tidak ada di desa sebelah. Warga waspada. Rumah kami tenggelam air masuk' => 'tinggi',
            'Banjir tidak ada. Warga berkumpul di balai. Desa kami terendam' => 'tinggi',
            // Sinonim kejadian baru sesudah koma kedua.
            'Longsor, tidak ada di desa sebelah, tanah menimbun rumah warga' => 'tinggi',
            'Kebakaran, tidak ada di desa sebelah, api menghanguskan rumah warga' => 'tinggi',
            'Gempa, tidak ada di desa sebelah, guncangan merobohkan rumah warga' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, air menerjang permukiman' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, air sudah sedada' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga naik ke genteng' => 'tinggi',
            'Banjir, tidak ada di desa sebelah, warga belum mengungsi' => 'tinggi',
            // Penegasan ternegasi frasa baru tidak membatalkan negasi sah.
            'Banjir, tidak ada. Air tidak masuk rumah kami' => 'sedang',
            'Banjir, tidak ada. Warga tidak minta tolong' => 'sedang',
            'Banjir, tidak ada. Air belum setinggi lutut' => 'sedang',
            'Banjir, tidak ada. Warga tidak di atap' => 'sedang',
            'Banjir, ini hanya simulasi. Air tidak masuk rumah kami' => 'sedang',
            // Lampau-sudah-pulih + hipotetis tidak membatalkan negasi sah.
            'Banjir tidak ada. Kemarin rumah kami tenggelam, sekarang sudah surut' => 'sedang',
            'Banjir tidak ada. Kalau hujan lagi rumah kami tenggelam' => 'sedang',
            // Kontrol lama tetap.
            'Banjir tidak ada lagi' => 'sedang',
            'Banjir, tidak ada. Warga tidak mengungsi lagi' => 'sedang',
            'Banjir, tidak ada di desa sebelah, tidak ada di desa kami' => 'sedang',
            'Banjir, tidak ada. Desa kami terendam dan warga mengungsi' => 'tinggi',
        ];
        foreach ($kasus as $deskripsi => $harap) {
            $r = new Report(['title' => 'Laporan warga desa', 'description' => $deskripsi]);
            $this->assertSame($harap, $assessor->assess($r)['urgency'], $deskripsi);
        }
    }

    // --- A-r05 = B-r02: GLOB kata-utuh tanda baca blok + aksara baru ---

    public function test_pencarian_kata_utuh_tanda_baca_blok_dan_aksara_baru(): void
    {
        $this->masukSebagaiWarga();
        // Tanda baca di dalam blok huruf = pemisah: kata-utuh cocok.
        $tandaBaca = [
            "Banjir\u{060C} PenandaKomaArab warga",      // koma Arab ،
            "Banjir\u{061F} PenandaTanyaArab warga",     // ؟
            "Banjir\u{05BE} PenandaMaqaf warga",         // ־
            "Banjir\u{30FB} PenandaTitikKatakana warga", // ・
            "Banjir\u{0964} PenandaDanda warga",         // ।
        ];
        // Huruf/angka di luar daftar lama = bukan pemisah: tidak cocok.
        $aksara = [
            "Banjir\u{0565} PenandaArmenia warga", // ե
            "Banjir\u{10E6} PenandaGeorgia warga", // ღ
            "Banjir\u{A000} PenandaYi warga",      // ꀀ
            "Banjir\u{00B5} PenandaMikro warga",   // µ
            "Banjir\u{00B2} PenandaKuadrat warga", // ²
        ];
        foreach (array_merge($tandaBaca, $aksara) as $judul) {
            $this->createReport([
                'status' => Report::STATUS_TERUSKAN,
                'title' => $judul,
                'description' => 'Warga berkumpul di balai desa yang aman.',
            ]);
        }

        $respons = $this->get('/permasalahan?q=banjir')->assertOk();
        foreach (['PenandaKomaArab', 'PenandaTanyaArab', 'PenandaMaqaf', 'PenandaTitikKatakana', 'PenandaDanda'] as $penanda) {
            $respons->assertSee($penanda);
        }
        foreach (['PenandaArmenia', 'PenandaGeorgia', 'PenandaYi', 'PenandaMikro', 'PenandaKuadrat'] as $penanda) {
            $respons->assertDontSee($penanda);
        }
    }

    // --- B-r10 = C-r01: aksen urutan commit server ---

    public function test_aksen_request_basi_sesesi_sama_ditolak_server(): void
    {
        $this->loginStaf();

        // Klik B (urutan 2) commit duluan.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'sesi-satu', 'urutan_aksen' => 2,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);

        // Klik A (urutan 1) commit belakangan: ditolak, warna B utuh.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#C2185B', 'sesi_aksen' => 'sesi-satu', 'urutan_aksen' => 1,
        ])->assertStatus(409)->assertJson(['ok' => false, 'accent_color' => '#2563EB']);
        $this->assertSame('#2563EB', Setting::accentColor());

        // Urutan basi tetapi warna sama persis: idempoten, diterima.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2563EB', 'sesi_aksen' => 'sesi-satu', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2563EB']);

        // Urutan lebih baru sesesi sama diterima.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#7C3AED', 'sesi_aksen' => 'sesi-satu', 'urutan_aksen' => 3,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#7C3AED']);

        // Sesi halaman lain (tab/muat ulang) urutannya mulai lagi: diterima.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#E67E22', 'sesi_aksen' => 'sesi-dua', 'urutan_aksen' => 1,
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#E67E22']);

        // Form lama tanpa sesi/urutan tetap jalan.
        $this->postJson('/admin/pengaturan/warna-aksen', [
            'accent_color' => '#2E8B74',
        ])->assertOk()->assertJson(['ok' => true, 'accent_color' => '#2E8B74']);
        $this->assertSame('#2E8B74', Setting::accentColor());
    }

    public function test_panel_aksen_menyebut_simpan_otomatis_vs_tombol_dan_membawa_urutan(): void
    {
        $this->loginStaf();

        $this->get('/admin/pengaturan')
            ->assertOk()
            ->assertSee('tersimpan otomatis')
            ->assertSee('Warna bebas di bawah baru tersimpan sesudah tombol Simpan Warna Aksen ditekan')
            ->assertSee('name="sesi_aksen"', false)
            ->assertSee('name="urutan_aksen"', false);
    }

    // --- C-r09: pesan kosong peta dashboard dua sebab ---

    public function test_peta_dashboard_pesan_kosong_menyebut_titik_lokasi(): void
    {
        $this->loginStaf();

        $this->get('/admin')
            ->assertOk()
            ->assertSee('laporan yang disembunyikan tidak ditampilkan di peta ini')
            ->assertSee('belum punya titik lokasi kecamatan/desa');
    }

    // --- Kontrak JS: C-r01 aksen basi, C-r05 gagal-baca,
    // C-r06 toast cap tampilan, C-r10 drawer/desa urutan ---

    public function test_kontrak_js_hunt30(): void
    {
        $admin = file_get_contents(public_path('js/admin.js'));
        $settings = file_get_contents(public_path('js/admin-settings.js'));
        $app = file_get_contents(public_path('js/app.js'));

        // C-r01/B-r10: respons basi sukses/409 tetap memperbarui
        // warna tersimpan terakhir; warna bebas menaikkan urutan.
        $this->assertStringContainsString('catatKonfirmasiBasi', $settings);
        $this->assertStringContainsString('hasil.status === 409', $settings);
        $this->assertStringContainsString('urutanTerkonfirmasi', $settings);
        $awalInput = strpos($settings, "input.addEventListener('input'");
        $this->assertNotFalse($awalInput);
        $this->assertStringContainsString('naikkanUrutan();', substr($settings, $awalInput, 400));

        // C-r05: gagal baca dibedakan dari gagal simpan, dua saklar.
        $this->assertStringContainsString('soundBacaGagal', $admin);
        $this->assertStringContainsString('reduceBacaGagal', $admin);
        $this->assertStringContainsString('pilihan tersimpan tidak terbaca di browser ini, memakai Nyala untuk sesi ini', $admin);
        $this->assertStringContainsString('Pilihan tersimpan tidak terbaca di browser ini — saklar mengikuti pengaturan sistem untuk sesi ini', $admin);
        // Gagal baca awal tidak lagi menyetel flag gagal simpan suara.
        $this->assertStringNotContainsString("catch (e) { soundSimpanGagal = true; }", $admin);

        // C-r06: cap hanya nilai tampil, jumlah terdeteksi utuh.
        $this->assertStringNotContainsString('toastPendatangJumlah = Math.min', $admin);
        $this->assertStringContainsString('tulisToastAntrean(Math.min(toastPendatangJumlah, count), count, true)', $admin);
        $this->assertStringContainsString('tulisToastAntrean(Math.min(toastPendatangJumlah, count), count)', $admin);

        // C-r10: nomor urut drawer (tutup ikut membatalkan) + desa.
        $this->assertStringContainsString('var urutanDrawer = 0;', $admin);
        $this->assertStringContainsString('var urutan = ++urutanDrawer;', $admin);
        $awalTutup = strpos($admin, 'function closeDetailDrawer()');
        $this->assertNotFalse($awalTutup);
        $this->assertStringContainsString('urutanDrawer += 1;', substr($admin, $awalTutup, 200));
        $this->assertStringContainsString('var urutanDesa = 0;', $app);
        $this->assertStringContainsString('var urutan = ++urutanDesa;', $app);
        $this->assertStringContainsString('urutan !== urutanDesa', $app);
    }
}
