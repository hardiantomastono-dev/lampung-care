<?php

namespace Tests\Feature;

use App\Console\Commands\DeployCheck;
use App\Mail\AdminEmailChangeConfirmation;
use App\Mail\AdminEmailChangeRequested;
use App\Mail\EmailVerificationCodeMail;
use App\Mail\LoginVerificationCodeMail;
use App\Mail\ResetPasswordOtp;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Hunt 27 klaster email + deploy:check (ZIP #115).
 *
 * B-r8 = C-r04: email kode menyebut kode baru menghanguskan kode lama,
 * hangus sesudah batas tebakan salah (config/otp.php max_attempts), dan
 * masa berlaku dihitung sejak kode dibuat (expires_at ditulis sebelum
 * SMTP), bukan sejak email diterima.
 * C-r05 sisi template: pemberitahuan ganti email ke alamat lama tidak
 * mengklaim tautan konfirmasi sudah terkirim.
 * C-r10: label "(bukan produksi)" tidak tampil di produksi; ekstensi PDO
 * yang dituntut mengikuti driver database aktif.
 */
class Hunt27MailTest extends TestCase
{
    private array $proxiesBawaan = [
        '127.0.0.1',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    protected function tearDown(): void
    {
        TrustProxies::at($this->proxiesBawaan);

        parent::tearDown();
    }

    /** Semua permukaan teks email kode (html mailable + view teks). */
    private function permukaanEmailKode(): array
    {
        return [
            'verifikasi html' => (new EmailVerificationCodeMail('123456', 10))->render(),
            'verifikasi teks' => view('emails.email-verification-code-text', [
                'kode' => '123456', 'expiresMinutes' => 10, 'maxAttempts' => 5,
            ])->render(),
            'masuk html' => (new LoginVerificationCodeMail('123456', 10))->render(),
            'masuk teks' => view('emails.login-verification-code-text', [
                'kode' => '123456', 'expiresMinutes' => 10, 'maxAttempts' => 5,
            ])->render(),
            'reset html' => (new ResetPasswordOtp('123456', 10))->render(),
            'reset teks' => view('emails.reset-password-otp-text', [
                'otp' => '123456', 'expiresMinutes' => 10, 'maxAttempts' => 5,
            ])->render(),
        ];
    }

    public function test_email_kode_jujur_soal_masa_berlaku_kode_baru_dan_batas_tebakan(): void
    {
        foreach ($this->permukaanEmailKode() as $nama => $isi) {
            $this->assertStringContainsString(
                'Kode berlaku 10 menit sejak kode dibuat (sebelum email ini terkirim)',
                $isi,
                $nama
            );
            $this->assertStringContainsString('sisa waktunya bisa kurang dari 10 menit', $isi, $nama);
            $this->assertStringContainsString(
                'Meminta kode baru membuat kode sebelumnya tidak berlaku',
                $isi,
                $nama
            );
            $this->assertStringContainsString('pakai kode dari email paling baru', $isi, $nama);
            $this->assertStringContainsString(
                'Kode hangus sesudah 5 kali salah memasukkan',
                $isi,
                $nama
            );
        }
    }

    public function test_batas_tebakan_di_email_dari_config_bukan_hardcode(): void
    {
        config(['otp.max_attempts' => 7]);

        $mail = new EmailVerificationCodeMail('123456', 10);

        $this->assertSame(7, $mail->maxAttempts);
        $this->assertStringContainsString(
            'Kode hangus sesudah 7 kali salah memasukkan',
            $mail->render()
        );
    }

    public function test_email_verifikasi_tidak_mengklaim_pendaftaran_baru(): void
    {
        // Pengirim yang sama dipakai kirim-ulang akun lama yang belum
        // terverifikasi — pembuka tidak boleh bilang "Anda mendaftar".
        foreach (['verifikasi html', 'verifikasi teks'] as $nama) {
            $isi = $this->permukaanEmailKode()[$nama];
            $this->assertStringContainsString(
                'Berikut kode verifikasi email akun Lampung Care Anda',
                $isi,
                $nama
            );
            $this->assertStringNotContainsString('Anda mendaftar akun', $isi, $nama);
            $this->assertStringNotContainsString('tidak mendaftar akun', $isi, $nama);
        }
    }

    public function test_pemberitahuan_ganti_email_tidak_mengklaim_tautan_sudah_terkirim(): void
    {
        // C-r05: bila kiriman konfirmasi ke alamat baru gagal sesudah
        // pemberitahuan ini terkirim, template tidak boleh bercerita
        // tautan itu sudah dikirim.
        $permukaan = [
            'html' => (new AdminEmailChangeRequested('lama@example.com', 'baru@example.com'))->render(),
            'teks' => view('emails.admin-email-change-requested-text', [
                'emailLama' => 'lama@example.com', 'emailBaru' => 'baru@example.com',
            ])->render(),
        ];

        foreach ($permukaan as $nama => $isi) {
            $this->assertStringContainsString('belum berubah', $isi, $nama);
            $this->assertStringContainsString(
                'tautan konfirmasi yang ditujukan ke alamat baru diklik',
                $isi,
                $nama
            );
            $this->assertStringNotContainsString('yang dikirim ke alamat baru', $isi, $nama);
            $this->assertStringContainsString('tidak memuat tautan', $isi, $nama);
            $this->assertStringContainsString(
                'tautan konfirmasi tidak sampai ke alamat baru, email admin tetap yang lama',
                $isi,
                $nama
            );
        }
    }

    public function test_tautan_konfirmasi_ganti_email_jujur_soal_titik_mulai_berlaku(): void
    {
        $permukaan = [
            'html' => (new AdminEmailChangeConfirmation(
                'lama@example.com', 'baru@example.com', 'https://example.test/konfirmasi', 60
            ))->render(),
            'teks' => view('emails.admin-email-change-confirm-text', [
                'emailLama' => 'lama@example.com',
                'emailBaru' => 'baru@example.com',
                'tautan' => 'https://example.test/konfirmasi',
                'berlakuMenit' => 60,
            ])->render(),
        ];

        foreach ($permukaan as $nama => $isi) {
            $this->assertStringContainsString(
                'Tautan berlaku 60 menit sejak tautan dibuat (sebelum email ini terkirim)',
                $isi,
                $nama
            );
            $this->assertStringContainsString('sisa waktunya bisa kurang dari 60 menit', $isi, $nama);
        }
    }

    private function setProduksiValid(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://lampungcare.example',
            'session.secure' => true,
            'session.driver' => 'database',
            'cache.default' => 'database',
            'session.block' => 10,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'lampungcare@gmail.com',
            'mail.mailers.smtp.password' => 'kata-sandi-aplikasi',
            'mail.from.address' => 'lampungcare@gmail.com',
            // Pemicu peringatan khusus-produksi untuk tes label.
            'services.gemini.key' => '',
        ]);
        TrustProxies::at(['127.0.0.1', '::1', '203.0.113.10']);
    }

    public function test_label_peringatan_deploy_check_di_produksi_tidak_bilang_bukan_produksi(): void
    {
        $this->setProduksiValid();

        Artisan::call('deploy:check');
        $output = Artisan::output();

        $this->assertStringContainsString(
            'PERINGATAN deploy:check (tidak menggagalkan): GEMINI_API_KEY kosong saat APP_ENV=production',
            $output
        );
        $this->assertStringNotContainsString('(bukan produksi', $output);
    }

    public function test_label_peringatan_deploy_check_di_luar_produksi_tetap_bukan_produksi(): void
    {
        config([
            'app.env' => 'local',
            'app.debug' => true,
            'app.url' => 'http://127.0.0.1:8000',
            'session.secure' => false,
            'mail.mailers.smtp.username' => null,
            'mail.from.address' => 'hello@example.com',
        ]);
        TrustProxies::flushState();

        Artisan::call('deploy:check');
        $output = Artisan::output();

        $this->assertStringContainsString(
            'PERINGATAN deploy:check (bukan produksi, tidak menggagalkan): ',
            $output
        );
    }

    public function test_ekstensi_pdo_wajib_mengikuti_driver_database_aktif(): void
    {
        $metode = new ReflectionMethod(DeployCheck::class, 'ekstensiWajib');
        $metode->setAccessible(true);
        $perintah = new DeployCheck;

        $kasus = [
            // [koneksi default, driver, ekstensi PDO wajib, ekstensi PDO terlarang]
            ['sqlite', 'sqlite', 'pdo_sqlite', 'pdo_mysql'],
            ['mysql', 'mysql', 'pdo_mysql', 'pdo_sqlite'],
            ['mariadb', 'mariadb', 'pdo_mysql', 'pdo_sqlite'],
            ['pgsql', 'pgsql', 'pdo_pgsql', 'pdo_sqlite'],
            // Nama koneksi kustom: driver-nya yang menentukan.
            ['produksi', 'mysql', 'pdo_mysql', 'pdo_sqlite'],
        ];

        foreach ($kasus as [$koneksi, $driver, $wajib, $terlarang]) {
            config([
                'database.default' => $koneksi,
                "database.connections.{$koneksi}.driver" => $driver,
            ]);

            $ekstensi = $metode->invoke($perintah);

            $this->assertArrayHasKey($wajib, $ekstensi, "{$koneksi}/{$driver}");
            $this->assertArrayNotHasKey($terlarang, $ekstensi, "{$koneksi}/{$driver}");
            // Ekstensi inti non-PDO tetap dituntut di semua driver.
            foreach (['gd', 'exif', 'mbstring', 'openssl'] as $inti) {
                $this->assertArrayHasKey($inti, $ekstensi, "{$koneksi}/{$driver}");
            }
        }
    }
}
