<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminController;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Fitur baru 2026-12-05: auth publik warga (Tugas 1), Riwayat Saya
 * (Tugas 2), halaman /darurat + /bantuan (Tugas 3), toggle Laporan
 * Darurat tersimpan (Tugas 4), nav desktop 5 item (Tugas 5).
 * (Tugas 6 — jarak strip darurat — hanya CSS, dicek manual/visual.)
 */
class FiturAuthRiwayatDaruratTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        $this->seedLookupData();
        Storage::fake('public');
    }

    private function admin(): User
    {
        $admin = User::where('email', 'admin@lampungcare.local')->firstOrFail();
        $admin->password = Hash::make('admin123');
        $admin->save();

        return $admin->fresh();
    }

    private function buatWarga(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'warga@example.com',
            // Kata sandi kuat (Password::defaults) — dipakai login di
            // bawah; login hanya memeriksa hash, bukan aturan daftar.
            'password' => Hash::make('Rahasia123!@#'),
        ], $overrides));
    }

    // ------------------------------------------------------------------
    // Tugas 1 — Masuk / Daftar publik
    // ------------------------------------------------------------------

    public function test_halaman_masuk_tersendiri_gaya_admin(): void
    {
        // ZIP #106: halaman tersendiri gaya Masuk Admin, satu form
        // Masuk + tautan Daftar (bukan dua panel diagonal lagi).
        $this->get('/masuk')
            ->assertOk()
            ->assertSee('Masuk', false)
            ->assertSee('Belum punya akun?')
            ->assertSee('href="'.route('auth.register').'"', false)
            ->assertSee('action="'.route('auth.login.post').'"', false)
            ->assertDontSee('action="'.route('auth.register.post').'"', false)
            ->assertSee('lc-lock-card', false)
            ->assertDontSee('curved-shape', false)
            ->assertSee('js/auth-panel.js', false);
    }

    public function test_halaman_daftar_tampil_tersendiri(): void
    {
        $this->get('/daftar')
            ->assertOk()
            ->assertSee('Nama Lengkap')
            // WA kini WAJIB (2026-12-06): label "(opsional)" dihapus dari
            // formulir — jangan kembalikan.
            ->assertSee('Nomor WhatsApp')
            ->assertDontSee('Nomor WhatsApp (opsional)')
            ->assertSee('Ulangi Kata Sandi');
    }

    public function test_daftar_berhasil_role_warga_dan_ke_riwayat(): void
    {
        // Perilaku baru (2026-12-06): register sukses TIDAK auto-login
        // (anti-enumerasi email A17) — redirect ke /masuk dengan pesan
        // status; warga masuk sendiri lewat /masuk. Kata sandi harus
        // memenuhi Password::defaults() (min 12 + campuran).
        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            // CAPTCHA panel daftar (OWASP #3, ZIP #34, kunci 'daftar').
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])
            ->assertRedirectContains('/email/verifikasi')
            ->assertSessionHas('status', 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.');

        $this->assertGuest();
        $user = User::where('email', 'baru@example.com')->firstOrFail();
        $this->assertSame('warga', $user->role);
        $this->assertSame('081234567890', $user->whatsapp);
        $this->assertTrue(Hash::check('Rahasia123!@#', $user->password));
    }

    public function test_daftar_tidak_bisa_menyetel_role_admin_lewat_input(): void
    {
        $this->post('/daftar', [
            'name' => 'Penyusup',
            'email' => 'penyusup@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'role' => 'admin',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirectContains('/email/verifikasi');

        $this->assertGuest();
        $this->assertSame('warga', User::where('email', 'penyusup@example.com')->firstOrFail()->role);
    }

    public function test_daftar_gagal_email_duplikat_dan_password_pendek(): void
    {
        $this->buatWarga();

        // Email duplikat (anti-enumerasi A17): responsnya PERSIS sama
        // dengan daftar sukses — redirect ke /masuk, TANPA error
        // field email dan TANPA akun baru (tetap 1 warga).
        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'warga@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertRedirectContains('/email/verifikasi');
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'warga@example.com')->count());

        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru2@example.com',
            'whatsapp' => '081234567890',
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertSessionHasErrors('password');

        $this->post('/daftar', [
            'name' => 'Warga Baru',
            'email' => 'baru3@example.com',
            'whatsapp' => '081234567890',
            'password' => 'Rahasia123!@#',
            'password_confirmation' => 'beda12345',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ])->assertSessionHasErrors('password');
    }

    public function test_masuk_warga_ke_riwayat_admin_ke_dashboard(): void
    {
        $this->buatWarga();
        $this->admin(); // Seeder tidak memberi kata sandi default — setel di sini, khusus tes.

        // Login warga wajib lolos CAPTCHA hitung-hitungan (A33):
        // jawaban diambil dari soal di halaman /masuk (sekali pakai).
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'Rahasia123!@#',
            'captcha' => $this->captchaJawaban('/masuk'),
        ]))->assertRedirect('/');
        $this->assertAuthenticated();

        // Hunt 21 r05: keluar mendarat langsung di Masuk dengan
        // pesan keluar sendiri (tidak memantul lewat beranda).
        $this->post('/keluar')->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', 'Anda sudah keluar dari Lampung Care.');
        $this->assertGuest();

        $this->post('/masuk', [
            'email' => 'admin@lampungcare.local',
            'password' => 'admin123',
            'captcha' => $this->captchaJawaban('/masuk'),
        ])
            ->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_masuk_salah_pesan_generik_sama_tanpa_enumerasi(): void
    {
        $this->buatWarga();

        $this->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'salah-salah',
            'captcha' => $this->captchaJawaban('/masuk'),
        ])
            ->assertSessionHasErrors('email');
        $this->assertSame(
            'Email atau kata sandi salah.',
            session('errors')->get('email')[0]
        );
        $this->assertGuest();

        $this->post('/masuk', [
            'email' => 'tidakada@example.com',
            'password' => 'salah-salah',
            'captcha' => $this->captchaJawaban('/masuk'),
        ])
            ->assertSessionHasErrors('email');
        $this->assertSame(
            'Email atau kata sandi salah.',
            session('errors')->get('email')[0]
        );
        $this->assertGuest();
    }

    public function test_masuk_throttle_setelah_5_gagal(): void
    {
        for ($i = 0; $i < 5; $i++) {
            // Tiap percobaan butuh soal captcha BARU (sekali pakai).
            $this->post('/masuk', [
                'email' => 'warga@example.com',
                'password' => 'salah',
                'captcha' => $this->captchaJawaban('/masuk'),
            ])
                ->assertSessionHasErrors('email');
        }

        $this->post('/masuk', [
            'email' => 'warga@example.com',
            'password' => 'salah',
            'captcha' => $this->captchaJawaban('/masuk'),
        ])
            ->assertStatus(429);
    }

    public function test_warga_login_tidak_bisa_buka_admin_admin_bisa(): void
    {
        $warga = $this->buatWarga();

        $this->actingAs($warga)->get('/admin')->assertRedirect('/admin/login');
        $this->actingAs($warga)->get('/admin/laporan')->assertRedirect('/admin/login');
        $this->actingAs($warga)->get('/admin/pengaturan')->assertRedirect('/admin/login');

        $this->actingAs($this->admin(), 'admin')->get('/admin')->assertOk();
    }

    public function test_header_guest_masuk_warga_riwayat_saya(): void
    {
        $this->get('/')->assertSee('href="'.route('auth.login').'"', false);

        $this->actingAs($this->buatWarga())->get('/')
            ->assertSee('Riwayat Saya')
            ->assertSee('action="'.route('auth.logout').'"', false);
    }

    // ------------------------------------------------------------------
    // Tugas 2 — Riwayat Saya
    // ------------------------------------------------------------------

    public function test_riwayat_form_tampil_200(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/riwayat')
            ->assertOk()
            ->assertSee('Riwayat Saya')
            ->assertSee('Kode lacak')
            ->assertSee('Nomor WhatsApp');
    }

    public function test_riwayat_verifikasi_benar_tampil_laporan_dengan_wa_tersamar(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        // Kode huruf kecil + WA +62 tetap diterima (normalisasi).
        // Verifikasi Riwayat wajib lolos CAPTCHA (A33).
        $this->post('/riwayat', [
            'kode' => strtolower($report->tracking_code),
            'wa' => '+6281234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])
            ->assertRedirect('/riwayat/'.$report->tracking_code);

        $this->get('/riwayat/'.$report->tracking_code)
            ->assertOk()
            ->assertSee($report->title)
            ->assertSee('08123****67890')
            ->assertDontSee('081234567890')
            ->assertDontSee('Budi Santoso')
            ->assertDontSee('RT 03 RW 01');
    }

    public function test_riwayat_wa_salah_dan_kode_tidak_ada_pesan_generik_sama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        $waSalah = $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '089999999999',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ]);
        $waSalah->assertSessionHasErrors('kode');
        $this->assertSame(
            'Kode lacak atau nomor WhatsApp tidak cocok.',
            session('errors')->get('kode')[0]
        );

        $kodeTidakAda = $this->post('/riwayat', [
            'kode' => 'LC-XXXXXXXX',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ]);
        $kodeTidakAda->assertSessionHasErrors('kode');
        $this->assertSame(
            'Kode lacak atau nomor WhatsApp tidak cocok.',
            session('errors')->get('kode')[0]
        );

        // Tanpa verifikasi, halaman show mengarahkan kembali ke form.
        $this->get('/riwayat/'.$report->tracking_code)->assertRedirect('/riwayat');
    }

    public function test_riwayat_verifikasi_gagal_nomor_wa_tetap_terisi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        // WA salah: verifikasi gagal, tapi nomor WA tetap terisi di
        // form (onlyInput kode+wa) — warga tidak perlu mengetik ulang.
        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '089999999999',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertSessionHasErrors('kode');

        $this->get('/riwayat')
            ->assertOk()
            ->assertSee('value="089999999999"', false);
    }

    public function test_riwayat_wa_tidak_masuk_url(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['reporter_wa' => '081234567890']);

        $this->post('/riwayat', [
            'kode' => $report->tracking_code,
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])
            ->assertRedirect('/riwayat/'.$report->tracking_code);

        $this->assertStringNotContainsString('081234567890', $this->get('/riwayat/'.$report->tracking_code)->getContent());
    }

    public function test_lacak_tetap_publik_tanpa_wa_dan_taut_riwayat(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport();

        // H10-10(a): judul laporan baru_masuk disembunyikan di lacak —
        // yang tampil teks pengganti, bukan judulnya.
        $this->get('/lacak/'.$report->tracking_code)->assertOk()->assertDontSee($report->title)->assertSee(Report::TEKS_KONTEN_MENUNGGU_VERIFIKASI);
        $this->get('/lacak')->assertOk()->assertSee(route('riwayat.index'), false);
    }

    // ------------------------------------------------------------------
    // Tugas 4 — Toggle Laporan Darurat tersimpan
    // ------------------------------------------------------------------

    public function test_lapor_darurat_tersimpan_dengan_urgency_tinggi(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload(['is_darurat' => '1']));

        $report = Report::firstOrFail();
        $this->assertTrue((bool) $report->is_darurat);
        $this->assertSame('tinggi', $report->urgency);
    }

    public function test_lapor_tanpa_centang_bukan_darurat_urgency_sedang(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // Sejak 2026-12-06: laporan baru non-darurat disimpan urgency
        // 'sedang' (bukan NULL) supaya tidak tenggelam di urutan admin.
        $this->post('/lapor', $this->validPayload());

        $report = Report::firstOrFail();
        $this->assertFalse((bool) $report->is_darurat);
        $this->assertSame('sedang', $report->urgency);
    }

    public function test_lapor_darurat_tidak_bisa_menyelundupkan_status_atau_demo(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->post('/lapor', $this->validPayload([
            'is_darurat' => '1',
            'status' => 'selesai',
            'is_demo' => '1',
        ]));

        $report = Report::firstOrFail();
        $this->assertTrue((bool) $report->is_darurat);
        $this->assertSame('tinggi', $report->urgency);
        // Agen AI Tahap 2 (Langkah 4): status 'selesai' yang disuntik
        // penyerang TETAP diabaikan; status akhirnya menunggu_admin
        // karena agen yang memajukannya sesudah laporan tersimpan.
        $this->assertSame('menunggu_admin', $report->status);
        $this->assertFalse((bool) $report->is_demo);
    }

    public function test_daftar_publik_darurat_di_atas_meski_lebih_lama(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        // H10-10(a): judul laporan baru_masuk disembunyikan — kedua
        // fixture memakai status disetujui supaya judulnya tampil dan
        // urutannya (darurat di atas) bisa dibandingkan.
        $darurat = $this->createReport(['is_darurat' => true, 'title' => 'Laporan darurat yang lebih lama', 'status' => 'diteruskan']);
        $biasa = $this->createReport(['title' => 'Laporan biasa yang lebih baru', 'status' => 'diteruskan']);

        $html = $this->get('/permasalahan')->assertOk()->getContent();
        $this->assertLessThan(
            strpos($html, $biasa->title),
            strpos($html, $darurat->title)
        );
    }

    public function test_badge_darurat_tampil_di_detail_dan_lacak(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $report = $this->createReport(['is_darurat' => true]);

        $this->get('/permasalahan/'.$report->public_id)->assertOk()->assertSee('badge-darurat', false);
        $this->get('/lacak/'.$report->tracking_code)->assertOk()->assertSee('badge-darurat', false);
        $this->get('/permasalahan')->assertOk()->assertSee('badge-darurat', false);
    }

    public function test_admin_bisa_mengubah_flag_darurat(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $report = $this->createReport();

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'baru_masuk',
            'urgency' => 'rendah',
            'is_darurat' => '1',
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect(route('admin.dashboard'));

        $report = $report->fresh();
        $this->assertTrue((bool) $report->is_darurat);
        $this->assertSame('tinggi', $report->urgency);

        $this->put('/admin/laporan/'.$report->id, [
            'status' => 'baru_masuk',
            'urgency' => 'sedang',
            'is_darurat' => '0',
            'versi_laporan' => AdminController::versiLaporan($report->fresh()),
        ])->assertRedirect(route('admin.dashboard'));

        $report = $report->fresh();
        $this->assertFalse((bool) $report->is_darurat);
        $this->assertSame('sedang', $report->urgency);
    }

    // ------------------------------------------------------------------
    // Tugas 5 — Nav desktop 5 item (Cerita posisi ke-3, 2026-12-07)
    // ------------------------------------------------------------------

    public function test_nav_desktop_lima_item_cerita_posisi_ketiga(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $html = $this->get('/')->assertOk()->getContent();

        preg_match('/<div class="links">(.*?)<\/div>/s', $html, $m);
        $this->assertNotSame([], $m, 'Blok .links nav desktop tidak ditemukan.');
        $links = $m[1];

        foreach (['href="'.route('home').'"', 'href="'.route('reports.create').'"', 'href="'.route('stories.index').'"', 'href="'.route('track.index').'"', 'href="'.route('riwayat.index').'"'] as $href) {
            $this->assertStringContainsString($href, $links);
        }

        // Route map.index / solutions.index TIDAK ADA lagi (halaman
        // /peta + /solusi dihapus A31) — hanya Permasalahan + Tentang
        // yang tersisa di luar nav.
        foreach ([route('reports.index'), route('about.index')] as $url) {
            $this->assertStringNotContainsString('href="'.$url.'"', $links);
        }

        // Urutan nav desktop (keputusan user 2026-12-07): Beranda,
        // Lapor, Cerita, Lacak, Riwayat Saya — Cerita di posisi ke-3.
        $pos = [];
        foreach (['Beranda', 'Lapor', 'Cerita', 'Lacak', 'Riwayat Saya'] as $label) {
            $pos[$label] = strpos($links, $label);
            $this->assertNotFalse($pos[$label], "Label '{$label}' tidak ada di nav desktop.");
        }
        $this->assertLessThan($pos['Lapor'], $pos['Beranda']);
        $this->assertLessThan($pos['Cerita'], $pos['Lapor']);
        $this->assertLessThan($pos['Lacak'], $pos['Cerita']);
        $this->assertLessThan($pos['Riwayat Saya'], $pos['Lacak']);

        // Cerita aktif di halaman /cerita (routeIs stories.*).
        $htmlCerita = $this->get(route('stories.index'))->assertOk()->getContent();
        preg_match('/<div class="links">(.*?)<\/div>/s', $htmlCerita, $mc);
        $this->assertNotSame([], $mc, 'Blok .links nav desktop tidak ditemukan di /cerita.');
        $this->assertMatchesRegularExpression(
            '#<a href="'.preg_quote(route('stories.index'), '#').'"[^>]*class="[^"]*\bactive\b[^"]*"#',
            $mc[1],
            'Tautan Cerita seharusnya aktif di nav desktop halaman /cerita.'
        );

        // Footer hanya menautkan Tentang + Nomor Darurat (tautan lain
        // dibuang 6 Des); halaman yang dihapus TIDAK BOLEH ada lagi
        // tautannya di halaman mana pun.
        foreach ([route('about.index'), route('darurat.index')] as $url) {
            $this->assertStringContainsString('href="'.$url.'"', $html);
        }
        foreach (['/peta', '/solusi'] as $path) {
            $this->assertStringNotContainsString('href="'.url($path).'"', $html);
        }
    }

    public function test_nav_lapor_membuka_halaman_lapor_sendiri(): void
    {
        $this->masukSebagaiWarga(); // ZIP #104: website wajib masuk dulu
        $this->get('/lapor')
            ->assertOk()
            ->assertSee('Lapor Masalah')
            ->assertSee('name="is_darurat"', false)
            ->assertSee('name="reporter_wa"', false);
    }
}
