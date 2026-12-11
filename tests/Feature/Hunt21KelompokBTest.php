<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Hunt 21 kelompok B: M4 intended URL, M5 dua guard/ganti akun/
 * must_change/belum terverifikasi, M6 darurat tamu + koreksi email
 * staf + konfirmasi ejaan email, M8 sesi kedaluwarsa 401/POST,
 * r05 keluar/email tersamar/batal pending, r14 drawer+scroll,
 * r17 403 jujur, r24 menu tamu wajib masuk.
 */
class Hunt21KelompokBTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    private function warga(string $email = 'warga@contoh.id'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::SANDI),
        ]);
    }

    private function staf(string $email = 'staf@contoh.id', bool $super = false): User
    {
        return User::factory()->create([
            'name' => $super ? 'Admin Utama Uji' : 'Staf Uji',
            'email' => $email,
            'password' => Hash::make(self::SANDI),
            'role' => 'admin',
            'is_super_admin' => $super,
        ]);
    }

    private function kodeTerkirim(): string
    {
        $kode = null;
        Mail::assertSent(LoginVerificationCodeMail::class, function ($mail) use (&$kode) {
            $kode = $mail->kode;

            return true;
        });

        return (string) $kode;
    }

    /** POST kata sandi warga sampai langkah kode (belum ditebus). */
    private function mulaiMasukWarga(string $email = 'warga@contoh.id'): void
    {
        Mail::fake();
        $this->post('/masuk', [
            'email' => $email,
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/masuk', 'loginForm'),
        ])->assertRedirect(route('auth.login.code'));
    }

    private function mulaiMasukAdmin(string $email = 'staf@contoh.id'): void
    {
        // ZIP #106: admin masuk tanpa kode, langsung Dashboard.
        Mail::fake();
        $this->post('/admin/login', [
            'email' => $email,
            'password' => self::SANDI,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ])->assertRedirect(route('admin.dashboard'));
        Mail::assertNothingSent();
    }

    // ---------- M4 intended URL ----------

    public function test_m4_intended_hanya_path_query_dengan_guard_dan_cap_waktu(): void
    {
        $this->get('/permasalahan?q=jalan&kode=rahasia')
            ->assertRedirect(route('auth.login'))
            ->assertSessionHas('url.intended', '/permasalahan?q=jalan')
            ->assertSessionHas('url.intended_guard', 'web');
        $this->assertNotNull(session('url.intended_pada'));
    }

    public function test_m4_intended_api_foto_dan_kode_lacak_tidak_disimpan_apa_adanya(): void
    {
        $this->getJson('/api/peta/markers')->assertStatus(401);
        $this->assertNull(session('url.intended'));

        $this->get('/foto-laporan/ABCDEFGHIJKLMNOP')->assertRedirect(route('auth.login'));
        $this->assertNull(session('url.intended'));

        // URL berkode lacak rahasia dipetakan ke halaman induknya.
        $this->get('/riwayat/LC-ABCD1234')->assertRedirect(route('auth.login'));
        $this->assertSame('/riwayat', session('url.intended'));
    }

    public function test_m4_warga_tidak_mendarat_di_halaman_admin_dan_sebaliknya(): void
    {
        $this->warga();
        $this->staf();

        // Tamu membuka halaman admin (intended admin), lalu masuk warga.
        $this->get('/admin/laporan')->assertRedirect('/admin/login');
        $this->mulaiMasukWarga();
        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web'])
            ->assertRedirect(route('home'));

        $this->post('/keluar');

        // Tamu membuka halaman publik, lalu masuk admin: intended
        // halaman publik dibuang, mendarat di Dashboard.
        $this->get('/lacak')->assertRedirect(route('auth.login'));
        $this->mulaiMasukAdmin();
    }

    public function test_m4_intended_basi_dibuang(): void
    {
        $this->warga();

        $this->withSession([
            'url.intended' => '/lacak',
            'url.intended_guard' => 'web',
            'url.intended_pada' => now()->subMinutes(31)->timestamp,
        ]);
        $this->mulaiMasukWarga();
        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web'])
            ->assertRedirect(route('home'));
    }

    public function test_m4_intended_tidak_ditimpa_saat_pending_berjalan(): void
    {
        $this->warga();

        $this->get('/lacak')->assertRedirect(route('auth.login'));
        $this->mulaiMasukWarga();

        // Klik logo/beranda saat menunggu kode tidak menimpa intended.
        $this->get('/')->assertRedirect(route('auth.login'));
        $this->assertSame('/lacak', session('url.intended'));

        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web'])
            ->assertRedirect('/lacak');
    }

    // ---------- M5 dua guard / ganti akun / kelayakan ----------

    public function test_m5_ganti_akun_tanpa_keluar_membersihkan_jejak_akun_lama(): void
    {
        $a = $this->warga('a@contoh.id');
        $b = $this->warga('b@contoh.id');
        Mail::fake();

        $this->actingAs($a)->withSession([
            'riwayat_verified:LC-ABCD1234' => true,
            'riwayat_verified_at:LC-ABCD1234' => now()->timestamp,
            'lacak_verified:LC-ABCD1234' => true,
            'laporan_berhasil' => ['ref' => ['kode' => 'LC-ABCD1234']],
            'captcha_soal:masuk' => '2 + 3',
            'captcha_hash:masuk' => Hash::make('5'),
            'captcha_kadaluarsa:masuk' => now()->addMinutes(5)->timestamp,
        ])->post('/masuk', [
            'email' => 'b@contoh.id',
            'password' => self::SANDI,
            'captcha' => '5',
        ])->assertRedirect(route('auth.login.code'));

        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web'])
            ->assertRedirect(route('home'))
            ->assertSessionMissing('riwayat_verified:LC-ABCD1234')
            ->assertSessionMissing('lacak_verified:LC-ABCD1234')
            ->assertSessionMissing('laporan_berhasil');
        $this->assertAuthenticatedAs($b);
    }

    public function test_m5_login_warga_membersihkan_guard_admin_lama(): void
    {
        $staf = $this->staf();
        $warga = $this->warga();

        $this->actingAs($staf, 'admin');
        $this->mulaiMasukWarga();
        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web']);

        $this->assertAuthenticatedAs($warga, 'web');
        // ZIP #130: sesi dashboard tidak ikut keluar.
        $this->assertAuthenticatedAs($staf, 'admin');
    }

    public function test_m5_layout_publik_mengenal_guard_admin(): void
    {
        $staf = $this->staf();

        // ZIP #130: website tanpa tombol Dashboard.
        $this->actingAs($staf, 'admin')->get('/')
            ->assertOk()
            ->assertDontSee('Staf Uji')
            ->assertDontSee('· Dashboard')
            ->assertSee('Masuk')
            ->assertDontSee('action="'.route('admin.logout').'"', false)
            ->assertDontSee('wajib masuk');
    }

    public function test_m5_must_change_diarahkan_ke_pengaturan_dari_publik(): void
    {
        $staf = $this->staf();
        $staf->must_change_password = true;
        $staf->save();

        $this->actingAs($staf, 'admin')->get('/')
            ->assertRedirect(route('admin.settings'));
        $this->actingAs($staf, 'admin')->get('/lapor')
            ->assertRedirect(route('admin.settings'));
        $this->actingAs($staf, 'admin')->get('/masuk')
            ->assertRedirect(route('admin.settings'));
        $this->actingAs($staf, 'admin')->post('/lapor', [])
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('error', fn ($p) => str_contains($p, 'belum tersimpan'));

        // Nomor Darurat tetap terbuka (nomor publik, M6).
        $this->actingAs($staf, 'admin')->get('/darurat')->assertOk();
    }

    public function test_m5_sesi_belum_terverifikasi_tidak_bisa_pakai_situs_publik(): void
    {
        $warga = User::factory()->unverified()->create();

        $this->actingAs($warga)->get('/')
            ->assertRedirect(route('verification.notice'));
        $this->actingAs($warga)->post('/lapor', [])
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($p) => str_contains($p, 'belum tersimpan'));
        $this->actingAs($warga)->getJson('/api/peta/markers')->assertStatus(401);
    }

    // ---------- M6 darurat / koreksi email / ejaan ----------

    public function test_m6_darurat_dibuka_tamu_dan_menu_tanpa_tanda(): void
    {
        $this->get('/darurat')->assertOk()->assertSee('112');
    }

    public function test_m6_admin_utama_bisa_koreksi_email_staf_dengan_audit(): void
    {
        $utama = $this->staf('utama@contoh.id', true);
        $staf = $this->staf('salah@contoh.id');

        $this->actingAs($utama, 'admin')
            ->put(route('admin.admins.email', $staf), [
                'email' => 'Benar@Contoh.id',
                'current_password' => self::SANDI,
            ])
            ->assertRedirect(route('admin.admins.index'))
            ->assertSessionHas('success');

        $staf->refresh();
        $this->assertSame('benar@contoh.id', $staf->email);
        $this->assertNotNull($staf->email_verified_at);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $utama->id,
            'aksi' => 'koreksi_email_admin',
        ]);
        $this->assertSame('Koreksi Email Admin', AdminAuditLog::labelAksi('koreksi_email_admin'));
    }

    public function test_m6_koreksi_email_wajib_kata_sandi_dan_khusus_admin_utama(): void
    {
        $utama = $this->staf('utama@contoh.id', true);
        $staf = $this->staf('salah@contoh.id');
        $lain = $this->staf('lain@contoh.id');

        // Kata sandi konfirmasi salah: email tidak berubah.
        $this->actingAs($utama, 'admin')
            ->put(route('admin.admins.email', $staf), [
                'email' => 'baru@contoh.id',
                'current_password' => 'salah-total',
            ])->assertSessionHasErrors('current_password');
        $this->assertSame('salah@contoh.id', $staf->fresh()->email);

        // Email duplikat ditolak.
        $this->actingAs($utama, 'admin')
            ->put(route('admin.admins.email', $staf), [
                'email' => 'lain@contoh.id',
                'current_password' => self::SANDI,
            ])->assertSessionHasErrors('email');

        $this->assertSame('salah@contoh.id', $staf->fresh()->email);
    }

    public function test_m6_koreksi_email_staf_biasa_ditolak_403(): void
    {
        $staf = $this->staf('salah@contoh.id');
        $lain = $this->staf('lain@contoh.id');

        $this->actingAs($lain, 'admin')
            ->put(route('admin.admins.email', $staf), [
                'email' => 'baru@contoh.id',
                'current_password' => self::SANDI,
            ])->assertForbidden();
        $this->assertSame('salah@contoh.id', $staf->fresh()->email);
    }

    public function test_m6_konfirmasi_ejaan_email_daftar_dan_verifikasi(): void
    {
        $this->get('/daftar')->assertOk()
            ->assertSee('Periksa ejaan email Anda');

        $this->withSession(['email_verifikasi_prefill' => 'salah@contoh.id'])
            ->get('/email/verifikasi')->assertOk()
            ->assertSee('salah@contoh.id')
            ->assertSee('daftar ulang dengan email yang benar');

        // Prosedur pemulihan SMTP tertulis di repo.
        $this->assertFileExists(base_path('docs/PEMULIHAN-SMTP.md'));
    }

    // ---------- M8 sesi kedaluwarsa ----------

    public function test_m8_api_json_dibalas_401_json_bukan_html_masuk(): void
    {
        $this->getJson('/api/peta/markers')
            ->assertStatus(401)
            ->assertJsonStructure(['message', 'login_url'])
            ->assertJsonPath('login_url', fn ($u) => str_contains($u, 'sesi=habis'));
        $kecamatan = \App\Models\District::create(['name' => 'Kecamatan Uji']);
        $this->getJson('/api/desa/'.$kecamatan->id)->assertStatus(401);

        // JS peta/desa mengenali 401 -> Masuk pesan sesi habis.
        $this->assertStringContainsString('401', file_get_contents(public_path('js/preview-map.js')));
        $this->assertStringContainsString('sesi=habis', file_get_contents(public_path('js/preview-map.js')));
        $this->assertStringContainsString('401', file_get_contents(public_path('js/app.js')));
        $this->assertStringContainsString('sesi=habis', file_get_contents(public_path('js/app.js')));

        // Halaman Masuk menampilkan pesan sesi habis.
        $this->get('/masuk?sesi=habis')->assertOk()
            ->assertSee('Sesi Anda sudah berakhir');
    }

    public function test_m8_post_tertolak_gerbang_pesan_belum_tersimpan_dan_intended_form(): void
    {
        $this->warga();

        $this->post('/lapor', ['title' => 'Uji'])
            ->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', fn ($p) => str_contains($p, 'belum tersimpan'))
            ->assertSessionHas('url.intended', '/lapor');

        // Sesudah masuk berkode kembali ke form lapor.
        $this->mulaiMasukWarga();
        $this->post('/masuk/kode', ['kode' => $this->kodeTerkirim(), 'guard' => 'web'])
            ->assertRedirect('/lapor');
    }

    // ---------- r05 keluar / tersamar / batal ----------

    public function test_r05_keluar_tidak_memantul_dan_status_tidak_ditimpa(): void
    {
        $warga = $this->warga();
        $this->actingAs($warga)->post('/keluar')
            ->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', 'Anda sudah keluar dari Lampung Care.');

        $staf = $this->staf();
        $this->actingAs($staf, 'admin')->post('/admin/logout')
            ->assertRedirect(route('admin.login'))
            ->assertSessionHas('status', 'Anda sudah keluar dari Dashboard Admin.');
    }

    public function test_r05_halaman_kode_email_tersamar_dan_pending_bisa_dibatalkan(): void
    {
        $this->warga();
        $this->mulaiMasukWarga();
        $kode = $this->kodeTerkirim();

        $this->get('/masuk/kode')->assertOk()
            ->assertSee('w***@contoh.id')
            ->assertDontSee('warga@contoh.id')
            ->assertSee('Batalkan proses masuk');

        $this->post('/masuk/kode/batal', ['guard' => 'web'])
            ->assertRedirect(route('auth.login'))
            ->assertSessionHas('status', 'Proses masuk dibatalkan.');

        // Pending hilang: halaman kode dan penebusan kode ditolak.
        $this->get('/masuk/kode')->assertRedirect(route('auth.login'));
        $this->post('/masuk/kode', ['kode' => $kode, 'guard' => 'web'])
            ->assertRedirect(route('auth.login'));
        $this->assertGuest();
    }

    // ---------- r14 drawer + scroll ----------

    public function test_r14_drawer_kunci_scroll_dan_scroll_sidebar_per_akun(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('/body\.lc-nav-open\s*\{\s*overflow:\s*hidden/', $css);

        $js = file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString("lc-sidebar-scroll:' + sidebarAdminId", $js);
        $this->assertStringContainsString('data-admin-id', $js);

        $staf = $this->staf();
        $this->actingAs($staf, 'admin')->get('/admin')
            ->assertOk()
            ->assertSee('data-admin-id="'.$staf->id.'"', false);
    }

    // ---------- r17 403 jujur ----------

    public function test_r17_warga_buka_admin_ke_masuk_admin(): void
    {
        // ZIP #129: dashboard terpisah — warga diarahkan Masuk Admin.
        $warga = $this->warga();

        $this->actingAs($warga)->get('/admin')
            ->assertRedirect('/admin/login');
    }

    // ---------- r24 menu tamu ----------

    public function test_r24_menu_tamu_tandai_wajib_masuk(): void
    {
        $this->get('/darurat')->assertOk()
            ->assertSee('wajib masuk');

        $warga = $this->warga();
        $this->actingAs($warga)->get('/')->assertOk()
            ->assertDontSee('wajib masuk');
    }
}
