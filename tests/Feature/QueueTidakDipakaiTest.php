<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Mail\ResetPasswordOtp;
use App\Models\User;
use App\Services\EmailOtpSender;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Tes pengunci S-16 (2026-12-07): TIDAK ADA mail/job yang masuk
 * antrean di aplikasi ini, jadi queue worker TIDAK dibutuhkan.
 *
 * Fakta yang diverifikasi (lihat juga komentar di config/queue.php):
 *  - Satu-satunya pengiriman mail adalah OTP reset kata sandi
 *    (EmailOtpSender) dan kode verifikasi email (AuthController::
 *    kirimKodeVerifikasi) via Mail::to()->send() — SYNC, sengaja.
 *  - Mailable-mailable (ResetPasswordOtp, EmailVerificationCodeMail)
 *    memakai trait Queueable bawaan scaffold tapi TIDAK
 *    mengimplementasikan antrean.
 *  - Satu-satunya Notification adalah VerifyEmail bawaan framework
 *    (User implements MustVerifyEmail) yang juga TIDAK
 *    mengimplementasikan ShouldQueue — NotificationSender hanya
 *    mengantrekan notifikasi yang instanceof ShouldQueue. ZIP #84:
 *    aplikasi TIDAK LAGI mengirim notifikasi ini (verifikasi
 *    registrasi kini memakai kode 6 digit via
 *    EmailVerificationCodeMail, juga sync) — tes di bawah tetap
 *    mengunci bahwa notifikasi framework itu sendiri sync bila
 *    suatu hari dipakai lagi.
 *  - Tidak ada app/Jobs, app/Notifications, Mail::queue, dispatch(),
 *    atau ShouldQueue di seluruh app/ dan routes/ — KECUALI SATU
 *    PENGECUALIAN (Agen AI Tahap 2, Langkah 4, 2026-12-07):
 *    App\Jobs\AnalyzeReportJob mengimplementasikan ShouldQueue, TAPI
 *    job ini HANYA PERNAH dipanggil lewat ::dispatchSync()
 *    (AdminController@reanalyzeReport) — dispatchSync menjalankan job
 *    di proses saat ini lewat koneksi antrean 'sync', TIDAK masuk
 *    tabel jobs dan TIDAK butuh worker. Tes di bawah mengunci
 *    pengecualian ini: file job itu dilewati untuk pola 'ShouldQueue',
 *    dan ada tes khusus yang memastikan TIDAK ADA pemanggilan
 *    ::dispatch() (asinkron) untuk job ini di seluruh app/ dan
 *    routes/. Bila suatu hari ada yang memanggil ::dispatch() untuk
 *    job ini, jalankan worker dulu.
 *  - Satu-satunya jadwal (routes/console.php) adalah perintah Artisan
 *    audit-log:prune via scheduler — BUKAN job antrean.
 *
 * Bila suatu hari ada yang menambahkan ShouldQueue / Mail::queue /
 * dispatch(), tes ini GAGAL dengan sengaja — saat itu putuskan:
 * jalankan worker (php artisan queue:work) ATAU ubah pengiriman
 * penting itu jadi sync seperti OTP.
 */
class QueueTidakDipakaiTest extends TestCase
{
    use RefreshDatabase;

    public function test_mailable_otp_tidak_mengimplementasikan_should_queue(): void
    {
        $this->assertFalse(
            is_subclass_of(ResetPasswordOtp::class, ShouldQueue::class),
            'ResetPasswordOtp mengimplementasikan ShouldQueue — OTP akan masuk antrean dan butuh worker; ubah kembali jadi sync atau sediakan worker (S-16).'
        );

        // ZIP #84: mail kode verifikasi email juga sync.
        $this->assertFalse(
            is_subclass_of(EmailVerificationCodeMail::class, ShouldQueue::class),
            'EmailVerificationCodeMail mengimplementasikan ShouldQueue — kode verifikasi akan masuk antrean dan butuh worker; ubah kembali jadi sync atau sediakan worker (S-16).'
        );
    }

    public function test_notifikasi_verify_email_framework_tidak_mengimplementasikan_should_queue(): void
    {
        $this->assertFalse(
            is_subclass_of(VerifyEmail::class, ShouldQueue::class),
            'VerifyEmail framework mengimplementasikan ShouldQueue (mungkin naik versi Laravel) — email verifikasi akan masuk antrean tanpa worker (S-16).'
        );
    }

    public function test_tidak_ada_kode_app_yang_menyebut_should_queue_mail_queue_atau_dispatch(): void
    {
        $polaTerlarang = [
            'ShouldQueue',
            'Mail::queue',
            'Mail::later',
            '->queue(',
            '::dispatch(',
            '->dispatch(',
            'dispatchToQueue',
            'Bus::dispatch',
            'Queue::push',
            'Queue::later',
        ];

        foreach ([app_path(), base_path('routes')] as $direktori) {
            foreach ($this->filePhpDi($direktori) as $file) {
                $isi = file_get_contents($file);

                foreach ($polaTerlarang as $pola) {
                    // PENGECUALIAN S-16 (Agen AI Tahap 2, Langkah 4):
                    // App\Jobs\AnalyzeReportJob BOLEH menyebut
                    // 'ShouldQueue' — job itu hanya pernah dipanggil
                    // lewat ::dispatchSync() (lihat test khusus di
                    // bawah), jadi tidak pernah masuk antrean.
                    if ($pola === 'ShouldQueue' && $file === app_path('Jobs/AnalyzeReportJob.php')) {
                        continue;
                    }

                    $this->assertStringNotContainsString(
                        $pola,
                        $isi,
                        "S-16: {$file} memakai '{$pola}' — mail/job akan masuk antrean tanpa worker. Putuskan dulu: jalankan worker atau ubah jadi sync."
                    );
                }
            }
        }
    }

    /**
     * Pengunci pengecualian S-16 (Agen AI Tahap 2, Langkah 4):
     * AnalyzeReportJob TIDAK PERNAH dikirim asinkron — satu-satunya
     * pemanggilan yang diizinkan adalah ::dispatchSync() (jalan di
     * proses saat ini, koneksi 'sync', tanpa worker). Bila tes ini
     * gagal, ada kode yang memanggil ::dispatch() / dispatchToQueue
     * untuk job ini — job akan menumpuk di tabel jobs tanpa worker.
     */
    public function test_analyze_report_job_hanya_dipanggil_dispatch_sync(): void
    {
        $ditemukanSync = false;

        foreach ([app_path(), base_path('routes')] as $direktori) {
            foreach ($this->filePhpDi($direktori) as $file) {
                $isi = file_get_contents($file);

                $this->assertStringNotContainsString(
                    'AnalyzeReportJob::dispatch(',
                    $isi,
                    "S-16: {$file} memanggil AnalyzeReportJob::dispatch() (asinkron) — job akan masuk antrean tanpa worker. Pakai ::dispatchSync() atau jalankan worker."
                );

                if (str_contains($isi, 'AnalyzeReportJob::dispatchSync(')) {
                    $ditemukanSync = true;
                }
            }
        }

        $this->assertTrue(
            $ditemukanSync,
            'S-16: tidak ada pemanggil AnalyzeReportJob::dispatchSync() — job analisis AI tidak terpakai dari mana pun.'
        );
    }

    public function test_otp_terkirim_sync_tanpa_job_antrean(): void
    {
        Queue::fake();
        Mail::fake();

        $this->assertTrue((new EmailOtpSender)->send('081234567890', '123456', 'warga@contoh.id'));

        Mail::assertSent(ResetPasswordOtp::class);
        Queue::assertNothingPushed();
    }

    public function test_email_verifikasi_terkirim_sync_tanpa_job_antrean(): void
    {
        // ZIP #84: verifikasi email registrasi kini memakai kode
        // 6 digit via EmailVerificationCodeMail (bukan lagi
        // notifikasi framework VerifyEmail — route tautannya
        // 'verification.verify' sudah dihapus, jadi memanggil
        // sendEmailVerificationNotification() kini melempar
        // RouteNotFoundException). Yang dikunci di sini tetap sama:
        // email verifikasi terkirim SYNC tanpa job antrean.
        Queue::fake();
        Mail::fake();

        Mail::to('warga@contoh.id')->send(new EmailVerificationCodeMail('123456', 10));

        Mail::assertSent(EmailVerificationCodeMail::class);
        Queue::assertNothingPushed();
    }

    /** Daftar file .php di bawah direktori (rekursif). */
    private function filePhpDi(string $direktori): array
    {
        $daftar = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($direktori));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $daftar[] = $file->getPathname();
            }
        }

        return $daftar;
    }
}
