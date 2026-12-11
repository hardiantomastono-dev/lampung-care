<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Services\KodeMasukService;
use App\Services\PhotoStorage;
use Database\Seeders\CategorySeeder;
use Database\Seeders\WilayahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\Concerns\MakesReports;
use Tests\TestCase;

/**
 * Hunt 23 pekerja KEAMANAN/AUTH (ZIP #111): A-S1=B-S4 reklaim memakai
 * reservasi jeda+kuota kirim-ulang, A-r03 pengembalian slot bercap
 * waktu, A-r04=B-r9 reservasi lockout Riwayat/Lacak, B-r8 pesan
 * "sistem sibuk" untuk LockTimeoutException login, B-r10 foto reklaim
 * dihapus sesudah commit, B-r2 intended must_change (a/b/c), dan
 * A-S2=B-S5 lockForUpdate baris user reklaim + baris kode sekali-pakai
 * (no-op di SQLite — dibuktikan alur verifikasi/reklaim tetap jalan).
 */
class Hunt23KeamananTest extends TestCase
{
    use MakesReports, RefreshDatabase;

    private const SANDI = 'KataSandi-Kuat-123!';

    private const SANDI_LAMA_REKLAIM = 'SandiLama#2026Kuat';

    protected function setUp(): void
    {
        parent::setUp();
        config(['otp.timing_delay_ms' => 0]);
    }

    private function warga(array $tambahan = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'warga@contoh.id',
            'password' => Hash::make(self::SANDI),
        ], $tambahan));
    }

    private function admin(bool $wajibGantiSandi = false): User
    {
        $admin = User::factory()->create([
            'email' => 'admin@contoh.id',
            'password' => Hash::make(self::SANDI),
        ]);
        $admin->role = 'admin';
        $admin->is_super_admin = true;
        $admin->must_change_password = $wajibGantiSandi;
        $admin->save();

        return $admin;
    }

    /** Akun belum terverifikasi berumur >7 hari (layak direklaim),
     * lengkap dengan kode verifikasi lama yang masih hidup. */
    private function akunLayakReklaim(string $email = 'direklaim@contoh.id'): User
    {
        $akun = User::factory()->unverified()->create([
            'name' => 'Pendaftar Pertama',
            'email' => $email,
            'password' => Hash::make(self::SANDI_LAMA_REKLAIM),
        ]);
        $akun->whatsapp = '081300011122';
        $akun->created_at = now()->subDays(8);
        $akun->save();

        EmailVerificationCode::create([
            'email' => $email,
            'code_hash' => Hash::make('111111'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        return $akun;
    }

    private function daftarUlang(string $email, string $nama = 'Pemilik Email')
    {
        return $this->post('/daftar', [
            'name' => $nama,
            'email' => $email,
            'whatsapp' => '081298765432',
            'password' => 'KataSandi#2026Kuat',
            'password_confirmation' => 'KataSandi#2026Kuat',
            'captcha' => $this->captchaJawaban('/daftar', 'registerForm'),
        ]);
    }

    private function assertReklaimDilewatiUtuh(User $akun): void
    {
        $segar = $akun->fresh();
        $this->assertSame('Pendaftar Pertama', $segar->name);
        $this->assertTrue(Hash::check(self::SANDI_LAMA_REKLAIM, $segar->password));
        $this->assertSame('081300011122', $segar->whatsapp);
        // Kode lama TIDAK dihapus.
        $kode = EmailVerificationCode::where('email', $akun->email)->first();
        $this->assertNotNull($kode);
        $this->assertTrue(Hash::check('111111', $kode->code_hash));
        Mail::assertNothingSent();
    }

    // ---------- A-S1 = B-S4: reklaim memakai jeda + kuota kirim-ulang ----------

    public function test_s1_reklaim_jeda_aktif_dilewati_diam_diam_anti_enumerasi(): void
    {
        Mail::fake();
        $akun = $this->akunLayakReklaim();

        // Jeda kirim-ulang 60 detik sedang aktif untuk email ini.
        RateLimiter::hit('verifikasi-kirim-ulang-jeda:'.$akun->email, 60);
        RateLimiter::hit('verifikasi-kirim-ulang-global:'.$akun->email, 3600);

        $this->daftarUlang($akun->email)
            ->assertRedirect(route('verification.notice'))
            // Respons anti-enumerasi persis cabang pendaftaran sukses.
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim'));

        $this->assertReklaimDilewatiUtuh($akun);
    }

    public function test_s1_reklaim_kuota_habis_dilewati_diam_diam_anti_enumerasi(): void
    {
        Mail::fake();
        $akun = $this->akunLayakReklaim();

        // Kuota 10/jam per email sudah habis (tanpa jeda aktif).
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit('verifikasi-kirim-ulang-global:'.$akun->email, 3600);
        }

        $this->daftarUlang($akun->email)
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim'));

        $this->assertReklaimDilewatiUtuh($akun);
    }

    public function test_s1_reklaim_sukses_memakai_slot_dan_reklaim_kedua_tertahan_jeda(): void
    {
        Mail::fake();
        $akun = $this->akunLayakReklaim();

        $this->daftarUlang($akun->email)
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Pendaftaran berhasil. Kode verifikasi 6 digit telah dikirim'));

        $this->assertSame('Pemilik Email', $akun->fresh()->name);
        Mail::assertSent(EmailVerificationCodeMail::class);
        // Slot jeda + kuota yang sama dengan kirim-ulang terhitung.
        $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$akun->email));
        $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$akun->email));

        // Reklaim kedua seketika (ping-pong penyerang) tertahan jeda:
        // nama/sandi hasil reklaim pertama tidak ditimpa lagi.
        $this->daftarUlang($akun->email, 'Penyerang Kedua')
            ->assertRedirect(route('verification.notice'));

        $segar = $akun->fresh();
        $this->assertSame('Pemilik Email', $segar->name);
        $this->assertTrue(Hash::check('KataSandi#2026Kuat', $segar->password));
        Mail::assertSentCount(1);
    }

    // ---------- A-r03: pengembalian slot basi tidak menghapus jeda baru ----------

    public function test_r03_slot_verifikasi_basi_tidak_menghapus_jeda_dan_kuota_berikutnya(): void
    {
        $akun = User::factory()->unverified()->create(['email' => 'belum@contoh.id']);

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($akun) {
            // SMTP lambat >60 detik lalu gagal: jeda reservasi kita
            // sudah kedaluwarsa dan kiriman berikutnya sudah
            // mereservasi jeda + kuota barunya sendiri.
            Carbon::setTestNow(now()->addSeconds(61));
            RateLimiter::hit('verifikasi-kirim-ulang-jeda:'.$akun->email, 60);
            RateLimiter::hit('verifikasi-kirim-ulang-global:'.$akun->email, 3600);
            throw new \RuntimeException('SMTP down');
        });
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        try {
            $this->post('/email/kirim-ulang-verifikasi', ['email' => $akun->email])
                ->assertRedirect('/email/verifikasi');

            // Jeda + kuota kiriman berikutnya utuh (tidak ter-decrement
            // oleh pengembalian slot basi kita).
            $this->assertSame(1, RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$akun->email));
            $this->assertSame(2, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$akun->email));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_r03_slot_kode_masuk_basi_tidak_menghapus_jeda_dan_kuota_berikutnya(): void
    {
        $warga = $this->warga();

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($warga) {
            Carbon::setTestNow(now()->addSeconds(61));
            RateLimiter::hit('kode-masuk-kirim-ulang-jeda:'.$warga->email, 60);
            RateLimiter::hit('kode-masuk-kirim-ulang-global:'.$warga->email, 3600);
            throw new \RuntimeException('SMTP down');
        });
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        try {
            $hasil = app(KodeMasukService::class)->kirimDenganHasil($warga, true);

            $this->assertSame(KodeMasukService::HASIL_GAGAL, $hasil);
            $this->assertSame(1, RateLimiter::attempts('kode-masuk-kirim-ulang-jeda:'.$warga->email));
            $this->assertSame(2, RateLimiter::attempts('kode-masuk-kirim-ulang-global:'.$warga->email));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_r03_slot_dikembalikan_bila_masih_dalam_jendela_jeda(): void
    {
        $akun = User::factory()->unverified()->create(['email' => 'belum@contoh.id']);

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));
        Mail::shouldReceive('to')->andReturn($pending);
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');

        $this->post('/email/kirim-ulang-verifikasi', ['email' => $akun->email])
            ->assertRedirect('/email/verifikasi');

        // Gagal cepat (<60 detik): slot kembali seperti Hunt 22 M1.
        $this->assertSame(0, RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$akun->email));
        $this->assertSame(0, RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$akun->email));
    }

    // ---------- A-r04 = B-r9: reservasi lockout Riwayat / Lacak ----------

    private function kunciRiwayat(string $kode, string $ip): array
    {
        $ipHash = hash_hmac('sha256', $ip, (string) config('app.key'));

        return [
            'riwayat-kode:'.$kode.'|'.$ipHash,
            'riwayat-kunci:'.$kode.'|'.$ipHash,
        ];
    }

    private function kunciLacak(string $kode, string $ip): array
    {
        $ipHash = hash_hmac('sha256', $ip, (string) config('app.key'));

        return [
            'lacak-kode:'.$kode.'|'.$ipHash,
            'lacak-kunci:'.$kode.'|'.$ipHash,
        ];
    }

    public function test_r04_reservasi_riwayat_anggaran_penuh_tidak_mengevaluasi_wa_benar(): void
    {
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        $this->masukSebagaiWarga();
        $laporan = $this->createReport([
            'tracking_code' => 'LC-ABCD1234',
            'reporter_wa' => '081234567890',
        ]);
        $ip = '203.0.113.50';
        [$penghitung, $kunci] = $this->kunciRiwayat('LC-ABCD1234', $ip);

        // Anggaran 5 sudah penuh oleh reservasi gelombang paralel:
        // WA yang BENAR pun tidak dievaluasi.
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($penghitung, 900);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/riwayat', [
            'kode' => 'LC-ABCD1234',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertFalse((bool) session('riwayat_verified:LC-ABCD1234'));

        // Lima kegagalan yang dievaluasi mengenakan kunci 15 menit;
        // percobaan berikutnya (WA benar) ditolak lockout.
        RateLimiter::clear($penghitung);
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/riwayat', [
                'kode' => 'LC-ABCD1234',
                'wa' => '081200011122',
                'captcha' => $this->captchaJawaban('/riwayat'),
            ])->assertSessionHasErrors(['kode' => 'Kode lacak atau nomor WhatsApp tidak cocok.']);
        }
        $this->assertTrue(RateLimiter::tooManyAttempts($kunci, 1));
        $this->assertSame(0, RateLimiter::attempts($penghitung));

        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/riwayat', [
            'kode' => 'LC-ABCD1234',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertSessionHasErrors(['kode' => 'Terlalu banyak percobaan verifikasi yang gagal. Coba lagi setelah 15 menit.']);
        $this->assertSame($laporan->tracking_code, 'LC-ABCD1234');
    }

    public function test_r04_riwayat_benar_pada_slot_terakhir_lolos_dan_membersihkan(): void
    {
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        $this->masukSebagaiWarga();
        $this->createReport([
            'tracking_code' => 'LC-ABCD1234',
            'reporter_wa' => '081234567890',
        ]);
        $ip = '203.0.113.51';
        [$penghitung, $kunci] = $this->kunciRiwayat('LC-ABCD1234', $ip);

        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit($penghitung, 900);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/riwayat', [
            'kode' => 'LC-ABCD1234',
            'wa' => '081234567890',
            'captcha' => $this->captchaJawaban('/riwayat'),
        ])->assertRedirect(route('riwayat.show', ['kode' => 'LC-ABCD1234']));

        $this->assertSame(0, RateLimiter::attempts($penghitung));
        $this->assertFalse(RateLimiter::tooManyAttempts($kunci, 1));
    }

    public function test_r04_reservasi_lacak_anggaran_penuh_dan_kunci_sesudah_lima_gagal(): void
    {
        $this->seed([WilayahSeeder::class, CategorySeeder::class]);
        $this->seedLookupData();
        $this->masukSebagaiWarga();
        $this->createReport(['tracking_code' => 'LC-ABCD1234']);
        $ip = '203.0.113.52';
        [$penghitung, $kunci] = $this->kunciLacak('LC-ABCD1234', $ip);

        // Anggaran penuh oleh reservasi paralel: kode benar tidak
        // dievaluasi (429 generik, bukan halaman lacak).
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit($penghitung, 900);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/lacak/LC-ABCD1234')
            ->assertStatus(429)
            ->assertSee('Terlalu banyak percobaan lacak');

        // Sesudah anggaran bersih, kode benar tampil dan penghitung
        // reservasi sukses ikut bersih.
        RateLimiter::clear($penghitung);
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/lacak/LC-ABCD1234')
            ->assertOk();
        $this->assertSame(0, RateLimiter::attempts($penghitung));

        // Lima tebakan kode salah mengenakan kunci 15 menit.
        [$penghitungSalah, $kunciSalah] = $this->kunciLacak('LC-XXXX9999', $ip);
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->get('/lacak/LC-XXXX9999')
                ->assertRedirect('/lacak')
                ->assertSessionHas('error', fn ($m) => str_contains($m, 'tidak ditemukan'));
        }
        $this->assertTrue(RateLimiter::tooManyAttempts($kunciSalah, 1));
        $this->assertSame(0, RateLimiter::attempts($penghitungSalah));

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/lacak/LC-XXXX9999')
            ->assertStatus(429)
            ->assertSee('Coba lagi setelah 15 menit');
    }

    // ---------- B-r8: kunci reservasi sibuk = pesan jujur, bukan lockout palsu ----------

    public function test_r8_login_warga_kunci_sibuk_pesan_sistem_sibuk_bukan_lockout(): void
    {
        Mail::fake();
        $this->warga();
        $captcha = $this->captchaJawaban('/masuk', 'loginForm');

        $kunci = Cache::lock('masuk-login-kunci:warga@contoh.id', 10);
        $this->assertTrue($kunci->acquire());

        try {
            $this->post('/masuk', [
                'email' => 'warga@contoh.id',
                'password' => self::SANDI,
                'captcha' => $captcha,
            ])->assertSessionHasErrors(['email' => 'Sistem sedang sibuk, coba lagi sebentar.']);
        } finally {
            $kunci->release();
        }

        // Bukan lockout sungguhan: tidak ada kunci lockout yang terpasang.
        $this->assertFalse(RateLimiter::tooManyAttempts('masuk:warga@contoh.id:127.0.0.1:kunci', 1));
        Mail::assertNothingSent();
    }

    public function test_r8_login_admin_kunci_sibuk_pesan_sistem_sibuk_bukan_lockout(): void
    {
        $this->admin();
        $captcha = $this->captchaJawaban('/admin/login');

        $kunci = Cache::lock('admin-login-kunci:admin@contoh.id', 10);
        $this->assertTrue($kunci->acquire());

        try {
            $this->post('/admin/login', [
                'email' => 'admin@contoh.id',
                'password' => self::SANDI,
                'captcha' => $captcha,
            ])->assertSessionHasErrors(['email' => 'Sistem sedang sibuk, coba lagi sebentar.']);
        } finally {
            $kunci->release();
        }

        $this->assertFalse(RateLimiter::tooManyAttempts('admin-login:admin@contoh.id:127.0.0.1:kunci', 1));
        $this->assertGuest('admin');
    }

    // ---------- B-r10: foto lama reklaim dihapus sesudah commit ----------

    public function test_r10_reklaim_menghapus_file_foto_lama_dari_disk_privat(): void
    {
        Mail::fake();
        $akun = $this->akunLayakReklaim();
        $akun->photo_path = 'avatars/lama-reklaim.jpg';
        $akun->save();
        Storage::disk('foto')->put('avatars/lama-reklaim.jpg', 'isi-foto-lama');
        Storage::disk('foto')->assertExists('avatars/lama-reklaim.jpg');

        $this->daftarUlang($akun->email)
            ->assertRedirect(route('verification.notice'));

        $this->assertNull($akun->fresh()->photo_path);
        Storage::disk('foto')->assertMissing('avatars/lama-reklaim.jpg');
    }

    public function test_r10_gagal_hapus_foto_tidak_menggagalkan_reklaim(): void
    {
        Mail::fake();
        $akun = $this->akunLayakReklaim();
        $akun->photo_path = 'avatars/lama-reklaim.jpg';
        $akun->save();

        $this->mock(PhotoStorage::class, function ($mock) {
            $mock->shouldReceive('hapus')->andThrow(new \RuntimeException('disk error'));
        });

        $this->daftarUlang($akun->email)
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Pendaftaran berhasil'));

        $segar = $akun->fresh();
        $this->assertSame('Pemilik Email', $segar->name);
        $this->assertNull($segar->photo_path);
    }

    // ---------- B-r2: intended must_change (a/b/c) ----------

    public function test_r2a_wajib_masuk_menyimpan_intended_halaman_publik_saat_must_change(): void
    {
        $staf = $this->admin(wajibGantiSandi: true);

        $this->actingAs($staf, 'admin')->get('/permasalahan')
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('url.intended', '/permasalahan');

        // Sesudah kata sandi diganti, tujuan publik awal itu dipakai.
        $this->post(route('admin.settings.password'), [
            'current_password' => self::SANDI,
            'password' => 'KataSandi-Baru-456!',
            'password_confirmation' => 'KataSandi-Baru-456!',
        ])->assertRedirect('/permasalahan');
    }

    public function test_r2b_umur_intended_disegarkan_di_pengaturan_dan_saat_ganti_sandi(): void
    {
        $staf = $this->admin(wajibGantiSandi: true);
        $basi = now()->subMinutes(31)->timestamp;

        // Duduk di Pengaturan menyegarkan umur intended.
        $this->actingAs($staf, 'admin')
            ->withSession([
                'url.intended' => '/admin/laporan',
                'url.intended_guard' => 'admin',
                'url.intended_pada' => $basi,
            ])
            ->get(route('admin.settings'))
            ->assertOk()
            ->assertSessionHas('url.intended_pada', fn ($pada) => $pada > now()->subMinute()->timestamp);

        // Intended yang sudah basi pun tidak gugur di tengah proses
        // ganti kata sandi: sesudah berhasil, tujuan awal dipakai.
        $this->withSession([
            'url.intended' => '/admin/laporan',
            'url.intended_guard' => 'admin',
            'url.intended_pada' => $basi,
        ])->post(route('admin.settings.password'), [
            'current_password' => self::SANDI,
            'password' => 'KataSandi-Baru-456!',
            'password_confirmation' => 'KataSandi-Baru-456!',
        ])->assertRedirect('/admin/laporan');
        $this->assertFalse((bool) $staf->fresh()->must_change_password);
    }

    public function test_r2c_ganti_sandi_rutin_mendarat_pengaturan_tanpa_mengonsumsi_intended(): void
    {
        $staf = $this->admin(wajibGantiSandi: false);

        $this->actingAs($staf, 'admin')
            ->withSession([
                'url.intended' => '/admin/laporan',
                'url.intended_guard' => 'admin',
                'url.intended_pada' => now()->timestamp,
            ])
            ->post(route('admin.settings.password'), [
                'current_password' => self::SANDI,
                'password' => 'KataSandi-Baru-456!',
                'password_confirmation' => 'KataSandi-Baru-456!',
            ])
            ->assertRedirect(route('admin.settings'))
            // Intended tidak dikonsumsi ganti rutin.
            ->assertSessionHas('url.intended', '/admin/laporan');
    }

    // ---------- A-S2 = B-S5 (bagian auth): kode sekali-pakai tetap tegak ----------

    public function test_s2_verifikasi_kode_sekali_pakai_tetap_tegak(): void
    {
        $akun = User::factory()->unverified()->create(['email' => 'sekali@contoh.id']);
        EmailVerificationCode::create([
            'email' => $akun->email,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $this->post('/email/verifikasi', ['email' => $akun->email, 'kode' => '123456'])
            ->assertRedirect(route('auth.login'));
        $this->assertNotNull($akun->fresh()->email_verified_at);

        // Kode yang sama tidak bisa dipakai kedua kali.
        $this->post('/email/verifikasi', ['email' => $akun->email, 'kode' => '123456'])
            ->assertSessionHasErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.']);
    }
}
