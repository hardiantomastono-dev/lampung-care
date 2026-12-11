<?php

namespace Tests\Feature;

use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\OtpSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * H15-M3 — bukti DETERMINISTIK (sonda kunci, pola
 * Hunt14ImmediateTransactionTest): kedua DB::transaction di
 * AuthController (requestOtp + resetPassword) kini memakai
 * ImmediateTransaction::run (BEGIN IMMEDIATE).
 *
 * Tes race dua-proses (Hunt15OtpRaceTest) membuktikan perilaku
 * ujung-ke-ujung (hanya satu reset berhasil), tetapi jendela
 * tabrakannya sempit — di mesin ini ia lolos 5/5 bahkan dengan
 * DB::transaction biasa. Sonda di sini membuktikan kunci untuk
 * situs resetPassword secara langsung; situs requestOtp tidak
 * bisa disonda (hapus-dulu-sebelum-create, lihat tes grep) dan
 * dikunci dengan pemeriksaan statis bahwa DB::transaction biasa
 * sudah tidak dipakai di AuthController sama sekali.
 */
class Hunt15OtpImmediateTest extends TestCase
{
    private string $fileDb;

    private bool $sondaAktif = false;

    private bool $sondaBerjalan = false;

    private bool $sondaTerkunci = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fileDb = sys_get_temp_dir().'/hunt15-immediate-'.uniqid().'.sqlite';
        config(['database.connections.sqlite.database' => $this->fileDb]);
        DB::purge('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true]);

        // OTP tidak pernah benar-benar dikirim di tes ini.
        $this->app->bind(OtpSender::class, fn () => new class implements OtpSender
        {
            public function send(string $whatsapp, string $otp, string $email): bool
            {
                return true;
            }
        });

        // Sonda: event model pertama di dalam transaksi situs.
        PasswordResetOtp::saving(fn () => $this->sonda());
        User::saving(fn () => $this->sonda());
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        parent::tearDown();

        foreach ([$this->fileDb, $this->fileDb.'-wal', $this->fileDb.'-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Koneksi PDO kedua ke file yang sama, busy_timeout 100 ms. */
    private function koneksiKedua(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->fileDb);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 100');

        return $pdo;
    }

    /**
     * Sonda kunci: bila dipanggil di dalam transaksi situs, coba
     * tulis dari koneksi kedua. GAGAL (SQLITE_BUSY) = kunci
     * RESERVED dipegang = BEGIN IMMEDIATE terbukti. SUKSES = belum
     * ada kunci = situs memakai transaksi deferred biasa.
     */
    private function sonda(): void
    {
        if (! $this->sondaAktif) {
            return;
        }

        $this->sondaBerjalan = true;

        try {
            $this->koneksiKedua()->exec(
                "INSERT INTO settings (\"key\", \"value\") VALUES ('sonda-h15-".uniqid()."', '1')"
            );
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'database is locked')) {
                $this->sondaTerkunci = true;
            }
        }
    }

    private function mulaiSonda(): void
    {
        $this->sondaBerjalan = false;
        $this->sondaTerkunci = false;
        $this->sondaAktif = true;
    }

    private function selesaiSonda(string $situs): void
    {
        $this->sondaAktif = false;

        $this->assertTrue(
            $this->sondaBerjalan,
            "Situs {$situs}: sonda tidak pernah berjalan — operasi tidak menyentuh model yang dipantau di dalam transaksi (tes tidak membuktikan apa-apa untuk situs ini)."
        );
        $this->assertTrue(
            $this->sondaTerkunci,
            "Situs {$situs}: koneksi kedua BISA menulis saat transaksi situs berjalan — BEGIN IMMEDIATE tidak terbukti (kemungkinan memakai DB::transaction biasa)."
        );
    }

    private function buatWarga(): User
    {
        $user = User::factory()->create([
            'email' => 'warga@example.com',
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = '081234567890';
        $user->save();

        return $user;
    }

    /**
     * H15-M3 (requestOtp): sonda kunci TIDAK BISA membedakan
     * BEGIN IMMEDIATE dari DB::transaction biasa di situs ini —
     * transaksi requestOtp menghapus OTP lama (query builder,
     * tanpa event model) SEBELUM create, jadi tulis pertama itu
     * sudah memegang kunci RESERVED saat event saving create
     * berjalan, apa pun jenis transaksinya (positif-palsu yang
     * sama seperti yang didokumentasikan Hunt14ImmediateTransactionTest).
     * Karena itu situs ini dikunci dengan pemeriksaan statis:
     * AuthController tidak boleh lagi memanggil DB::transaction(
     * di mana pun — semua situs harus ImmediateTransaction::run.
     * ZIP #84 menambah 2 situs lagi (kirimKodeVerifikasi +
     * verifyEmailCode, kode verifikasi 6 digit), jadi total 4.
     * Hunt 21 r03 menambah situs kelima di register() (reklaim
     * email belum terverifikasi > 7 hari) — situs itu pun WAJIB
     * ImmediateTransaction (cek-ulang + ganti kredensial + hapus
     * kode lama harus terserialisasi), bukan DB::transaction biasa.
     */
    public function test_auth_controller_tidak_lagi_memakai_db_transaction_biasa(): void
    {
        $isi = file_get_contents(app_path('Http/Controllers/AuthController.php'));

        $this->assertNotFalse($isi);
        $this->assertStringNotContainsString(
            'DB::transaction(',
            $isi,
            'AuthController masih memanggil DB::transaction biasa (BEGIN DEFERRED di PHP < 8.4) — kedua situs OTP harus ImmediateTransaction::run.'
        );
        $this->assertSame(
            5,
            substr_count($isi, 'ImmediateTransaction::run('),
            'AuthController harus punya tepat 5 situs ImmediateTransaction::run (requestOtp + resetPassword + kirimKodeVerifikasi + verifyEmailCode + reklaim email Hunt 21 r03 di register).'
        );
    }

    public function test_reset_password_memegang_kunci_immediate(): void
    {
        $this->buatWarga();

        PasswordResetOtp::create([
            'email' => 'warga@example.com',
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);

        $this->mulaiSonda();
        $this->withSession(['password_reset_email' => 'warga@example.com'])
            ->post('/lupa-kata-sandi', [
                'otp' => '123456',
                'password' => 'BaruKuat123!x',
                'password_confirmation' => 'BaruKuat123!x',
            ])->assertRedirect(route('auth.login'));
        $this->selesaiSonda('resetPassword');

        $this->assertNotNull(PasswordResetOtp::where('email', 'warga@example.com')->whereNotNull('used_at')->first());
    }

    /**
     * Kontrol negatif sonda: di dalam DB::transaction biasa
     * (deferred), pada saat event saving (SEBELUM tulis pertama)
     * belum ada kunci yang dipegang — koneksi kedua HARUS bisa
     * menulis. Bila kontrol ini gagal, sonda tidak bisa membedakan
     * BEGIN IMMEDIATE dari transaksi biasa dan tes di atas tidak
     * membuktikan apa-apa.
     */
    public function test_kontrol_transaksi_biasa_tidak_memegang_kunci(): void
    {
        $this->buatWarga();

        $this->mulaiSonda();
        DB::transaction(function () {
            PasswordResetOtp::create([
                'email' => 'warga@example.com',
                'otp_hash' => Hash::make('123456'),
                'expires_at' => now()->addMinutes(10),
                'attempts' => 0,
                'used_at' => null,
            ]);
        });
        $this->sondaAktif = false;

        $this->assertTrue($this->sondaBerjalan, 'Sonda seharusnya berjalan saat save di dalam transaksi biasa.');
        $this->assertFalse($this->sondaTerkunci, 'Kontrol gagal: koneksi kedua seharusnya BISA menulis sebelum tulis pertama transaksi deferred.');
    }
}
