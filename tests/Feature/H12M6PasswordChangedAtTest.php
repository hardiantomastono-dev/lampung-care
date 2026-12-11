<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Penanda tahan-rotasi pencabutan sesi admin (H12-M6 pilihan C
 * bagian (b), keputusan user 7 Des 2026): `password_changed_at`
 * (hook saving User) + stempel login sesi (`admin_login_at`,
 * ditulis AdminAuthController) — EnsureAdmin menolak sesi yang
 * dibuat sebelum kata sandi terakhir diganti.
 *
 * Yang dikunci:
 * - hook mencatat waktu saat kata sandi berubah;
 * - sesi lama ditolak sesudah ganti kata sandi;
 * - sesi baru sesudah ganti kata sandi diterima;
 * - user tanpa penanda (null, baris lama) tetap bisa login.
 */
class H12M6PasswordChangedAtTest extends TestCase
{
    use RefreshDatabase;

    private const SANDI = 'admin123';

    private const SANDI_BARU = 'BaruKuat123!x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WilayahSeeder::class, CategorySeeder::class, AdminSeeder::class]);
        // Seeder tidak memberi kata sandi yang diketahui tes — setel
        // di sini (hook saving ikut mencatat password_changed_at).
        User::where('email', 'admin@lampungcare.local')->first()
            ->update(['password' => Hash::make(self::SANDI)]);
    }

    private function masukAdmin(string $password = self::SANDI)
    {
        \Illuminate\Support\Facades\Mail::fake();

        return $this->selesaikanBilaKodeMasuk($this->post('/admin/login', [
            'email' => 'admin@lampungcare.local',
            'password' => $password,
            'captcha' => $this->captchaJawaban('/admin/login'),
        ]));
    }

    private function admin(): User
    {
        return User::where('email', 'admin@lampungcare.local')->firstOrFail();
    }

    public function test_hook_mencatat_waktu_saat_kata_sandi_berubah(): void
    {
        $this->assertNotNull($this->admin()->password_changed_at);

        // Mundurkan penanda lewat query builder (tanpa event model),
        // lalu ganti kata sandi lewat model — hook harus memajukannya.
        DB::table('users')->where('id', $this->admin()->id)
            ->update(['password_changed_at' => now()->subHour()]);

        $admin = $this->admin();
        $admin->password = Hash::make(self::SANDI_BARU);
        $admin->save();

        $this->assertNotNull($admin->fresh()->password_changed_at);
        $this->assertTrue($admin->fresh()->password_changed_at->gt(now()->subMinute()));
    }

    public function test_sesi_lama_ditolak_setelah_ganti_kata_sandi(): void
    {
        $this->masukAdmin()->assertRedirect(route('admin.dashboard'));
        $this->get('/admin')->assertOk();

        // Jeda 2 detik: kedua stempel berpresisi DETIK dan EnsureAdmin
        // memakai < — tanpa jeda, ganti kata sandi bisa jatuh di detik
        // yang sama dengan login sehingga sesi (benar) masih diterima.
        sleep(2);

        // Ganti kata sandi (jalur model — hook yang sama dipakai
        // AdminController::updatePassword lewat $admin->update()).
        $admin = $this->admin();
        $admin->password = Hash::make(self::SANDI_BARU);
        $admin->save();

        // Guard men-cache user di memori antar-request dalam satu tes
        // (artefak harness — di produksi tiap request proses baru dan
        // guard selalu baca fresh dari DB): paksa guard dibuat ulang
        // supaya request berikut memuat password_changed_at terbaru.
        $this->app['auth']->forgetGuards();

        $this->get('/admin')->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }

    public function test_sesi_baru_setelah_ganti_kata_sandi_diterima(): void
    {
        // Ganti kata sandi DULU (seolah sudah lama berlalu), lalu login.
        $admin = $this->admin();
        $admin->password = Hash::make(self::SANDI_BARU);
        $admin->save();

        // Mundurkan penanda 5 menit supaya stempel login baru PASTI
        // lebih baru dari penanda (kedua stempel berpresisi detik;
        // tanpa ini, login dalam detik yang sama dengan ganti kata
        // sandi masih diterima karena EnsureAdmin memakai < — benar
        // secara keamanan, tapi tes ini ingin mengunci jalur
        // "sesi baru diterima" secara eksplisit).
        DB::table('users')->where('id', $admin->id)
            ->update(['password_changed_at' => now()->subMinutes(5)]);

        $this->masukAdmin(self::SANDI_BARU)->assertRedirect(route('admin.dashboard'));
        $this->get('/admin')->assertOk();
    }

    public function test_admin_tanpa_penanda_tetap_bisa_login(): void
    {
        // Baris lama (sebelum migrasi): password_changed_at null —
        // kompatibel mundur, tidak ada logout massal saat deploy.
        DB::table('users')->where('id', $this->admin()->id)
            ->update(['password_changed_at' => null]);

        $this->masukAdmin()->assertRedirect(route('admin.dashboard'));
        $this->get('/admin')->assertOk();
    }

    public function test_sesi_in_memory_actingas_tidak_ditolak(): void
    {
        // actingAs menulis user ke guard in-memory TANPA kunci
        // login_admin_* di sesi — tidak ada sesi nyata yang bisa
        // dicabut, jadi EnsureAdmin tidak menolaknya. Pola ini dipakai
        // luas di suite tes (dasbor, laporan, cerita) dan di produksi
        // tidak terjadi (auth admin selalu berasal dari sesi).
        $this->assertNotNull($this->admin()->password_changed_at);

        $this->be($this->admin(), 'admin');

        $this->get('/admin')->assertOk();
    }

    public function test_sesi_nyata_tanpa_stempel_login_ditolak_bila_penanda_terisi(): void
    {
        // Sesi login NYATA dari sebelum fitur ini (kunci login_admin_*
        // ada, admin_login_at tidak ada) + penanda terisi = tolak.
        // Disimulasikan dengan login sungguhan lalu menghapus stempel
        // dari sesi (withSession menimpa nilai di store sesi tes).
        $this->assertNotNull($this->admin()->password_changed_at);

        $this->masukAdmin()->assertRedirect(route('admin.dashboard'));

        $this->withSession(['admin_login_at' => null])
            ->get('/admin')->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }
}
