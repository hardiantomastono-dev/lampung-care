<?php

namespace App\Http\Controllers;

use App\Mail\DecoyOtpMail;
use App\Mail\EmailVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\EmailVerificationCode;
use App\Models\LoginVerificationCode;
use App\Models\PasswordResetOtp;
use App\Models\Report;
use App\Models\ReportSupport;
use App\Models\User;
use App\Services\KodeMasukService;
use App\Services\OtpSender;
use App\Services\PhotoStorage;
use App\Services\SimpleCaptcha;
use App\Support\GerbangMasuk;
use App\Support\ImmediateTransaction;
use App\Support\LockoutProgresif;
use App\Support\MailerAman;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Masuk/daftar/keluar warga. Polanya sama seperti login admin (throttle, lockout, dummy
 * hash + pesan generik anti-enumerasi, regenerate sesi), tapi bucket lockout-nya beda
 * supaya tidak saling mengunci. */
class AuthController extends Controller
{
    /** Hash bcrypt dari string acak yang tidak dipakai akun mana pun — hanya umpan untuk
     * pemeriksaan hash dummy di login() (bukan kredensial). Sama seperti
     * AdminAuthController. */
    private const DUMMY_PASSWORD_HASH = '$2y$12$zvE84dMnDZanyenJ2jWUxOZGuB9efytA17S/ytTGxJ0g8NqvekMve';

    /** Penanda reservasi login ditolak karena kunci reservasi sibuk
     * (LockTimeoutException) — BUKAN kunci lockout sungguhan, jadi
     * pesannya jujur "sistem sibuk" (Hunt 23 B-r8), bukan lockout
     * palsu "coba lagi setelah 1 menit". Tidak bisa bertabrakan
     * dengan kunci lockout asli (selalu berawalan 'masuk'). */
    private const PENOLAK_SIBUK = 'sistem-sibuk';

    // Lockout login warga: progresif per kombinasi email+IP. Captcha tetap diperiksa
    // sebelum lockout dihitung, jadi gagal captcha tidak mengisi penghitung.

    /** Batas permintaan OTP reset kata sandi per jam: satu sumber kebenaran di
     * config/otp.php (max_requests_per_hour, 10/jam — nilai perilaku yang sudah
     * berjalan). */
    private static function otpMaxRequestsPerHour(): int
    {
        return (int) config('otp.max_requests_per_hour', 10);
    }

    /** Penundaan anti-oracle-timing: samakan waktu respons kedua cabang ke total yang
     * sama, bukan tidur tetap di satu cabang saja. */
    private static function padKeTotal(float $awal): void
    {
        $lantai = max(0, (int) config('otp.timing_delay_ms', 2500));
        $sisaMs = $lantai - (int) ((microtime(true) - $awal) * 1000);

        if ($sisaMs > 0) {
            usleep($sisaMs * 1000);
        }
    }

    /** Penanda kedaluwarsa kode verifikasi untuk hitung mundur halaman kode.
     * Hunt 30 S1 (menggantikan Hunt 29 S2): penanda dipasang di SEMUA
     * cabang daftar/kirim-ulang tamu — memasangnya hanya bila kode
     * benar-benar terkirim membuat tampil/tidaknya hitung mundur jadi
     * oracle enumerasi akun belum terverifikasi. Supaya tidak
     * mengklaim sisa palsu (masalah Hunt 29 S2), penanda cabang tamu/
     * daftar berflag kondisional: redaksi hitung mundurnya "bila kode
     * baru terkirim, perkiraan batasnya …; bila pengiriman tertunda,
     * kode lama yang masih berlaku tetap bisa dipakai". Cabang login
     * yang pengirimannya terkonfirmasi memakai expires_at baris kode
     * sebenarnya + redaksi pasti (Hunt 30 B-r06/C-r02). */
    private static function tandaiKedaluwarsaKodeVerifikasi(Request $request, string $email, ?int $ts = null, bool $kondisional = true): void
    {
        $request->session()->put('kode_verifikasi_kedaluwarsa', [
            'email' => $email,
            'ts' => $ts ?? now()->addMinutes((int) config('otp.expires_minutes', 10))->timestamp,
            'kondisional' => $kondisional,
        ]);
    }

    /** Cap hitung mundur cabang anti-enumerasi (daftar/kirim-ulang
     * tamu): dihitung dari AWAL permintaan + masa berlaku kode, sama
     * persis di semua cabang (terkirim/decoy/jeda/kuota/gagal SMTP)
     * supaya nilai ts tidak bisa dibedakan antar-cabang (Hunt 30 S1).
     * Kode sungguhan dibuat sesudah awal permintaan, jadi cap ini
     * tidak pernah melebihkan sisa kode baru (Hunt 30 B-r06: cap lama
     * dari selesai-kirim SMTP melebihkan sisa saat SMTP lambat) —
     * arah selisihnya selalu mengecilkan beberapa ratus milidetik. */
    private static function capKedaluwarsaDariAwal(float $awal): int
    {
        return (int) $awal + (int) config('otp.expires_minutes', 10) * 60;
    }

    /** Kirim satu email decoy: dipakai cabang requestOtp() yang tidak cocok supaya cabang
     * itu sama-sama melakukan satu pengiriman SMTP penuh via mailer yang sama seperti
     * cabang cocok (yang mengirim OTP asli). */
    private static function kirimDecoyOtp(): void
    {
        $tujuan = (string) config('mail.from.address', '');

        if ($tujuan === '' || MailerAman::ditolakDiProduction()) {
            return;
        }

        try {
            Mail::to($tujuan)->send(new DecoyOtpMail);
        } catch (\Throwable $e) {
            // Catat hanya kelas exception, bukan getMessage() — pesan exception mailer
            // bisa memuat potongan isi email.
            Log::warning('Pengiriman email decoy OTP gagal', ['jenis' => class_basename($e)]);
        }
    }

    /** Reservasi atomik satu slot jeda 60 detik + kuota 10/jam kirim
     * kode verifikasi per email (Hunt 22 M1; kunci yang sama untuk
     * kirim-ulang DAN reklaim — Hunt 23 A-S1/B-S4). Mengembalikan
     * ['hasil' => null, 'pada' => cap waktu reservasi] bila slot
     * tereservasi, atau ['hasil' => alasan, 'pada' => null] bila
     * jeda/kuota/kunci menolak. Cap waktu dipakai pengembalian slot
     * (Hunt 23 A-r03): slot hanya boleh dikembalikan selama masih
     * dalam jendela jeda reservasi itu sendiri. */
    private function reservasiSlotVerifikasi(string $email): array
    {
        try {
            return GerbangMasuk::denganKunciEmail('verifikasi-kirim-kunci', $email, function () use ($email) {
                if (RateLimiter::tooManyAttempts('verifikasi-kirim-ulang-jeda:'.$email, 1)) {
                    return ['hasil' => 'terlalu_cepat', 'pada' => null];
                }

                if (RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$email) >= self::VERIFIKASI_KIRIM_ULANG_MAKS_PER_JAM) {
                    return ['hasil' => 'batas_kirim_ulang', 'pada' => null];
                }

                RateLimiter::hit('verifikasi-kirim-ulang-jeda:'.$email, self::VERIFIKASI_KIRIM_ULANG_JEDA_DETIK);
                RateLimiter::hit('verifikasi-kirim-ulang-global:'.$email, self::VERIFIKASI_KIRIM_ULANG_JENDELA_DETIK);

                return ['hasil' => null, 'pada' => now()->timestamp];
            });
        } catch (LockTimeoutException) {
            return ['hasil' => 'kunci_sibuk', 'pada' => null];
        }
    }

    /** Buat + kirim kode verifikasi email registrasi 6 digit. Kode polos tidak pernah
     * ditulis ke log. Kode verifikasi tidak bisa dipakai untuk reset kata sandi, dan
     * sebaliknya. $padaReservasi terisi = slot jeda+kuota SUDAH
     * direservasi pemanggil sebelum perubahan apa pun (reklaim, Hunt 23
     * A-S1) — jangan reservasi lagi, dan slot itu dikembalikan bila
     * pengiriman terbukti gagal. $kedaluwarsaKodeTs (keluaran) diisi
     * expires_at baris kode yang benar-benar dibuat, untuk penanda
     * hitung mundur cabang login (Hunt 30 B-r06/C-r02); tetap null
     * bila tidak ada baris kode baru yang dibuat. */
    private function kirimKodeVerifikasi(User $user, bool $adalahKirimUlang = false, ?int $padaReservasi = null, ?int &$kedaluwarsaKodeTs = null): bool
    {
        $email = $user->email;

        // Pengaman mailer log (pola yang sama dengan EmailOtpSender): mailer 'log' di
        // production menulis seluruh isi email (termasuk kode) ke laravel.log — tolak
        // sebelum kode dibuat.
        if (MailerAman::ditolakDiProduction()) {
            Log::warning('KODE VERIFIKASI: ditolak — mailer efektif mengandung transport log/array di production', ['email' => $email]);
            if ($padaReservasi !== null) {
                self::kembalikanSlotVerifikasi($email, $padaReservasi);
            }

            return false;
        }

        // Batas kirim-ulang per email — hanya untuk kirim-ulang (bukan kirim pertama saat
        // daftar). Hunt 22 M1: slot jeda + kuota DIRESERVASI atomik (cek +
        // hit di bawah kunci per-email) sebelum hash/SMTP; dikembalikan
        // hanya bila pengiriman terbukti gagal (lihat bawah).
        if ($adalahKirimUlang && $padaReservasi === null) {
            $reservasi = $this->reservasiSlotVerifikasi($email);

            if ($reservasi['hasil'] !== null) {
                Log::warning('Kirim ulang kode verifikasi ditolak: '.$reservasi['hasil'], ['email' => $email, 'hasil' => $reservasi['hasil']]);

                return false;
            }

            $padaReservasi = $reservasi['pada'];
        }

        $panjangKode = max(4, (int) config('otp.length', 6));
        $kode = (string) random_int((int) (10 ** ($panjangKode - 1)), (int) (10 ** $panjangKode - 1));

        // Hash::make dihitung sebelum transaksi — di dalam transaksi ia menahan kunci
        // tulis SQLite selama hashing (pola yang sama dengan requestOtp).
        $kodeHash = Hash::make($kode);

        // Hunt 29 S2 (pola KodeMasukService): simpan salinan kode lama
        // pada kirim-ulang supaya kegagalan SMTP bisa memulihkannya —
        // warga tidak kehilangan kode yang masih berlaku hanya karena
        // kirim-ulang gagal terkirim. Kirim pertama (daftar/reklaim)
        // tidak memulihkan kode pemilik sebelumnya.
        // Hunt 30 A-r01/B-r05: snapshot kode lama dibaca DI DALAM
        // transaksi hapus+buat yang sama (lockForUpdate), bukan
        // sebelumnya — attempts/used_at yang berubah di celah antara
        // baca snapshot dan penghapusan (tebakan menghabiskan anggaran
        // / verifikasi sukses kode lama) tidak ikut hidup lagi saat
        // pemulihan. Di SQLite BEGIN IMMEDIATE mengunci penulis lain;
        // di MySQL lockForUpdate mengunci barisnya.
        $kodeLama = null;

        try {
            ImmediateTransaction::run(function () use ($email, $kodeHash, $adalahKirimUlang, &$kodeLama, &$kedaluwarsaKodeTs) {
                $kodeLama = $adalahKirimUlang
                    ? EmailVerificationCode::where('email', $email)->lockForUpdate()->first()
                    : null;

                EmailVerificationCode::where('email', $email)->delete();

                $kedaluwarsa = now()->addMinutes((int) config('otp.expires_minutes', 10));
                EmailVerificationCode::create([
                    'email' => $email,
                    // Hanya hash yang disimpan — kode polos tidak pernah ditulis ke
                    // database dan tidak pernah ke log.
                    'code_hash' => $kodeHash,
                    'expires_at' => $kedaluwarsa,
                    'attempts' => 0,
                    'used_at' => null,
                ]);
                $kedaluwarsaKodeTs = $kedaluwarsa->timestamp;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Race: request lain yang bersamaan sudah lebih dulu membuat kode. Kode
            // pemenang itulah yang dikirim ke warga, jadi kode buatan sendiri tidak boleh
            // dikirim (hash-nya tidak cocok dengan yang tersimpan). Email
            // kita tidak terkirim — slot reservasi dikembalikan.
            if ($padaReservasi !== null) {
                self::kembalikanSlotVerifikasi($email, $padaReservasi);
            }
            Log::info('Kirim kode verifikasi bersamaan: kode sudah dibuat request lain', ['email' => $email]);

            return false;
        }

        try {
            Mail::to($email)->send(new EmailVerificationCodeMail(
                $kode,
                (int) config('otp.expires_minutes', 10),
            ));

            // Jeda + kuota kirim-ulang sudah di-hit saat reservasi.
            return true;
        } catch (\Throwable $e) {
            // SMTP terbukti gagal: slot reservasi dikembalikan.
            if ($padaReservasi !== null) {
                self::kembalikanSlotVerifikasi($email, $padaReservasi);
            }
            // Gagal tertutup: hapus kode yatim, catat hanya kelas exception (pesan
            // exception mailer bisa memuat potongan isi email), kembalikan false. Hapus
            // hanya baris ber-hash kode sendiri.
            // Hunt 30 B-r05: seluruh pembersihan + pemulihan fail-soft
            // penuh — exception DB di sini (mis. terkunci) tidak boleh
            // merambat keluar dari cabang gagal-SMTP jadi 500; hasil
            // tetap false dan kegagalannya tercatat di log.
            try {
                $terhapus = EmailVerificationCode::where('email', $email)
                    ->where('code_hash', $kodeHash)
                    ->whereNull('used_at')
                    ->delete();

                // Hunt 29 S2: pulihkan kode lama yang masih berlaku bila
                // baris kita yang terhapus dan belum ada kode pengganti
                // dari request bersamaan (UNIQUE email menjaga balapannya).
                // Anggaran tebakan + kedaluwarsa kode lama dipertahankan
                // apa adanya — pemulihan bukan kode baru. Snapshot-nya
                // keadaan terakhir sebelum penghapusan (Hunt 30 A-r01),
                // dan isUsable() dinilai ulang sekarang (kode lama bisa
                // kedaluwarsa selama SMTP mencoba).
                if ($terhapus > 0 && $kodeLama !== null && $kodeLama->isUsable()) {
                    try {
                        EmailVerificationCode::create([
                            'email' => $email,
                            'code_hash' => $kodeLama->code_hash,
                            'expires_at' => $kodeLama->expires_at,
                            'attempts' => $kodeLama->attempts,
                            'used_at' => null,
                        ]);
                    } catch (UniqueConstraintViolationException) {
                        // Request bersamaan sudah membuat kode aktifnya.
                    }
                }
            } catch (\Throwable $ePulih) {
                Log::warning('Pembersihan/pemulihan kode verifikasi sesudah gagal kirim tidak berhasil', ['email' => $email, 'jenis' => class_basename($ePulih)]);
            }

            Log::warning('Kirim kode verifikasi gagal dikirim', ['email' => $email, 'jenis' => class_basename($e)]);

            return false;
        }
    }

    private const OTP_REQUEST_WINDOW_SECONDS = 3600; // 1 jam

    private const OTP_GLOBAL_REQUEST_WINDOW_SECONDS = 3600; // 1 jam

    /** Pesan sukses langkah 1 — sama untuk email ada maupun tidak ada (anti-enumerasi):
     * tidak membocorkan apakah email terdaftar atau WA-nya cocok. */
    private static function pesanOtpTerkirim(): string
    {
        return 'Bila data cocok, kode OTP telah dikirim ke alamat email Anda. Kode berlaku '.(int) config('otp.expires_minutes', 10).' menit sejak dibuat; meminta kode baru membuat kode lama tidak berlaku, dan kode hangus sesudah '.(int) config('otp.max_attempts', 5).' kali salah memasukkan.';
    }

    private const OTP_INVALID_MESSAGE = 'Kode OTP tidak valid atau sudah kedaluwarsa.';

    private const OTP_TOO_MANY_ATTEMPTS_MESSAGE = 'Terlalu banyak percobaan. Minta kode baru.';

    // Pesan gagal-kirim OTP ("Kode OTP gagal dikirim. Konstanta OTP_SEND_FAILED_MESSAGE
    // dicabut.

    /** Pesan status pendaftaran — satu pesan yang sama dipakai jalur sukses maupun
     * email-sudah-terdaftar, supaya keduanya tidak bisa dibedakan. Pesan ini ditampilkan
     * di halaman /masuk. */
    // Pesan jujur — login diblokir sampai terverifikasi, jadi jangan suruh masuk; arahkan
    // ke halaman kode (register kini redirect ke sana). Kalimat jalan keluar yang sama di
    // semua cabang (sukses / sudah terdaftar / gagal kirim / reklaim).
    // Hunt 22 M6: jangan suruh "hubungi admin/pengelola" — kanal kontak
    // itu belum tersedia. Arahkan ke langkah yang bisa dilakukan sendiri
    // (spam, minta kode baru, halaman Bantuan yang kini terbuka tamu).
    private static function pesanStatusRegister(): string
    {
        return 'Pendaftaran berhasil. Kode verifikasi '.max(4, (int) config('otp.length', 6)).' digit telah dikirim ke email Anda — masukkan kode itu di halaman verifikasi email untuk mengaktifkan akun. Periksa kotak masuk (termasuk folder spam). Bila Anda merasa sudah punya akun, silakan Masuk atau gunakan Lupa Kata Sandi. Bila kode belum sampai, minta kode baru di halaman verifikasi email atau buka halaman Bantuan untuk panduan masuk.';
    }

    // Pesan gagal-kirim ("Pendaftaran berhasil, tetapi tautan verifikasi gagal
    // dikirim...") dihapus — cabang gagal-kirim register kini membalas pesan sukses
    // generik yang sama (pesanStatusRegister()).

    /** Pesan bila login ditolak karena email belum terverifikasi: akun baru wajib
     * membuktikan email milik sendiri sebelum aktif. */
    private static function pesanLoginBelumTerverifikasi(): string
    {
        return 'Akun Anda belum aktif — silakan verifikasi alamat email Anda terlebih dahulu. Buka halaman verifikasi email (/email/verifikasi), masukkan kode '.max(4, (int) config('otp.length', 6)).' digit dari inbox Anda, atau minta kode baru lewat formulir kirim ulang di halaman itu.';
    }

    /** Pesan kirim-ulang tamu — satu pesan yang sama untuk email terdaftar/belum,
     * sudah/belum terverifikasi (anti-enumerasi): tidak membocorkan apakah email itu
     * punya akun. */
    // Hunt 29 S2: redaksi KONDITIONAL yang sama untuk semua cabang tamu
    // (anti-enumerasi terjaga) — bila kena jeda 60 detik/kuota/mailer
    // ditolak, tidak ada kode baru dan kode lama MASIH berlaku, jadi
    // flash tidak boleh mengklaim kode baru terkirim/kode lama hangus.
    private const GUEST_RESEND_MESSAGE = 'Bila email Anda terdaftar dan belum terverifikasi, permintaan kode baru sudah diproses; bila kode baru terkirim, kode sebelumnya (bila ada) tidak berlaku lagi. Bila pengiriman tertunda, kode sebelumnya yang masih berlaku tetap bisa dipakai.';

    /** Pesan bila kode verifikasi salah / tidak ada / kedaluwarsa — generik yang sama
     * untuk ketiganya (anti-enumerasi + tidak membocorkan apakah ada kode aktif untuk
     * email itu). */
    private const VERIFICATION_CODE_INVALID_MESSAGE = 'Kode verifikasi tidak valid atau sudah kedaluwarsa.';

    // Batas kirim-ulang kode verifikasi per email: maks. 10 kirim-ulang/jam/email, jeda
    // minimum 60 detik antar kirim-ulang — tanpa ini inbox korban bisa dibanjiri lewat
    // jalur kirim-ulang tamu.
    private const VERIFIKASI_KIRIM_ULANG_MAKS_PER_JAM = 10;

    private const VERIFIKASI_KIRIM_ULANG_JENDELA_DETIK = 3600;

    private const VERIFIKASI_KIRIM_ULANG_JEDA_DETIK = 60;

    public function __construct(private OtpSender $otpSender) {}

    /** Kenakan lockout progresif pada pasangan (email, IP): durasi naik 15 → 30 → 60 menit
     * tiap penguncian ulang dalam 24 jam, lalu bersihkan penghitung percobaan supaya
     * jendela hitung mulai dari nol lagi. */
    private static function kenakanLockout(string $kunciTerkunci, string $kunciHitung, string $kunciPercobaan): void
    {
        $berapaKali = RateLimiter::attempts($kunciHitung) + 1;
        RateLimiter::hit($kunciHitung, LockoutProgresif::MASA_HITUNG_DETIK);
        RateLimiter::hit($kunciTerkunci, LockoutProgresif::durasi($berapaKali));
        RateLimiter::clear($kunciPercobaan);
    }

    /** Pesan lockout dengan sisa waktu dari RateLimiter (menit, dibulatkan ke atas) —
     * penguncian pertama 15 menit, kedua 30 menit, ketiga dan seterusnya 60 menit. */
    private static function pesanLockout(string $kunciTerkunci, string $awalPesan): string
    {
        $menit = max(1, (int) ceil(RateLimiter::availableIn($kunciTerkunci) / 60));

        return $awalPesan.' Coba lagi setelah '.$menit.' menit.';
    }

    /** Hunt 22 r12: staf must_change ditolak di semua halaman/POST auth
     * (GET maupun POST sama) dan diarahkan ke Pengaturan — ganti akun
     * bukan jalan keluar. Keluar (logout) dan /darurat tidak lewat sini. */
    private function tolakBilaWajibGantiSandi(Request $request)
    {
        if (! GerbangMasuk::adminWajibGantiSandi()) {
            return null;
        }

        $pesan = 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.';

        if (! $request->isMethod('GET')) {
            $pesan = 'Kiriman Anda belum tersimpan. '.$pesan;
        }

        return redirect()->route('admin.settings')->with('error', $pesan);
    }

    /** Kembalikan satu slot reservasi jeda + kuota kirim-ulang verifikasi
     * (Hunt 22 M1) — hanya pengiriman yang terbukti tidak terkirim, di
     * bawah kunci per-email, dan hanya bila penghitung masih > 0.
     * Hunt 23 A-r03: hanya bila masih dalam jendela jeda reservasi itu
     * sendiri ($padaReservasi + 60 detik) — SMTP yang gagal sesudah
     * >60 detik tidak boleh menghapus jeda/kuota kiriman berikutnya
     * yang sudah mereservasi slotnya sendiri; slot basi hangus
     * (gagal-tertutup, bukan celah banjir). */
    private static function kembalikanSlotVerifikasi(string $email, ?int $padaReservasi): void
    {
        if ($padaReservasi === null
            || now()->timestamp - $padaReservasi >= self::VERIFIKASI_KIRIM_ULANG_JEDA_DETIK) {
            return;
        }

        try {
            GerbangMasuk::denganKunciEmail('verifikasi-kirim-kunci', $email, function () use ($email) {
                if (RateLimiter::attempts('verifikasi-kirim-ulang-jeda:'.$email) > 0) {
                    RateLimiter::decrement('verifikasi-kirim-ulang-jeda:'.$email, self::VERIFIKASI_KIRIM_ULANG_JEDA_DETIK);
                }

                if (RateLimiter::attempts('verifikasi-kirim-ulang-global:'.$email) > 0) {
                    RateLimiter::decrement('verifikasi-kirim-ulang-global:'.$email, self::VERIFIKASI_KIRIM_ULANG_JENDELA_DETIK);
                }
            });
        } catch (LockTimeoutException) {
            Log::warning('Kembalikan slot kirim ulang verifikasi gagal: kunci sibuk', ['email' => $email]);
        }
    }

    /** Reservasi satu slot percobaan login warga SEBELUM Hash::check
     * (Hunt 22 M1, pola sama AdminAuthController): cek lockout + ambang +
     * hit penghitung per-(email, IP) dan global atomik di bawah kunci
     * per-email. Ambang diperiksa SEBELUM menambah, jadi percobaan yang
     * masih dalam anggaran (termasuk kata sandi benar pada slot terakhir)
     * tetap dievaluasi; kata sandi benar membersihkan penghitung.
     * Mengembalikan kunci lockout penolak, atau null bila tereservasi. */
    private function reservasiPercobaanLogin(string $kunciPercobaan, string $kunciTerkunci, string $kunciHitung, string $email, string $ip, string $kunciGlobalPercobaan, string $kunciGlobalTerkunci, string $kunciGlobalHitung): ?string
    {
        try {
            return GerbangMasuk::denganKunciEmail('masuk-login-kunci', $email, function () use ($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung) {
                if (RateLimiter::tooManyAttempts($kunciTerkunci, 1)) {
                    Log::warning('Login warga ditolak: lockout', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

                    return $kunciTerkunci;
                }

                if (RateLimiter::tooManyAttempts($kunciGlobalTerkunci, 1)) {
                    Log::warning('Login warga ditolak: lockout global', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

                    return $kunciGlobalTerkunci;
                }

                // Anggaran habis oleh reservasi sebelumnya: kenakan
                // lockout sekarang, percobaan ini tidak dievaluasi.
                $terkunci = false;

                if (RateLimiter::attempts($kunciPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN) {
                    self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                    $terkunci = true;
                }

                if (RateLimiter::attempts($kunciGlobalPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                    self::kenakanLockout($kunciGlobalTerkunci, $kunciGlobalHitung, $kunciGlobalPercobaan);
                    $terkunci = true;
                }

                if ($terkunci) {
                    Log::warning('Login warga ditolak: lockout tercapai', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

                    return $kunciTerkunci;
                }

                RateLimiter::hit($kunciPercobaan, LockoutProgresif::JENDELA_DETIK);
                RateLimiter::hit($kunciGlobalPercobaan, LockoutProgresif::JENDELA_DETIK);

                return null;
            });
        } catch (LockTimeoutException) {
            // Gagal-tertutup, tetapi jujur: ini bukan lockout (Hunt 23 B-r8).
            Log::warning('Login warga ditolak: kunci reservasi sibuk', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

            return self::PENOLAK_SIBUK;
        }
    }

    /** Lupa kata sandi — alur dua langkah dengan OTP (bug; menggantikan alur satu-form
     * lama yang hanya memakai email + WA — itu cukup untuk mengambil alih akun). OTP
     * sekali pakai, maks. 5 tebakan salah. */
    public function showForgotPassword(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        // Tautan "Kirim ulang kode" di langkah 2 kembali ke langkah 1: hapus email dari
        // session supaya warga memasukkan ulang email + WA (dan rate limit langkah 1
        // berlaku lagi).
        if ($request->boolean('ulang')) {
            $request->session()->forget(['password_reset_email', 'password_reset_request_email']);
        }

        // Anti-enumerasi langkah tidak dipilih dari cocok/tidaknya email+WA. Email
        // tersamar yang ditampilkan berasal dari input pengguna, bukan dari data
        // tersimpan, supaya tidak membocorkan apakah akun itu ada.
        $email = $request->session()->get('password_reset_email')
            ?? $request->session()->get('password_reset_request_email');

        return view('auth.forgot-password', [
            'step' => $email ? 2 : 1,
            'emailTersamar' => $email ? self::maskEmail($email) : null,
            // Soal captcha langkah 1 — hanya dipakai form langkah 1.
            'captchaQuestion' => SimpleCaptcha::pastikan($request, 'otp'),
        ]);
    }

    /** Langkah 1 — minta kode OTP. Anti-enumerasi: respons sama untuk email ada/tidak ada
     * dan WA cocok/tidak. */
    public function requestOtp(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        // Awal request untuk padKeTotal() — kedua cabang (cocok/tidak-cocok) dipad ke
        // total waktu yang sama.
        $awal = microtime(true);

        $validated = $request->validate([
            'email' => ['required', 'email'],
            // Terima 08... / 62... / +62... — '+' dibuang normalisasi.
            'whatsapp' => ['required', 'string', 'regex:/^\+?(08\d{8,13}|62\d{8,13})$/'],
            'captcha' => ['required', 'string'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
            'whatsapp.required' => 'Nomor WhatsApp wajib diisi.',
            'whatsapp.regex' => 'Nomor WhatsApp tidak valid. Gunakan format 08..., 62..., atau +62...',
            'captcha.required' => SimpleCaptcha::PESAN_WAJIB,
        ]);

        // Gagal captcha tidak menyentuh RateLimiter dan tidak membocorkan apa pun (pesan
        // generik). Pesan captcha dibedakan soal kedaluwarsa memakai PESAN_KEDALUWARSA,
        // jawaban salah PESAN_SALAH.
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'otp')) !== null) {
            return back()->withErrors([
                'captcha' => $pesanCaptcha,
            ])->withInput($request->only('email', 'whatsapp'));
        }

        // Normalisasi email: huruf kecil + tanpa spasi — SQLite '=' case-sensitive, jadi
        // 'Admin@Contoh.id' dan 'admin@contoh.id' harus jadi satu kunci lockout yang
        // sama.
        $email = Str::lower(trim($validated['email']));
        $ip = $request->ip();
        $kunciPercobaan = 'reset-otp:'.$email.':'.$ip;
        $kunciTerkunci = $kunciPercobaan.':kunci';
        $kunciHitung = $kunciPercobaan.':kunci-ke';

        // Lockout progresif per (email, IP) — kunci terpisah supaya jendela hitung 1 jam
        // tidak ikut memanjang.
        if (RateLimiter::tooManyAttempts($kunciTerkunci, 1)) {
            Log::warning('Permintaan OTP ditolak: lockout', ['email' => $email, 'ip' => $ip, 'hasil' => 'lockout']);

            // Cabang lockout ikut dipad ke lantai yang sama — tanpa ini penyerang yang
            // berbagi IP/NAT dengan korban bisa membedakan "terkunci" (cepat) dari cabang
            // lain.
            self::padKeTotal($awal);

            return back()->withErrors([
                'email' => self::pesanLockout($kunciTerkunci, 'Terlalu banyak permintaan kode OTP.'),
            ])->withInput($request->only('email', 'whatsapp'));
        }

        // Kecocokan email+WA diperiksa dulu penghitung per-(email, IP) di bawah hanya
        // dihitung bila cocok. Dan tebakan benar itulah yang mengisi kuota. Membaca
        // $user->whatsapp di sini aman.
        $user = User::where('email', $email)->first();
        // Tolak juga WA degeneratif yang hasil normalisasinya '' (akun lama ber-WA ''.
        // Dampak terbatas: OTP tetap dikirim ke email terdaftar, bukan ke penyerang
        $cocok = $user !== null && $user->whatsapp !== null
            && Report::normalisasiWa($user->whatsapp) !== ''
            && hash_equals(
                Report::normalisasiWa($user->whatsapp),
                Report::normalisasiWa($validated['whatsapp'])
            );

        // Penghitung per-(email, IP) — hanya bila cocok.
        if ($cocok) {
            RateLimiter::hit($kunciPercobaan, self::OTP_REQUEST_WINDOW_SECONDS);

            if (RateLimiter::attempts($kunciPercobaan) >= self::otpMaxRequestsPerHour()) {
                self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                Log::warning('Permintaan OTP ditolak: lockout tercapai', ['email' => $email, 'ip' => $ip, 'hasil' => 'lockout']);

                // Pad seperti cabang lockout di atas.
                self::padKeTotal($awal);

                return back()->withErrors([
                    'email' => self::pesanLockout($kunciTerkunci, 'Terlalu banyak permintaan kode OTP.'),
                ])->withInput($request->only('email', 'whatsapp'));
            }
        }

        // Batas global per email — kunci tanpa IP. Dihitung hanya bila email+WA cocok.
        // Dan tebakan benar itulah yang mengisi kuota.
        if ($cocok) {
            $kunciGlobal = 'reset-otp-global:'.$email;
            RateLimiter::hit($kunciGlobal, self::OTP_GLOBAL_REQUEST_WINDOW_SECONDS);

            if (RateLimiter::attempts($kunciGlobal) >= self::otpMaxRequestsPerHour()) {
                Log::warning('Permintaan OTP ditolak: batas global per email', ['email' => $email, 'ip' => $ip, 'hasil' => 'lockout']);

                // Pad seperti cabang lockout di atas.
                self::padKeTotal($awal);

                return back()->withErrors([
                    'email' => self::pesanLockout($kunciGlobal, 'Terlalu banyak permintaan kode OTP.'),
                ])->withInput($request->only('email', 'whatsapp'));
            }
        }

        // Tidak cocok: jangan buat OTP, jangan bocorkan apa pun. Tanpa pernah mengisi
        // password_reset_email (yang menandai "data cocok").
        if (! $cocok) {
            Log::warning('Permintaan OTP gagal: data tidak cocok', ['email' => $email, 'ip' => $ip, 'hasil' => 'gagal']);

            // Cabang ini tidak mengirim OTP, tapi mengirim satu email decoy lewat mailer
            // yang sama ke alamat pengirim aplikasi sendiri
            // (config('mail.from.address')).
            self::kirimDecoyOtp();

            // Cabang ini tidak mengirim email (cepat) tapi pesannya sama dengan cabang
            // cocok yang mengirim via SMTP (lambat) — pad ke total yang sama supaya waktu
            // responsnya tidak membocorkan kecocokan.
            self::padKeTotal($awal);

            $request->session()->put('password_reset_request_email', $email);

            return redirect()->route('password.request')
                ->with('status', self::pesanOtpTerkirim());
        }

        // Panjang OTP dari config: 'otp.length' kini dibaca di sini dan di validasi
        // resetPassword — bukan hardcode 6 digit. Digit pertama bukan nol, jadi
        // panjangnya persis.
        $panjangOtp = max(4, (int) config('otp.length', 6));
        $otp = (string) random_int((int) (10 ** ($panjangOtp - 1)), (int) (10 ** $panjangOtp - 1));

        // Hash::make (bcrypt 12 ronde di produksi, ~250 ms) dihitung sebelum transaksi —
        // di dalam transaksi ia menahan kunci tulis SQLite selama hashing.
        $otpHash = Hash::make($otp);

        // Hanya satu OTP aktif per email. OTP terpakai sudah mati dan tidak diperlukan
        // lagi. Barisnya harus hilang supaya unique index tidak menolak OTP baru, lalu
        // buat yang baru, keduanya dalam satu transaksi.
        try {
            // (diperkuat): 3 percobaan — begin immediate supaya dua request bersamaan
            // terserialisasi (DB::transaction biasa = begin deferred di PHP < 8.4, jadi
            // cek-ulang OTP sekali-pakai tidak terserialisasi).
            ImmediateTransaction::run(function () use ($email, $otpHash) {
                PasswordResetOtp::where('email', $email)->delete();

                PasswordResetOtp::create([
                    'email' => $email,
                    // Hanya hash yang disimpan — OTP polos tidak pernah ditulis ke
                    // database dan tidak pernah ke log.
                    'otp_hash' => $otpHash,
                    'expires_at' => now()->addMinutes((int) config('otp.expires_minutes', 10)),
                    'attempts' => 0,
                    'used_at' => null,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            Log::info('Permintaan OTP bersamaan: OTP sudah dibuat request lain', ['email' => $email, 'ip' => $ip, 'hasil' => 'bersamaan']);

            // Email tetap di session — OTP yang aktif adalah milik request pemenang, dan
            // langkah 2 memakainya. Cabang ini membalas pesan sukses yang sama — pad ke
            // total yang sama seperti cabang lain.
            self::padKeTotal($awal);

            $request->session()->put('password_reset_email', $email);
            $request->session()->put('password_reset_request_email', $email);

            return redirect()->route('password.request')
                ->with('status', self::pesanOtpTerkirim());
        }

        // Kontrak OtpSender send() mengembalikan bool — false = pengiriman gagal tertutup
        // (tanpa fallback ke log).
        $terkirim = $this->otpSender->send(
            Report::normalisasiWa($user->whatsapp),
            $otp,
            $email
        );

        if (! $terkirim) {
            // OTP yatim sudah dihapus sender (idempotent); hapus lagi di sini supaya
            // tidak ada sisa bila sender tidak melakukannya.
            PasswordResetOtp::where('email', $email)
                ->whereNull('used_at')
                ->delete();

            Log::warning('Permintaan OTP gagal: pengiriman gagal', ['email' => $email, 'ip' => $ip, 'hasil' => 'gagal_kirim']);

            // Cabang gagal-kirim dulu membalas pesan berbeda ("Kode OTP gagal dikirim")
            // tanpa pad. Saat SMTP down, pesan + respons cepat itu membocorkan bahwa
            // email+WA cocok (cabang ini hanya tercapai bila OTP sudah dibuat).
            self::padKeTotal($awal);

            $request->session()->put('password_reset_request_email', $email);

            return redirect()->route('password.request')
                ->with('status', self::pesanOtpTerkirim());
        }

        Log::info('Permintaan OTP terkirim', ['email' => $email, 'ip' => $ip, 'hasil' => 'terkirim']);

        // Email hanya di session — tidak pernah di URL. Simpan juga email permintaan
        // (sama dengan email ini bila cocok) supaya showForgotPassword menampilkan
        // langkah 2 dari satu sumber.
        self::padKeTotal($awal);

        $request->session()->put('password_reset_email', $email);
        $request->session()->put('password_reset_request_email', $email);

        return redirect()->route('password.request')
            ->with('status', self::pesanOtpTerkirim());
    }

    /** Langkah 2 — verifikasi OTP + ganti kata sandi baru. Email diambil dari session
     * (bukan dari input): bila session hilang, warga dikembalikan ke langkah 1. */
    public function resetPassword(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $email = $request->session()->get('password_reset_email');

        if (! is_string($email) || $email === '') {
            // Anti-enumerasi warga yang sampai ke langkah 2 dari email+WA yang tidak
            // cocok (hanya password_reset_request_email yang ada) harus mendapat respons
            // yang sama seperti OTP salah.
            if ($request->session()->has('password_reset_request_email')) {
                return back()->withErrors([
                    'otp' => self::OTP_INVALID_MESSAGE,
                ])->withInput($request->only('otp'));
            }

            return redirect()->route('password.request')
                ->withErrors(['email' => 'Sesi reset kata sandi sudah berakhir. Silakan minta kode OTP baru.']);
        }

        // Panjang OTP dinamis dari config — sama dengan yang dipakai generate di
        // requestOtp.
        $panjangOtp = max(4, (int) config('otp.length', 6));

        $validated = $request->validate([
            'otp' => ['required', 'string', 'regex:/^\d{'.$panjangOtp.'}$/'],
            // Aturan bawaan AppServiceProvider: min. 12 + campuran.
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ], [
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.regex' => 'Kode OTP harus '.$panjangOtp.' digit angka.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        $otpRecord = PasswordResetOtp::where('email', $email)
            ->whereNull('used_at')
            ->latest()
            ->first();

        // Tidak ada OTP aktif / sudah dipakai / kedaluwarsa — pesan generik yang sama
        // untuk ketiganya.
        if ($otpRecord === null || ! $otpRecord->isUsable()) {
            // Dummy Hash::check supaya jalur early-return ini tidak lebih cepat ~250 ms
            // dari jalur OTP hidup (yang menjalankan Hash::check). Tanpa ini keberadaan
            // OTP bisa ditebak dari waktu respons.
            Hash::check($validated['otp'], self::DUMMY_PASSWORD_HASH);

            Log::warning('Reset kata sandi gagal: OTP tidak valid', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'otp_tidak_valid']);

            // withInput kolom OTP tidak boleh kosong sesudah gagal — view memakai
            // old('otp'). Hanya 'otp' yang di-flash (kata sandi tidak pernah).
            return back()->withErrors([
                'otp' => self::OTP_INVALID_MESSAGE,
            ])->withInput($request->only('otp'));
        }

        // Klaim satu slot tebakan secara atomik bersyarat sebelum Hash::check. Klaim
        // diikat ke baris ini: OTP diganti bersamaan -> klaim gagal.
        $diklaim = PasswordResetOtp::whereKey($otpRecord->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', (int) config('otp.max_attempts', 5))
            ->increment('attempts');

        if ($diklaim === 0) {
            Hash::check($validated['otp'], self::DUMMY_PASSWORD_HASH);
            Log::warning('Reset kata sandi gagal: OTP tidak valid', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'otp_tidak_valid']);

            return back()->withErrors([
                'otp' => self::OTP_INVALID_MESSAGE,
            ])->withInput($request->only('otp'));
        }

        if (! Hash::check($validated['otp'], $otpRecord->otp_hash)) {
            // Baca ulang dari database: nilai attempts sesudah klaim atomik di atas
            // (termasuk klaim tebakan bersamaan).
            $segar = $otpRecord->fresh();

            if ($segar === null) {
                return back()->withErrors([
                    'otp' => self::OTP_INVALID_MESSAGE,
                ])->withInput($request->only('otp'));
            }

            // 5 tebakan salah → OTP hangus, warga harus minta baru.
            if ($segar->attempts >= (int) config('otp.max_attempts', 5)) {
                $segar->update(['used_at' => now()]);
                Log::warning('Reset kata sandi gagal: OTP hangus', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'otp_hangus']);

                return back()->withErrors([
                    'otp' => self::OTP_TOO_MANY_ATTEMPTS_MESSAGE,
                ])->withInput($request->only('otp'));
            }

            Log::warning('Reset kata sandi gagal: OTP salah', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'otp_salah']);

            return back()->withErrors([
                'otp' => self::OTP_INVALID_MESSAGE,
            ])->withInput($request->only('otp'));
        }

        $user = User::where('email', $email)->firstOrFail();
        $currentSessionId = $request->session()->getId();

        // Hash::make (bcrypt 12 ronde di produksi, ~250 ms) dihitung sebelum transaksi.
        // Di dalam transaksi ia menahan kunci tulis SQLite selama hashing (kelas bug yang
        // sama dengan yang hanya memperbaiki requestOtp).
        $hashBaru = Hash::make($validated['password']);

        // Ganti kata sandi + tandai OTP terpakai + cabut semua sesi lain dalam satu
        // transaksi: OTP baru ditandai terpakai sesudah kata sandi baru tersimpan. 3
        // percobaan.
        $resetBerhasil = ImmediateTransaction::run(function () use ($user, $otpRecord, $hashBaru, $currentSessionId) {
            // Hunt 23 A-S2/B-S5: kunci baris OTP (no-op di SQLite,
            // serial di MySQL) untuk cek + tandai sekali-pakai.
            $segar = PasswordResetOtp::whereKey($otpRecord->id)->lockForUpdate()->first();

            if ($segar === null || $segar->used_at !== null) {
                return false;
            }

            // Cast 'hashed' di User: $hashBaru sudah hash, tidak di-hash ulang.
            $user->password = $hashBaru;
            // Rotasi remember_token — mencabut cookie "ingat saya" di perangkat lain
            // (bersama kata sandi baru, yang membuat hash kata sandi di sesi/recaller
            // lain tidak cocok lagi).
            $user->remember_token = Str::random(60);
            $user->save();

            // Tandai terpakai pada baris segar yang baru dibaca ulang — bukan $otpRecord
            // basi dari luar transaksi.
            $segar->used_at = now();
            $segar->save();

            // Sesi guard web milik user ini di perangkat lain.
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $currentSessionId)
                ->delete();

            // Jangan lagi menghapus semua sesi ber-user_id NULL. Sesi NULL itu milik
            // admin (login hanya lewat guard 'admin'. Yang dicabut di sini hanya sesi
            // guard admin milik warga ini sendiri.

            return true;
        }, 3);

        // OTP sudah terpakai oleh reset lain yang menang duluan — tolak rapi dengan pesan
        // generik yang sama, bukan sukses palsu.
        if (! $resetBerhasil) {
            Log::warning('Reset kata sandi gagal: OTP sudah terpakai', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'otp_sudah_terpakai']);

            return back()->withErrors([
                'otp' => self::OTP_INVALID_MESSAGE,
            ])->withInput($request->only('otp'));
        }

        // Cabut sesi guard admin milik user ini saja; sesi admin lain/tamu/anonim tidak
        // tersentuh.
        self::cabutSesiAdminMilikUser($user->id, $currentSessionId);

        // Tidak ada lagi trik login-sementara ke guard 'admin' (dulu:
        // Auth::guard('admin')->login($user) lalu logoutOtherDevices + logout). Trik itu
        // menimpa lalu menghapus sesi guard admin di browser yang sama.

        // Regenerasi sesi sesudah reset berhasil — konsisten dengan
        // updatePassword/updateEmail admin yang sudah regenerate.
        $request->session()->regenerate();

        Log::info('Reset kata sandi berhasil', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'berhasil']);

        $request->session()->forget(['password_reset_email', 'password_reset_request_email']);

        return redirect()->route('auth.login')
            ->with('status', 'Kata sandi berhasil direset. Silakan masuk dengan kata sandi baru Anda.');
    }

    /** Decode payload satu baris tabel sessions jadi array atribut sesi, atau null bila
     * gagal. Ubah kedua salinan (Admin/Auth) bersamaan. */
    private static function dekodePayloadSesi(?string $payload): ?array
    {
        if (! is_string($payload) || $payload === '') {
            return null;
        }

        $mentah = base64_decode($payload, true);

        if ($mentah === false) {
            return null;
        }

        $teks = null;

        if ((bool) config('session.encrypt', false)) {
            try {
                $hasil = Crypt::decrypt($mentah);
                $teks = is_string($hasil) ? $hasil : null;
            } catch (\Throwable) {
                $teks = null;
            }

            // Baris yang ditulis saat encrypt masih false (mis. konfigurasi berubah di
            // tengah jalan) — coba sebagai JSON polos sebelum menyerah.
            if ($teks === null) {
                $teks = $mentah;
            }
        } else {
            $teks = $mentah;

            // Baris yang ditulis saat encrypt masih true — coba decrypt bila teksnya
            // bukan JSON polos.
            if (! str_starts_with(ltrim($teks), '{')) {
                try {
                    $hasil = Crypt::decrypt($mentah);
                    if (is_string($hasil)) {
                        $teks = $hasil;
                    }
                } catch (\Throwable) {
                    // Tetap pakai teks mentah; json_decode di bawah gagal dan
                    // mengembalikan null.
                }
            }
        }

        if (! is_string($teks)) {
            return null;
        }

        $atribut = json_decode($teks, true);

        return is_array($atribut) ? $atribut : null;
    }

    /** Id pemilik sesi guard admin dari atribut sesi yang sudah di-decode, atau null bila
     * sesi ini bukan sesi admin. Untuk guard 'admin' kuncinya berawalan 'login_admin_'
     * dan nilainya id admin itu. */
    private static function idAdminDariPayload(array $atribut): ?int
    {
        foreach ($atribut as $kunci => $nilai) {
            if (str_starts_with((string) $kunci, 'login_admin_') && is_numeric($nilai)) {
                return (int) $nilai;
            }
        }

        return null;
    }

    /** Cabut sesi guard admin milik user ini saja; sesi admin lain/tamu/anonim tidak
     * tersentuh. */
    private static function cabutSesiAdminMilikUser(int $userId, string $sesiBerjalan): void
    {
        // Hunt 25 A-r04: pindai per potongan (lazyById, aman sambil
        // menghapus) dan hanya sesi dalam masa hidup — payload sesi
        // tamu kedaluwarsa tidak ikut di-decode tanpa batas.
        $baris = DB::table('sessions')->whereNull('user_id')
            ->where('last_activity', '>=', now()->timestamp - max(1, (int) config('session.lifetime', 120)) * 60)
            ->lazyById(500, 'id');

        foreach ($baris as $row) {
            if ($row->id === $sesiBerjalan) {
                continue;
            }

            $atribut = self::dekodePayloadSesi($row->payload);

            // Tidak bisa di-decode → fail-closed: hapus (sama seperti
            // AdminController::cabutSesiAdminLain).
            if ($atribut === null) {
                DB::table('sessions')->where('id', $row->id)->delete();

                continue;
            }

            if (self::idAdminDariPayload($atribut) === $userId) {
                DB::table('sessions')->where('id', $row->id)->delete();
            }
        }
    }

    /** Samarkan email untuk ditampilkan di langkah 2 (mis. ih****@contoh.id). */
    private static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return substr($local, 0, 2).'****@'.$domain;
    }

    /** Halaman input kode verifikasi email. Yang sudah terverifikasi diarahkan ke Beranda; yang belum (masuk maupun tamu) melihat formulir email + kode 6 digit. */
    public function showVerificationCodeForm(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $user = $request->user();

        if ($user !== null && $user->hasVerifiedEmail()) {
            return redirect()->route('home');
        }

        // register/kirim-ulang redirect ke sini supaya warga tidak mengetik ulang
        // emailnya. Email prefill dibawa session flash, bukan query string ?email= —
        // alamat email warga tidak boleh mengendap di riwayat browser /access log.
        $emailPrefill = $user?->email;
        if ($emailPrefill === null) {
            $flash = Str::lower(trim((string) $request->session()->get('email_verifikasi_prefill', '')));
            $emailPrefill = filter_var($flash, FILTER_VALIDATE_EMAIL) !== false ? $flash : null;
        }

        // Hitung mundur hanya dari penanda sesi. Hunt 30 S1: penanda
        // disetel di SEMUA cabang daftar/kirim-ulang tamu (terkirim,
        // decoy, jeda/kuota, gagal SMTP) dengan cap dari awal
        // permintaan yang sama polanya — tampil/tidak tampil dan nilai
        // ts-nya tidak membocorkan keberadaan/status akun
        // (anti-enumerasi). Cabang tamu/daftar berredaksi kondisional;
        // hanya kirim-ulang login terkonfirmasi yang redaksinya pasti.
        // Penanda lama tanpa flag kondisional diperlakukan kondisional
        // (arah aman: tidak mengklaim kode baru pasti terkirim).
        $penanda = $request->session()->get('kode_verifikasi_kedaluwarsa');
        $kedaluwarsaKode = is_array($penanda)
            && ($penanda['email'] ?? null) === $emailPrefill
            && (int) ($penanda['ts'] ?? 0) > now()->timestamp
            ? (int) $penanda['ts'] : null;

        return view('auth.verify-email-code', [
            'email' => $emailPrefill,
            'kedaluwarsaKode' => $kedaluwarsaKode,
            'kedaluwarsaKondisional' => ! is_array($penanda) || ($penanda['kondisional'] ?? true) !== false,
        ]);
    }

    /** Verifikasi kode email 6 digit: tebakan salah +1 secara atomik, 5 kali salah kode
     * hangus. Pesan generik untuk semua kegagalan. */
    public function verifyEmailCode(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $panjangKode = max(4, (int) config('otp.length', 6));

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'kode' => ['required', 'string', 'regex:/^\d{'.$panjangKode.'}$/'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
            'kode.required' => 'Kode verifikasi wajib diisi.',
            'kode.regex' => 'Kode verifikasi harus '.$panjangKode.' digit angka.',
        ]);

        $email = Str::lower(trim($validated['email']));
        $user = User::where('email', $email)->first();
        $record = EmailVerificationCode::where('email', $email)
            ->whereNull('used_at')
            ->latest()
            ->first();

        // Tidak ada akun / tidak ada kode aktif / sudah dipakai /kedaluwarsa — pesan
        // generik yang sama untuk semuanya.
        if ($user === null || $record === null || ! $record->isUsable()) {
            // Dummy Hash::check supaya jalur early-return ini tidak lebih cepat ~250 ms
            // dari jalur kode hidup (pola yang sama dengan resetPassword).
            Hash::check($validated['kode'], self::DUMMY_PASSWORD_HASH);

            Log::warning('Verifikasi email gagal: kode tidak valid', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'kode_tidak_valid']);

            return back()->withErrors([
                'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
            ])->withInput($request->only('email', 'kode'));
        }

        // Akun yang sudah terverifikasi tidak lagi dinyatakan sukses tanpa memeriksa kode
        // — cabang itu menjadi oracle status verifikasi (kode apa pun dibalas sukses).

        // Batas tebakan per email (meniru pola login /LockoutProgresif): kunci
        // per-(email, IP) 15 tebakan gagal/jam + kunci global per email 30 tebakan
        // gagal/jam, keduanya dengan lockout progresif 15 → 30 → 60 menit.
        $ip = $request->ip();
        $kunciPercobaan = 'verifikasi-kode:'.$email.':'.$ip;
        $kunciTerkunci = $kunciPercobaan.':kunci';
        $kunciHitung = $kunciPercobaan.':kunci-ke';
        $kunciGlobalPercobaan = 'verifikasi-kode-global:'.$email;
        $kunciGlobalTerkunci = $kunciGlobalPercobaan.':kunci';
        $kunciGlobalHitung = $kunciGlobalPercobaan.':kunci-ke';

        if (RateLimiter::tooManyAttempts($kunciTerkunci, 1)) {
            Log::warning('Verifikasi email ditolak: lockout', ['email' => $email, 'ip' => $ip, 'hasil' => 'lockout']);

            return back()->withErrors([
                'kode' => self::pesanLockout($kunciTerkunci, 'Terlalu banyak percobaan verifikasi.'),
            ])->withInput($request->only('email', 'kode'));
        }

        if (RateLimiter::tooManyAttempts($kunciGlobalTerkunci, 1)) {
            Log::warning('Verifikasi email ditolak: lockout global', ['email' => $email, 'ip' => $ip, 'hasil' => 'lockout']);

            return back()->withErrors([
                'kode' => self::pesanLockout($kunciGlobalTerkunci, 'Terlalu banyak percobaan verifikasi.'),
            ])->withInput($request->only('email', 'kode'));
        }

        // Klaim satu slot tebakan secara atomik bersyarat sebelum Hash::check (pola yang
        // sama dengan resetPassword + KodeMasukService) — tebakan paralel di atas batas
        // per kode ditolak tanpa dievaluasi.
        $diklaim = EmailVerificationCode::whereKey($record->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', (int) config('otp.max_attempts', 5))
            ->increment('attempts');

        if ($diklaim === 0) {
            Hash::check($validated['kode'], self::DUMMY_PASSWORD_HASH);
            Log::warning('Verifikasi email gagal: kode tidak valid', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'kode_tidak_valid']);

            return back()->withErrors([
                'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
            ])->withInput($request->only('email', 'kode'));
        }

        if (! Hash::check($validated['kode'], $record->code_hash)) {
            // Baca ulang dari database — pemeriksaan ambang 5 harus memakai nilai
            // attempts sebenarnya sesudah klaim.
            $segar = $record->fresh();

            if ($segar === null) {
                return back()->withErrors([
                    'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
                ])->withInput($request->only('email', 'kode'));
            }

            // Tebakan salah mengisi penghitung per-(email, IP) dan global per email (pola
            // catatLoginGagal) — anggaran ini lintas kode, jadi kirim-ulang tidak
            // me-resetnya.
            RateLimiter::hit($kunciPercobaan, LockoutProgresif::JENDELA_DETIK);

            if (RateLimiter::attempts($kunciPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN) {
                self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                Log::warning('Verifikasi email gagal: lockout tercapai', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'lockout']);

                return back()->withErrors([
                    'kode' => self::pesanLockout($kunciTerkunci, 'Terlalu banyak percobaan verifikasi.'),
                ])->withInput($request->only('email', 'kode'));
            }

            RateLimiter::hit($kunciGlobalPercobaan, LockoutProgresif::JENDELA_DETIK);

            if (RateLimiter::attempts($kunciGlobalPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                self::kenakanLockout($kunciGlobalTerkunci, $kunciGlobalHitung, $kunciGlobalPercobaan);
                Log::warning('Verifikasi email gagal: lockout global tercapai', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'lockout']);

                return back()->withErrors([
                    'kode' => self::pesanLockout($kunciGlobalTerkunci, 'Terlalu banyak percobaan verifikasi.'),
                ])->withInput($request->only('email', 'kode'));
            }

            // 5 tebakan salah → kode hangus, warga harus minta baru. Pesan kode hangus
            // disamakan dengan pesan generik (bedakan hanya di log, 'hasil' =>
            // 'kode_hangus' di bawah).
            if ($segar->attempts >= (int) config('otp.max_attempts', 5)) {
                $segar->update(['used_at' => now()]);
                Log::warning('Verifikasi email gagal: kode hangus', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'kode_hangus']);

                return back()->withErrors([
                    'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
                ])->withInput($request->only('email', 'kode'));
            }

            Log::warning('Verifikasi email gagal: kode salah', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'kode_salah']);

            return back()->withErrors([
                'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
            ])->withInput($request->only('email', 'kode'));
        }

        // Tandai kode terpakai + verifikasi akun dalam satu transaksi, dengan cek-ulang
        // single-use di dalamnya (pola di resetPassword): dua verifikasi bersamaan dengan
        // kode yang sama tidak boleh dua-duanya lolos.
        $verifikasiBerhasil = ImmediateTransaction::run(function () use ($user, $record) {
            // Hunt 23 A-S2/B-S5: kunci baris kode (no-op di SQLite,
            // serial di MySQL) — cek used_at + tandai terpakai tidak
            // bisa disela verifikasi bersamaan dengan kode yang sama.
            $segar = EmailVerificationCode::whereKey($record->id)->lockForUpdate()->first();

            // Attempts boleh sudah mencapai batas oleh klaim kita sendiri — yang
            // menentukan hanya belum terpakai + belum kedaluwarsa.
            if ($segar === null || $segar->used_at !== null || ! $segar->expires_at->isFuture()) {
                return false;
            }

            $user->markEmailAsVerified();

            // Kode sekali pakai: semua kode untuk email ini habis sesudah akun aktif
            // (kode lain yang masih hidup tidak boleh tersisa).
            EmailVerificationCode::where('email', $user->email)->delete();

            return true;
        }, 3);

        if (! $verifikasiBerhasil) {
            Log::warning('Verifikasi email gagal: kode sudah terpakai', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'kode_sudah_terpakai']);

            return back()->withErrors([
                'kode' => self::VERIFICATION_CODE_INVALID_MESSAGE,
            ])->withInput($request->only('email', 'kode'));
        }

        event(new Verified($user));

        // Verifikasi berhasil membersihkan penghitung tebakan (pola login) — warga sah
        // tidak mewarisi sisa anggaran dari percobaan gagal sebelumnya.
        RateLimiter::clear($kunciPercobaan);
        RateLimiter::clear($kunciGlobalPercobaan);

        Log::info('Verifikasi email berhasil', ['email' => $email, 'ip' => $request->ip(), 'hasil' => 'berhasil']);

        // Hunt 22 M7: verifikasi akun yang BUKAN akun sesi diarahkan ke
        // Masuk dengan pesan jelas (sesi tetap akun lama — jangan sampai
        // pengguna mengira sudah masuk akun baru). Akun sesi sendiri →
        // intended TERSARING GerbangMasuk (bukan redirect()->intended()
        // mentah). Tamu → /masuk dengan pesan sukses.
        $sesiWeb = Auth::guard('web')->user();
        $sesiAdmin = Auth::guard('admin')->user();

        if ($sesiWeb !== null && $sesiWeb->id === $user->id) {
            return redirect()->to(GerbangMasuk::ambilIntended($request, 'web', route('home')))
                ->with('status', 'Alamat email berhasil diverifikasi.');
        }

        if ($sesiAdmin !== null && $sesiAdmin->id === $user->id && $sesiWeb === null) {
            return redirect()->route('admin.dashboard')
                ->with('status', 'Alamat email berhasil diverifikasi.');
        }

        if ($sesiWeb !== null || $sesiAdmin !== null) {
            return redirect()->route('auth.login')
                ->with('status', 'Alamat email berhasil diverifikasi. Anda masih masuk dengan akun lain — keluar terlebih dahulu, lalu masuk dengan akun yang baru diverifikasi ini.');
        }

        return redirect()->route('auth.login')
            ->with('status', 'Alamat email berhasil diverifikasi. Silakan masuk.');
    }

    /** Kirim ulang kode verifikasi. */
    public function resendVerification(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('home');
        }

        // Pengiriman dibungkus try/catch seperti register() — bila SMTP gagal (kredensial
        // kedaluwarsa /jaringan putus / kuota Gmail habis), warga yang sudah login tidak
        // boleh mendapat 500. Log tanpa isi email.
        $kedaluwarsaKodeTs = null;
        try {
            $terkirim = $this->kirimKodeVerifikasi($request->user(), true, null, $kedaluwarsaKodeTs);
        } catch (\Throwable $e) {
            // Catat hanya kelas exception, bukan getMessage() — pesan exception mailer
            // bisa memuat potongan isi email (mis. kode verifikasi).
            Log::warning('Kirim ulang kode verifikasi gagal dikirim', ['email' => $request->user()->email, 'jenis' => class_basename($e)]);
            $terkirim = false;
        }

        if ($terkirim) {
            // Hunt 30 B-r06/C-r02: kirim-ulang login terkonfirmasi
            // memperbarui penanda hitung mundur dari expires_at baris
            // kode yang benar-benar dibuat (bukan selesai-kirim SMTP,
            // bukan penanda lama yang bisa sudah lewat). Pengguna
            // sudah login, jadi redaksi pasti tidak membocorkan apa
            // pun. Gagal kirim: penanda lama dibiarkan (kode lama yang
            // dipulihkan tetap berlaku dengan kedaluwarsa lamanya).
            self::tandaiKedaluwarsaKodeVerifikasi($request, $request->user()->email, $kedaluwarsaKodeTs, false);
        }

        if (! $terkirim) {
            // Hunt 29 S2: kegagalan jeda/kuota/mailer tidak menghanguskan
            // kode lama (SMTP gagal memulihkannya) — sebut jujur supaya
            // warga tidak membuang kode yang masih bisa dipakai.
            return back()->with('status', 'Kode verifikasi baru gagal dikirim. Kode sebelumnya yang masih berlaku tetap bisa dipakai; coba lagi nanti bila belum punya kode.');
        }

        return back()->with('status', 'Kode verifikasi baru telah dikirim ke alamat email Anda; kode sebelumnya tidak berlaku lagi.');
    }

    /** Kirim ulang kode verifikasi untuk tamu (login-nya ditolak sebelum terverifikasi).
     * Balasan generik anti-enumerasi. */
    public function resendVerificationGuest(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $awal = microtime(true);

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
        ]);

        $email = Str::lower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        $terkirim = false;
        if ($user !== null && ! $user->hasVerifiedEmail()) {
            try {
                $terkirim = $this->kirimKodeVerifikasi($user, true);
            } catch (\Throwable $e) {
                // Catat hanya kelas exception, bukan getMessage() — pesan exception
                // mailer bisa memuat potongan isi email (mis. kode verifikasi).
                Log::warning('Kirim ulang kode verifikasi (tamu) gagal dikirim', ['email' => $email, 'jenis' => class_basename($e)]);
            }
        } else {
            // Cabang ini tidak mengirim kode, tapi mengirim satu email decoy lewat mailer
            // yang sama (kirimDecoyOtp).
            self::kirimDecoyOtp();
        }

        self::padKeTotal($awal);

        // Formulir kirim-ulang kini hidup di halaman kode — kembali ke sana (dengan email
        // terisi) supaya warga bisa langsung memasukkan kode barunya.
        // Hunt 30 S1 (menggantikan Hunt 29 S2): penanda hitung mundur
        // dipasang di SEMUA cabang tamu — terkirim, decoy (email tak
        // terdaftar/sudah terverifikasi), kena jeda/kuota, gagal SMTP
        // — dengan cap yang sama polanya (awal permintaan + masa
        // berlaku) dan redaksi kondisional. Memasangnya hanya bila
        // terkirim (Hunt 29 S2) membuat tampil/tidaknya hitung mundur
        // jadi oracle enumerasi; redaksi kondisional + cap dari awal
        // permintaan menjaga kejujuran sisa waktu tanpa oracle itu.
        self::tandaiKedaluwarsaKodeVerifikasi($request, $email, self::capKedaluwarsaDariAwal($awal));

        return redirect()->route('verification.notice')
            ->with('email_verifikasi_prefill', $email)
            ->with('status', self::GUEST_RESEND_MESSAGE);
    }

    public function showLogin(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        // Perilaku guest pengguna yang sudah login dan emailnya terverifikasi tidak perlu
        // lagi melihat form masuk — langsung ke Beranda.
        $wargaLogin = Auth::guard('web')->user();
        if ($wargaLogin !== null && $wargaLogin->hasVerifiedEmail()) {
            // Hunt 22 r14: intended tersaring yang masih segar dihormati,
            // bukan selalu Beranda.
            return redirect()->to(GerbangMasuk::ambilIntended($request, 'web', route('home')));
        }

        // JS peta/desa mengarahkan ke sini saat sesi kedaluwarsa (401) — pesannya jujur
        // sesi habis, bukan "gagal muat, muat ulang".
        if ($request->query('sesi') === 'habis' && ! $request->session()->has('status')) {
            $request->session()->flash('status', 'Sesi Anda sudah berakhir. Silakan masuk kembali untuk melanjutkan.');
        }

        return view('auth.login-register', [
            'mode' => 'login',
            // Soal captcha panel masuk (kunci 'masuk').
            'captchaQuestion' => SimpleCaptcha::pastikan($request, 'masuk'),
            // Soal yang sama disiapkan juga untuk panel daftar (kunci 'daftar') — panel
            // daftar tetap ada di DOM (inert) dan langsung bisa dipakai bila warga
            // beralih ke Daftar tanpa reload.
            'captchaQuestionDaftar' => SimpleCaptcha::pastikan($request, 'daftar'),
        ]);
    }

    public function showRegister(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        // Perilaku guest sama seperti showLogin — yang sudah login dan terverifikasi ke
        // Beranda; yang belum terverifikasi tetap bisa membuka halaman (tombol kirim
        // ulang kode verifikasi ada di panel Masuk halaman ini).
        $wargaLogin = Auth::guard('web')->user();
        if ($wargaLogin !== null && $wargaLogin->hasVerifiedEmail()) {
            // Hunt 22 r14: intended tersaring yang masih segar dihormati,
            // bukan selalu Beranda.
            return redirect()->to(GerbangMasuk::ambilIntended($request, 'web', route('home')));
        }

        return view('auth.login-register', [
            'mode' => 'register',
            // Soal captcha panel masuk (kunci 'masuk') disiapkan juga di mode daftar —
            // panel masuk tetap ada di DOM (inert) dan langsung bisa dipakai bila warga
            // beralih ke Masuk tanpa reload.
            'captchaQuestion' => SimpleCaptcha::pastikan($request, 'masuk'),
            // Soal captcha panel daftar.
            'captchaQuestionDaftar' => SimpleCaptcha::pastikan($request, 'daftar'),
        ]);
    }

    public function login(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'captcha' => ['required', 'string'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
            'password.required' => 'Kata sandi wajib diisi.',
            'captcha.required' => SimpleCaptcha::PESAN_WAJIB,
        ]);

        // Diperiksa sebelum lockout dihitung: hanya percobaan yang lolos captcha yang
        // mengisi penghitung lockout, supaya orang jahat tidak bisa mengunci akun orang
        // lain dengan 10 percobaan gagal.
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'masuk')) !== null) {
            return back()
                ->withErrors(['captcha' => $pesanCaptcha])
                ->onlyInput('email');
        }

        // Normalisasi email: huruf kecil + tanpa spasi — SQLite '=' case-sensitive, jadi
        // 'Admin@Contoh.id' dan 'admin@contoh.id' harus jadi satu akun (dan satu kunci
        // lockout) yang sama.
        $email = Str::lower(trim($credentials['email']));
        $ip = $request->ip();

        // Lockout progresif per (email, IP) — (kunci berbeda dari admin-login: supaya
        // tidak saling mengunci; lihat konstanta di atas untuk skemanya).
        $kunciPercobaan = 'masuk:'.$email.':'.$ip;
        $kunciTerkunci = $kunciPercobaan.':kunci';
        $kunciHitung = $kunciPercobaan.':kunci-ke';

        // Lockout global per email. Ambang 30/jam/email
        // (LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) sengaja longgar supaya bukan vektor
        // penguncian akun; lockout-nya progresif seperti kunci per-IP (15 → 30 → 60
        $kunciGlobalPercobaan = 'masuk-global:'.$email;
        $kunciGlobalTerkunci = $kunciGlobalPercobaan.':kunci';
        $kunciGlobalHitung = $kunciGlobalPercobaan.':kunci-ke';

        // Hunt 22 M1: reservasi slot percobaan atomik sebelum Hash::check.
        $kunciPenolak = $this->reservasiPercobaanLogin($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung);

        if ($kunciPenolak !== null) {
            return back()
                ->withErrors(['email' => $kunciPenolak === self::PENOLAK_SIBUK
                    ? 'Sistem sedang sibuk, coba lagi sebentar.'
                    : self::pesanLockout($kunciPenolak, 'Terlalu banyak percobaan masuk yang gagal.')])
                ->onlyInput('email');
        }

        // Samakan waktu respons untuk email yang ada dan yang tidak ada (dummy hash), dan
        // samakan pesannya — anti-enumerasi.
        $user = User::where('email', $email)->first();

        if ($user === null) {
            Hash::check($credentials['password'], self::DUMMY_PASSWORD_HASH);
            $this->selesaikanLoginGagal($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung);

            return back()
                ->withErrors(['email' => 'Email atau kata sandi salah.'])
                ->onlyInput('email');
        }

        if (! Hash::check($credentials['password'], $user->password)) {
            $this->selesaikanLoginGagal($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung);

            return back()
                ->withErrors(['email' => 'Email atau kata sandi salah.'])
                ->onlyInput('email');
        }

        // Kata sandi benar membersihkan penghitung reservasi (termasuk
        // slot percobaan ini) — login sah tidak ikut terkunci (M1).
        try {
            GerbangMasuk::denganKunciEmail('masuk-login-kunci', $email, function () use ($kunciPercobaan, $kunciGlobalPercobaan) {
                RateLimiter::clear($kunciPercobaan);
                RateLimiter::clear($kunciGlobalPercobaan);
            });
        } catch (LockTimeoutException) {
            RateLimiter::clear($kunciPercobaan);
            RateLimiter::clear($kunciGlobalPercobaan);
        }

        // Admin tidak boleh masuk lewat /masuk (guard web) — arahkan ke /admin/login,
        // perilaku lama dipertahankan.
        if ($user->isAdmin()) {
            return redirect()->route('admin.login')
                ->with('error', 'Akun admin wajib masuk lewat halaman login admin (/admin/login).');
        }

        // Login warga diblokir bila email belum terverifikasi. Pesan ini hanya terlihat
        // pemegang kata sandi yang benar, bukan oracle enumerasi.
        if (! $user->hasVerifiedEmail()) {
            Log::warning('Login warga ditolak: email belum terverifikasi', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

            return back()
                ->withErrors(['email' => self::pesanLoginBelumTerverifikasi()])
                ->onlyInput('email');
        }

        // Akun demo juri (is_demo, hanya dibuat DemoUserSeeder — tidak bisa diset lewat
        // form publik) melewati langkah kode email supaya juri bisa masuk tanpa inbox.
        // Warga umum tetap wajib kode di bawah.
        if ((bool) $user->is_demo) {
            GerbangMasuk::siapkanIntendedUntukGuard($request, 'web');
            $tujuan = GerbangMasuk::ambilIntended($request, 'web', route('home'));

            // ZIP #130: sesi website dan dashboard terpisah.
            Auth::guard('web')->logout();
            GerbangMasuk::bersihkanJejakAkunLama($request);
            $request->session()->forget(['masuk_pending']);

            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            // Hunt 22 M8: login demo tercatat di Riwayat Audit (satu
            // entri per login, pola masuk_admin — tidak membanjiri),
            // bukan hanya laravel.log. Bypass demo tidak diubah.
            AdminAuditLog::catat($user->id, 'masuk_demo', 'Login akun demo juri tanpa kode email.');
            Log::info('Login warga demo berhasil tanpa kode', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

            return redirect()->to($tujuan);
        }

        // Kirim kode 6 digit ke email, simpan proses masuk tertunda di session (bukan
        // sesi login), arahkan ke halaman kode bergaya Masuk.
        $layananKode = app(KodeMasukService::class);
        $hasilKirim = $layananKode->kirimDenganHasil($user);

        if (($pesanGagal = $layananKode->pesanGagalKirim($hasilKirim, $email)) !== null) {
            return back()
                ->withErrors(['email' => $pesanGagal])
                ->onlyInput('email');
        }

        $request->session()->regenerate();
        // Hunt 22 r13: simpan kedaluwarsa kode milik pending ini (kode
        // yang baru terkirim / masih berlaku untuk sesi ini) supaya
        // hitung mundur tidak mengambil kode sesi lain.
        $kodeKedaluwarsa = LoginVerificationCode::where('email', $email)
            ->whereNull('used_at')->latest('id')->value('expires_at');
        KodeMasukService::simpanPending(
            $request,
            $user,
            'web',
            $kodeKedaluwarsa !== null ? Carbon::parse($kodeKedaluwarsa)->timestamp : null,
        );
        // Intended hanya halaman guard web yang masih segar; intended guard lain/basi
        // dibuang di sini.
        GerbangMasuk::siapkanIntendedUntukGuard($request, 'web');

        Log::info('Login warga menunggu kode masuk', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);

        return redirect()->route('auth.login.code')
            ->with('status', KodeMasukService::pesanStatusKirim($hasilKirim));
    }

    /** Halaman kode masuk — gaya tampilan Masuk yang sudah ada. Tanpa proses masuk
     * tertunda yang masih berlaku, kembali ke Masuk. */
    public function showLoginCode(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $pending = $this->pendingMasuk($request);

        if ($pending === null) {
            return redirect()->route('auth.login');
        }

        // Guard diteruskan ke form. Email tujuan ditampilkan tersamar supaya pengguna
        // tahu kode dikirim ke inbox mana tanpa membuka alamat penuh di layar.
        $pemilik = User::find($pending['user_id']);

        // Hunt 22 r13: hitung mundur dari kedaluwarsa kode MILIK
        // pending/sesi ini — bukan kode terbaru email itu, yang bisa
        // milik sesi/browser lain yang login belakangan.
        $kedaluwarsaKode = isset($pending['kode_kedaluwarsa']) && is_numeric($pending['kode_kedaluwarsa'])
            ? (int) $pending['kode_kedaluwarsa']
            : (int) $pending['kedaluwarsa'];

        return view('auth.login-code', [
            'guard' => $pending['guard'],
            'emailTersamar' => GerbangMasuk::samarkanEmail($pemilik?->email),
            'kedaluwarsaKode' => $kedaluwarsaKode,
        ]);
    }

    /** Verifikasi kode masuk warga: benar = sesi login penuh, salah/kedaluwarsa = pesan
     * generik. Pending admin ditolak di jalur ini. */
    public function verifyLoginCode(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $panjangKode = max(4, (int) config('otp.length', 6));

        $validated = $request->validate([
            'kode' => ['required', 'string', 'regex:/^\d{'.$panjangKode.'}$/'],
        ], [
            'kode.required' => 'Kode verifikasi wajib diisi.',
            'kode.regex' => 'Kode verifikasi harus '.$panjangKode.' digit angka.',
        ]);

        $pending = $this->pendingMasuk($request, $this->guardHint($request));

        if ($pending === null) {
            return redirect()->route('auth.login')
                ->withErrors(['email' => 'Proses masuk sudah kedaluwarsa. Silakan masuk kembali.']);
        }

        $user = User::find($pending['user_id']);
        $guard = 'web';

        // Hunt 22 r13: kelayakan diperiksa SEBELUM kode diperiksa/dibakar
        // — peran/verifikasi/demo bisa berubah selama proses tertunda,
        // dan kode yang benar tidak boleh hangus untuk penolakan peran.
        // Akun admin/demo tidak pernah mendapat sesi dari jalur kode ini.
        if ($user === null || $user->isAdmin() || (bool) $user->is_demo || ! $user->hasVerifiedEmail()) {
            $this->lupakanPendingMasuk($request, $guard);

            return redirect()->route('auth.login')
                ->withErrors(['email' => 'Email atau kata sandi salah.']);
        }

        if (! app(KodeMasukService::class)->periksa($user->email, $validated['kode'])) {
            return back()
                ->withErrors(['kode' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.'])
                ->onlyInput('kode');
        }

        $this->lupakanPendingMasuk($request, $guard);

        // Pendaratan hanya intended halaman guard web yang masih segar (path+query
        // tersaring); selain itu halaman bawaan warga.
        $tujuan = GerbangMasuk::ambilIntended($request, $guard, route('home'));

        // Ganti akun tanpa keluar — guard lama (kedua guard) ditutup dan jejak akun
        // sebelumnya dibersihkan (flag verifikasi Riwayat/Lacak, antrean halaman sukses)
        // sebelum sesi akun baru diberikan.
        // ZIP #130: sesi website dan dashboard terpisah.
        Auth::guard('web')->logout();
        GerbangMasuk::bersihkanJejakAkunLama($request);

        Auth::guard($guard)->login($user);
        $request->session()->regenerate();

        Log::info('Login warga berhasil', ['email' => $user->email, 'ip' => $request->ip(), 'guard' => 'web']);

        return redirect()->to($tujuan);
    }

    /** Kirim ulang kode masuk untuk proses tertunda yang berlaku. Pesan membedakan
     * terkirim /terlalu cepat / kuota / gagal. Pengguna sudah lolos kata sandi, jadi
     * tidak ada alasan pesan generik anti-enumerasi. */
    public function resendLoginCode(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $pending = $this->pendingMasuk($request, $this->guardHint($request));

        if ($pending === null) {
            return redirect()->route('auth.login')
                ->withErrors(['email' => 'Proses masuk sudah kedaluwarsa. Silakan masuk kembali.']);
        }

        $user = User::find($pending['user_id']);

        // Hunt 22 r13: kelayakan akun dicek sebelum kirim ulang — akun
        // yang berubah jadi admin/demo/belum terverifikasi tidak lagi
        // dikirimi kode masuk.
        if ($user === null || $user->isAdmin() || (bool) $user->is_demo || ! $user->hasVerifiedEmail()) {
            $this->lupakanPendingMasuk($request, $pending['guard']);

            return redirect()->route('auth.login')
                ->withErrors(['email' => 'Proses masuk sudah kedaluwarsa. Silakan masuk kembali.']);
        }

        $layananKode = app(KodeMasukService::class);
        $hasilKirim = $layananKode->kirimDenganHasil($user, true);

        if ($hasilKirim !== KodeMasukService::HASIL_TERKIRIM) {
            return back()->withErrors([
                'kode' => $layananKode->pesanGagalKirim($hasilKirim, $user->email)
                    ?? 'Kode verifikasi masuk gagal dikirim ke email Anda. Coba lagi nanti.',
            ]);
        }

        // Perpanjang jendela mengikuti kode baru, dibatasi umur absolut pending (dibuat +
        // 30 menit).
        $pending['kedaluwarsa'] = min(
            now()->addMinutes((int) config('otp.expires_minutes', 10))->timestamp,
            (int) $pending['dibuat'] + KodeMasukService::PENDING_UMUR_MAKS_DETIK,
        );
        // Kode baru milik pending ini (r13): hitung mundur mengikuti ini.
        $pending['kode_kedaluwarsa'] = $pending['kedaluwarsa'];
        $semua = $request->session()->get('masuk_pending');
        $semua[$pending['guard']] = $pending;
        $request->session()->put('masuk_pending', $semua);

        return back()->with('status', 'Kode verifikasi baru telah dikirim ke email Anda; kode sebelumnya tidak berlaku lagi.');
    }

    /** Batalkan proses masuk tertunda warga: slot pending dibuang, kembali ke halaman
     * Masuk. Kode yang sudah terkirim tidak lagi bisa ditebus tanpa pending. */
    public function cancelLoginCode(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        $this->pendingMasuk($request, $this->guardHint($request));
        $this->lupakanPendingMasuk($request, 'web');
        // Slot admin sisa sebelum ikut dibuang.
        $this->lupakanPendingMasuk($request, 'admin');

        return redirect()->route('auth.login')
            ->with('status', 'Proses masuk dibatalkan.');
    }

    /** Guard dari hidden input form kode. Hanya 'web' yang dikenal — petunjuk 'admin'
     * tidak pernah menghidupkan jalur kode untuk admin. */
    private function guardHint(Request $request): ?string
    {
        return $request->input('guard') === 'web' ? 'web' : null;
    }

    /** Hapus satu slot pending; slot guard lain tetap hidup (r06). */
    private function lupakanPendingMasuk(Request $request, string $guard): void
    {
        $semua = $request->session()->get('masuk_pending');

        if (! is_array($semua) || isset($semua['user_id'])) {
            $request->session()->forget('masuk_pending');

            return;
        }

        unset($semua[$guard]);

        if ($semua === []) {
            $request->session()->forget('masuk_pending');
        } else {
            $request->session()->put('masuk_pending', $semua);
        }
    }

    /** Proses masuk tertunda warga yang masih berlaku, atau null. Gugur bila jendela kode
     * lewat, umur absolut 30 menit lewat, akun terhapus, atau kata sandi berubah sejak
     * pending dibuat (sidik sandi tidak cocok). */
    private function pendingMasuk(Request $request, ?string $guardHint = null): ?array
    {
        $semua = $request->session()->get('masuk_pending');

        // Format lama satu slot datar tidak lagi dikenal — pending yang sedang berjalan
        // saat deploy cukup masuk ulang.
        if (! is_array($semua) || isset($semua['user_id'])) {
            if ($semua !== null) {
                $request->session()->forget('masuk_pending');
            }

            return null;
        }

        if (isset($semua['admin'])) {
            $this->lupakanPendingMasuk($request, 'admin');
            unset($semua['admin']);
        }

        $guard = 'web';

        $pending = $guard !== null ? ($semua[$guard] ?? null) : null;

        if (! is_array($pending)
            || ! isset($pending['user_id'], $pending['guard'], $pending['kedaluwarsa'], $pending['dibuat'], $pending['sidik_sandi'])
            || $pending['guard'] !== $guard) {
            return null;
        }

        $sekarang = now()->timestamp;

        if ((int) $pending['kedaluwarsa'] < $sekarang
            || (int) $pending['dibuat'] + KodeMasukService::PENDING_UMUR_MAKS_DETIK < $sekarang) {
            $this->lupakanPendingMasuk($request, $guard);

            return null;
        }

        $user = User::find($pending['user_id']);

        if ($user === null
            || ! hash_equals((string) $pending['sidik_sandi'], KodeMasukService::sidikSandi($user))) {
            $this->lupakanPendingMasuk($request, $guard);

            return null;
        }

        return $pending;
    }

    /** Selesaikan satu percobaan login warga yang gagal: penghitungnya
     * SUDAH naik saat reservasi (reservasiPercobaanLogin), jadi di sini
     * hanya kenakan lockout progresif bila ambang tercapai + catat log.
     * Tanpa kata sandi yang dicoba. */
    private function selesaikanLoginGagal(string $kunciPercobaan, string $kunciTerkunci, string $kunciHitung, string $email, string $ip, string $kunciGlobalPercobaan, string $kunciGlobalTerkunci, string $kunciGlobalHitung): void
    {
        try {
            GerbangMasuk::denganKunciEmail('masuk-login-kunci', $email, function () use ($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung) {
                $terkunci = false;

                if (RateLimiter::attempts($kunciPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN) {
                    self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                    $terkunci = true;
                }

                // Lapis global per email (lintas IP).
                if (RateLimiter::attempts($kunciGlobalPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                    self::kenakanLockout($kunciGlobalTerkunci, $kunciGlobalHitung, $kunciGlobalPercobaan);
                    $terkunci = true;
                }

                if ($terkunci) {
                    Log::warning('Login warga ditolak: lockout tercapai', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);
                } else {
                    Log::warning('Login warga gagal', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);
                }
            });
        } catch (LockTimeoutException) {
            Log::warning('Login warga gagal (penyelesaian lockout tertunda: kunci sibuk)', ['email' => $email, 'ip' => $ip, 'guard' => 'web']);
        }
    }

    public function register(Request $request)
    {

        // Hunt 22 r12: must_change ditolak di auth GET/POST (kecuali keluar).
        if (($tolak = $this->tolakBilaWajibGantiSandi($request)) !== null) {
            return $tolak;
        }
        // Hunt 22 M7: daftar saat sudah login ditolak eksplisit — akun
        // baru tidak tercipta diam-diam sementara sesi tetap akun lama
        // (laporan berikutnya akan terikat user_id lama tanpa disadari).
        $sesiWeb = Auth::guard('web')->user();
        $sesiAdmin = Auth::guard('admin')->user();

        if ($sesiWeb !== null || $sesiAdmin !== null) {
            $tujuan = match (true) {
                $sesiAdmin !== null && $sesiWeb === null => route('admin.dashboard'),
                $sesiWeb !== null && ! $sesiWeb->hasVerifiedEmail() => route('verification.notice'),
                default => route('home'),
            };

            return redirect()->to($tujuan)
                ->with('error', 'Anda sudah masuk dengan akun lain. Keluar terlebih dahulu bila ingin mendaftar akun baru.');
        }

        // Awal request untuk padKeTotal() — cabang sukses (kirim email verifikasi) dan
        // cabang sudah-terdaftar dipad ke total waktu yang sama.
        $awal = microtime(true);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // Sengaja tanpa 'unique:users,email': aturan unique menempelkan error pada
            // field email sehingga penyerang bisa membedakan email terdaftar vs belum.
            'email' => ['required', 'email'],
            // WA wajib: kolom Nomor WhatsApp di formulir Lapor Masalah wajib diisi, jadi
            // akun warga harus punya WA sejak daftar. Regex sama dengan ReportController
            // (08... / 62... / +62...; '+' dibuang normalisasi).
            'whatsapp' => ['required', 'string', 'regex:/^\+?(08\d{8,13}|62\d{8,13})$/'],
            // Kata sandi memakai Password::defaults(): minimal 12 karakter + huruf
            // besar-kecil + angka + simbol.
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'captcha' => ['required', 'string'],
        ], [
            'name.required' => 'Nama wajib diisi.',
            'name.max' => 'Nama maksimal 100 karakter.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Alamat email tidak valid. Periksa kembali penulisannya.',
            'whatsapp.required' => 'Nomor WhatsApp wajib diisi.',
            'whatsapp.regex' => 'Nomor WhatsApp harus format Indonesia (08xxxxxxxxxx, 62xxxxxxxxxx, atau +62xxxxxxxxxx), 10–15 digit.',
            'password.required' => 'Kata sandi wajib diisi.',
            // Pesan gabungan untuk semua sub-aturan Password
            // (panjang/campuran/angka/simbol).
            'password.password' => 'Kata sandi minimal 12 karakter dan harus mengandung huruf besar, huruf kecil, angka, dan simbol.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'captcha.required' => SimpleCaptcha::PESAN_WAJIB,
        ]);

        // Captcha — diperiksa sebelum lookup email: hanya pendaftar yang lolos captcha
        // yang bisa memicu respons anti-enumerasi. Gagal captcha tidak menyentuh apa pun
        // (tidak ada penghitung di register).
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'daftar')) !== null) {
            return back()
                ->withErrors(['captcha' => $pesanCaptcha])
                ->onlyInput('name', 'email', 'whatsapp');
        }

        // Normalisasi email sebelum cek duplikat maupun simpan: 'Admin@Contoh.id' dan
        // 'admin@contoh.id' adalah akun yang sama — tanpa ini, daftar ulang dengan
        // kapitalisasi berbeda membuat akun kedua.
        $email = Str::lower(trim($validated['email']));

        // Tolak WA degeneratif saat registrasi. Pekerja lain menangani penolakan yang
        // sama di ReportController::store dan RiwayatController::verify.
        if (Report::normalisasiWa($validated['whatsapp']) === '') {
            return back()
                ->withErrors(['whatsapp' => 'Nomor WhatsApp tidak valid. Gunakan nomor WhatsApp aktif Anda.'])
                ->onlyInput('name', 'email');
        }

        // Anti-enumerasi email: email yang sudah terdaftar mendapat respons yang persis
        // sama dengan pendaftaran sukses. Akibatnya pendaftaran sukses pun tidak langsung
        // login: warga masuk lewat /masuk dengan kata sandi yang baru dibuat.
        $akunLama = User::where('email', $email)->first();

        // Reklaim email belum terverifikasi > 7 hari. Hanya pemilik inbox yang bisa
        // mengaktifkannya. Akun terverifikasi / staf tidak pernah direklaim. Respons +
        // pad persis cabang lain (anti-enumerasi).
        if ($akunLama !== null
            && ! $akunLama->isAdmin()
            && $akunLama->email_verified_at === null
            && $akunLama->created_at !== null
            && $akunLama->created_at->lte(now()->subDays(7))) {
            // Hunt 23 A-S1/B-S4: reklaim memakai reservasi jeda 60
            // detik + kuota 10/jam per-email yang SAMA dengan
            // kirim-ulang verifikasi (kunci yang sama), direservasi
            // SEBELUM nama/sandi/WA diganti atau kode lama dihapus.
            // Jeda aktif/kuota habis/kunci sibuk = reklaim dilewati
            // diam-diam ke cabang anti-enumerasi di bawah: tidak ada
            // yang berubah, kode lama utuh, respons persis sama.
            $reservasiReklaim = $this->reservasiSlotVerifikasi($email);

            if ($reservasiReklaim['hasil'] !== null) {
                Log::warning('Reklaim email dilewati: '.$reservasiReklaim['hasil'], ['email' => $email, 'hasil' => $reservasiReklaim['hasil']]);
            } else {
            $fotoLamaReklaim = null;

            try {
                $direklaim = ImmediateTransaction::run(function () use ($akunLama, $validated, $email, &$fotoLamaReklaim) {
                // Hunt 23 A-S2/B-S5: kunci baris user (no-op di
                // SQLite, serial di MySQL) — cek kelayakan + timpa
                // akun tidak bisa disela reklaim/verifikasi bersamaan.
                $segar = User::whereKey($akunLama->id)->lockForUpdate()->first();

                if ($segar === null || $segar->isAdmin()
                    || $segar->email_verified_at !== null
                    || $segar->created_at === null
                    || $segar->created_at->gt(now()->subDays(7))) {
                    return null;
                }

                // Akun hasil reklaim bukan akun demo lagi (bypass kode tidak boleh ikut
                // berpindah tangan).
                $segar->is_demo = false;
                $segar->name = $validated['name'];
                $segar->password = $validated['password'];
                $segar->whatsapp = Report::normalisasiWa($validated['whatsapp']);
                $segar->must_change_password = false;
                $segar->remember_token = null;
                // Hunt 22 M11: created_at TIDAK direset — pemilik inbox
                // asli yang kembali tidak terkunci 7 hari lagi oleh
                // reklaim orang lain; reklaim ulang selalu boleh selama
                // belum terverifikasi (aktivasi tetap butuh kode inbox).
                // Hunt 22 r03: flag/foto akun lama tidak ikut berpindah.
                $segar->is_super_admin = false;
                $segar->peran = null;
                // Hunt 23 B-r10: path foto lama ditangkap untuk
                // dihapus dari disk sesudah transaksi commit.
                $fotoLamaReklaim = $segar->photo_path;
                $segar->photo_path = null;
                $segar->save();

                // Hunt 22 r03: ikatan laporan/dukungan akun lama dilepas
                // (tetap bisa dibuka pemiliknya lewat kode lacak + WA)
                // dan baris sesi akun itu dihapus — dalam transaksi sama.
                Report::where('user_id', $segar->id)->update(['user_id' => null]);
                ReportSupport::where('user_id', $segar->id)->update(['user_id' => null]);

                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $segar->id)->delete();
                }

                // Kode lama (verifikasi/masuk/reset) milik pendaftar pertama tidak boleh
                // bisa dipakai lagi.
                EmailVerificationCode::where('email', $email)->delete();
                LoginVerificationCode::where('email', $email)->delete();
                PasswordResetOtp::where('email', $email)->delete();

                return $segar;
                });
            } catch (\Throwable $e) {
                // Transaksi gagal: tidak ada yang berubah, slot
                // reservasi dikembalikan (bila masih dalam jendelanya).
                self::kembalikanSlotVerifikasi($email, $reservasiReklaim['pada']);

                throw $e;
            }

            if ($direklaim === null) {
                // Kelayakan berubah di dalam transaksi (race):
                // reklaim tidak terjadi, slot dikembalikan.
                self::kembalikanSlotVerifikasi($email, $reservasiReklaim['pada']);
            }

            if ($direklaim !== null) {
                // Hunt 23 B-r10: file foto lama dihapus SESUDAH
                // transaksi commit (photo_path sudah dinolkan di
                // dalamnya); gagal hapus tidak menggagalkan reklaim.
                if (is_string($fotoLamaReklaim) && $fotoLamaReklaim !== '') {
                    try {
                        app(PhotoStorage::class)->hapus($fotoLamaReklaim);
                    } catch (\Throwable $e) {
                        Log::warning('Reklaim email: foto lama gagal dihapus', ['email' => $email, 'jenis' => class_basename($e)]);
                    }
                }

                try {
                    $this->kirimKodeVerifikasi($direklaim, false, $reservasiReklaim['pada']);
                } catch (\Throwable $e) {
                    Log::warning('Reklaim email: kode verifikasi gagal dikirim', ['email' => $email, 'jenis' => class_basename($e)]);
                }

                self::padKeTotal($awal);
                GerbangMasuk::bersihkanJejakAkunLama($request, true);
                self::tandaiKedaluwarsaKodeVerifikasi($request, $email, self::capKedaluwarsaDariAwal($awal));

                return redirect()->route('verification.notice')
                    ->with('email_verifikasi_prefill', $email)
                    ->with('status', self::pesanStatusRegister());
            }
            }
        }

        if ($akunLama !== null) {
            // Cabang ini tidak mengirim email (cepat) tapi pesannya sama dengan
            // pendaftaran sukses yang mengirim kode verifikasi via SMTP (lambat).
            self::padKeTotal($awal);

            // /jejak + intended pengguna sebelumnya dibersihkan di semua cabang daftar
            // (respons tetap sama, anti-enumerasi tidak berubah).
            GerbangMasuk::bersihkanJejakAkunLama($request, true);

            self::tandaiKedaluwarsaKodeVerifikasi($request, $email, self::capKedaluwarsaDariAwal($awal));

            return redirect()->route('verification.notice')
                ->with('email_verifikasi_prefill', $email)
                ->with('status', self::pesanStatusRegister());
        }

        // Role tidak pernah dari input: User::create hanya menerima name/email/password
        // (#[Fillable] User) — role default 'warga' dari database. Kata sandi polos
        // mengandalkan cast 'hashed' (satu jalur saja, tanpa Hash::make ganda).
        try {
            $user = new User([
                'name' => $validated['name'],
                'email' => $email,
                'password' => $validated['password'],
            ]);
            $user->whatsapp = Report::normalisasiWa($validated['whatsapp']);
            $user->save();
        } catch (UniqueConstraintViolationException $e) {
            // Race: dua pendaftaran bersamaan dengan email yang sama — exists() di atas
            // lolos di keduanya, lalu yang kedua menabrak unique index users.email.
            Log::warning('Pendaftaran bersamaan: email sudah terdaftar', ['email' => $email]);

            self::padKeTotal($awal);
            GerbangMasuk::bersihkanJejakAkunLama($request, true);

            self::tandaiKedaluwarsaKodeVerifikasi($request, $email, self::capKedaluwarsaDariAwal($awal));

            return redirect()->route('verification.notice')
                ->with('email_verifikasi_prefill', $email)
                ->with('status', self::pesanStatusRegister());
        }

        // Verifikasi email: kirim kode verifikasi ke email pendaftar. Warga yang belum
        // verifikasi tidak bisa login — login diblokir sampai terverifikasi; hanya daftar
        // Riwayat yang menyaring laporan ditolak (pekerja lain).
        try {
            $terkirim = $this->kirimKodeVerifikasi($user);
        } catch (\Throwable $e) {
            // Catat hanya kelas exception, bukan getMessage() — pesan exception mailer
            // bisa memuat potongan isi email (mis. kode verifikasi).
            Log::warning('Pendaftaran: kode verifikasi gagal dikirim', ['email' => $email, 'jenis' => class_basename($e)]);
            $terkirim = false;
        }

        // Cabang gagal-kirim dulu membalas pesan berbeda ("kode verifikasi gagal
        // dikirim") tanpa pad — saat SMTP down, pesan itu membocorkan bahwa email belum
        // terdaftar.
        self::padKeTotal($awal);
        GerbangMasuk::bersihkanJejakAkunLama($request, true);

        self::tandaiKedaluwarsaKodeVerifikasi($request, $email, self::capKedaluwarsaDariAwal($awal));

        return redirect()->route('verification.notice')
            ->with('email_verifikasi_prefill', $email)
            ->with('status', self::pesanStatusRegister());
    }

    public function logout(Request $request)
    {
        // ZIP #130: keluar website hanya menutup sesi website,
        // sesi dashboard tidak ikut keluar.
        Auth::guard('web')->logout();
        $request->session()->regenerate();

        return redirect()->route('auth.login')
            ->with('status', 'Anda sudah keluar dari Lampung Care.');
    }
}
