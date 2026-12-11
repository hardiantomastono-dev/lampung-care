<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        // Seeder tidak lagi memberi kata sandi default — tes memakai kata
        // sandi yang diketahui dan hanya berlaku di database tes.
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make('admin123')]);
        $this->seedLookupData();
    }

    public function test_guest_ke_admin_redirect_ke_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_semua_route_admin_tamu_dialihkan_ke_login(): void
    {
        // Semua route admin ada di balik middleware 'auth' (routes/web.php).
        // Satu route saja yang lolos tanpa login sudah cukup untuk
        // membocorkan aksi admin — jadi kunci semuanya, bukan hanya dasbor.
        $report = $this->createReport();
        $story = \App\Models\Story::create([
            'title' => 'Cerita warga tentang jalan rusak',
            'body' => str_repeat('Isi cerita warga tentang jalan rusak di desa. ', 5),
            'author_name' => 'Warga',
            'published_at' => now(),
        ]);

        $routes = [
            ['GET', '/admin'],
            ['GET', '/admin/laporan/'.$report->id.'/ubah'],
            ['PUT', '/admin/laporan/'.$report->id],
            ['POST', '/admin/laporan/'.$report->id.'/setujui'],
            ['POST', '/admin/laporan/'.$report->id.'/tolak'],
            ['POST', '/admin/laporan/'.$report->id.'/foto'],
            ['GET', '/admin/cerita'],
            ['GET', '/admin/cerita/buat'],
            ['POST', '/admin/cerita'],
            ['GET', '/admin/cerita/'.$story->id.'/ubah'],
            ['PUT', '/admin/cerita/'.$story->id],
            ['DELETE', '/admin/cerita/'.$story->id],
            ['POST', '/admin/cerita/'.$story->id.'/terbit'],
            ['POST', '/admin/cerita/'.$story->id.'/tarik'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->call($method, $uri)->assertRedirect('/admin/login', $method.' '.$uri);
        }

        $this->assertGuest();
    }

    public function test_halaman_login_tampil_200(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('Masuk Admin');
    }

    public function test_halaman_login_menampilkan_pesan_session_error(): void
    {
        // Admin yang masuk lewat /masuk diarahkan ke sini dengan
        // session('error') (AuthController::login) — pesannya harus
        // tampil di halaman login admin, bukan hilang diam-diam.
        $this->withSession(['error' => 'Akun admin wajib masuk lewat halaman login admin (/admin/login).'])
            ->get('/admin/login')
            ->assertOk()
            ->assertSee('Akun admin wajib masuk lewat halaman login admin (/admin/login).');
    }

    public function test_login_salah_gagal_dengan_pesan_generik(): void
    {
        // CAPTCHA admin (kunci 'admin-masuk', 2026-12-06): tiap POST
        // butuh jawaban soal baru (sekali pakai) — lihat TestCase::
        // captchaJawaban(). Tanpa captcha, yang gagal adalah captcha,
        // bukan kredensialnya.
        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah-salah', 'captcha' => $this->captchaJawaban('/admin/login')])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_email_tidak_ada_pesan_sama_tidak_bocor_enumerasi(): void
    {
        $response = $this->post('/admin/login', ['email' => 'tidakada@lampungcare.local', 'password' => 'salah-salah', 'captcha' => $this->captchaJawaban('/admin/login')]);

        $response->assertSessionHasErrors('email');
        // Pesan generik yang sama untuk email tak dikenal & password salah.
        $this->assertSame(
            'Email atau kata sandi salah.',
            session('errors')->get('email')[0]
        );
        $this->assertGuest();
    }

    public function test_login_benar_masuk_dashboard_200(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'admin123', 'captcha' => $this->captchaJawaban('/admin/login')]))->assertRedirect('/admin');
        // Login admin memakai guard 'admin' (terpisah dari 'web') —
        // assertAuthenticated() tanpa argumen memeriksa guard 'web'.
        $this->assertAuthenticated('admin');

        $this->get('/admin')->assertOk()->assertSee('Dashboard Admin');
    }

    public function test_dashboard_admin_boleh_menampilkan_data_pelapor(): void
    {
        // Dasbor admin (di balik auth) memang menampilkan pelapor — ini by design,
        // berbeda dengan halaman publik yang wajib menyembunyikannya.
        $this->createReport(['reporter_name' => 'Budi Santoso']);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        $this->get('/admin')->assertOk()->assertSee('Budi Santoso');
    }

    public function test_dashboard_admin_menampilkan_wa_tersamar_bukan_nomor_lengkap(): void
    {
        // WA di dasbor admin HANYA boleh tampil tersamar ala Nia Cake
        // (0857****1324); nomor lengkap tidak boleh dirender di layar
        // mana pun — hanya dipakai di belakang layar untuk verifikasi
        // Riwayat Saya dan batas laporan per WA.
        $this->createReport(['reporter_wa' => '081234567890']);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        $this->get('/admin')->assertOk()
            ->assertSee('08123****67890')
            ->assertDontSee('081234567890');
    }

    public function test_dashboard_admin_menampilkan_anonim_untuk_laporan_tanpa_nama(): void
    {
        // Laporan anonim (nama/WA null): dasbor tidak boleh error dan
        // menampilkan 'Anonim', bukan sel kosong.
        $this->createReport(['reporter_name' => null, 'reporter_wa' => null]);
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');

        $this->get('/admin')->assertOk()->assertSee('Anonim');
    }

    public function test_logout_lalu_admin_redirect_login(): void
    {
        $this->actingAs(User::where('email', 'admin@lampungcare.local')->first(), 'admin');
        $this->get('/admin')->assertOk();

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest();

        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_login_admin_throttle_setelah_5_gagal(): void
    {
        for ($i = 0; $i < 5; $i++) {
            // Tiap percobaan butuh soal captcha BARU (sekali pakai).
            $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah', 'captcha' => $this->captchaJawaban('/admin/login')])
                ->assertSessionHasErrors('email');
        }

        // Percobaan ke-6 dalam 1 menit diblokir throttle: 429.
        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah'])
            ->assertStatus(429);
    }

    public function test_login_admin_tanpa_captcha_gagal(): void
    {
        // CAPTCHA admin (2026-12-06, disetujui user "pasang captcha"):
        // tanpa jawaban hitungan, login ditolak walau kredensial benar.
        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'admin123'])
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();
    }

    public function test_login_admin_captcha_salah_gagal_tanpa_mengunci(): void
    {
        // Jawaban hitungan salah: login ditolak dengan pesan captcha,
        // dan penghitung lockout TIDAK bertambah (captcha diperiksa
        // SEBELUM lockout) — 10 percobaan captcha-salah tidak boleh
        // mengunci email admin. Tiap percobaan memakai IP berbeda
        // supaya throttle per IP (5/menit) tidak ikut campur.
        for ($i = 1; $i <= 10; $i++) {
            $jawabanBenar = (int) $this->captchaJawaban('/admin/login');
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])
                ->post('/admin/login', [
                    'email' => 'admin@lampungcare.local',
                    'password' => 'salah-salah',
                    'captcha' => (string) ($jawabanBenar + 1),
                ])->assertSessionHasErrors('captcha');
        }

        // Sesudahnya login benar (dengan captcha benar) tetap bisa.
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'admin123', 'captcha' => $this->captchaJawaban('/admin/login')]))->assertRedirect('/admin');
        $this->assertAuthenticated('admin');
    }

    public function test_login_admin_dengan_remember_menyimpan_remember_token(): void
    {
        // Ingat saya diminta lagi user 10 Des 17:50 (gaya lama):
        // remember=1 menyimpan token + cookie recaller.
        $recaller = app('auth')->guard('admin')->getRecallerName();

        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'admin123', 'remember' => '1', 'captcha' => $this->captchaJawaban('/admin/login')]))->assertRedirect('/admin')
            ->assertCookie($recaller);
        $this->assertAuthenticated('admin');
        $this->assertNotNull(User::where('email', 'admin@lampungcare.local')->first()->remember_token);
    }

    public function test_halaman_login_admin_memiliki_checkbox_ingat_saya(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('Ingat saya')
            ->assertSee('name="remember"', false);
    }

    public function test_login_admin_email_huruf_besar_tetap_bisa(): void
    {
        // Normalisasi email (B1, ZIP #34): 'Admin@LampungCare.Local'
        // adalah akun yang sama dengan 'admin@lampungcare.local'.
        \Illuminate\Support\Facades\Mail::fake();
        $this->selesaikanBilaKodeMasuk($this->post('/admin/login', ['email' => 'Admin@LampungCare.Local', 'password' => 'admin123', 'captcha' => $this->captchaJawaban('/admin/login')]))->assertRedirect('/admin');
        $this->assertAuthenticated('admin');
    }

    public function test_login_admin_gagal_dicatat_di_log_tanpa_kata_sandi(): void
    {
        // OWASP #10 (ZIP #34): login gagal dicatat (email
        // ternormalisasi + IP + guard) TANPA kata sandi yang dicoba.
        Log::spy();

        $this->post('/admin/login', ['email' => 'admin@lampungcare.local', 'password' => 'salah-salah', 'captcha' => $this->captchaJawaban('/admin/login')])
            ->assertSessionHasErrors('email');

        Log::shouldHaveReceived('warning')->with(
            'Login admin gagal',
            \Mockery::on(fn ($ctx) => $ctx['email'] === 'admin@lampungcare.local' && $ctx['guard'] === 'admin' && ! array_key_exists('password', $ctx))
        );
    }
}
