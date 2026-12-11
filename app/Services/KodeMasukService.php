<?php

namespace App\Services;

use App\Mail\LoginVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\LoginVerificationCode;
use App\Models\User;
use App\Support\GerbangMasuk;
use App\Support\ImmediateTransaction;
use App\Support\LockoutProgresif;
use App\Support\MailerAman;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/** Kode masuk 6 digit khusus warga (admin tanpa kode): sesi penuh baru sesudah kode
 * email dimasukkan. Kode disimpan hash bcrypt, sekali pakai, ada jeda/kuota kirim +
 * anggaran tebakan. */
class KodeMasukService
{
    /** Kode baru benar-benar terkirim ke email. */
    public const HASIL_TERKIRIM = 'terkirim';

    /** Kode lama masih berlaku; tidak ada email baru dikirim. */
    public const HASIL_MASIH_BERLAKU = 'masih_berlaku';

    /** Ditolak jeda antar-kiriman (60 detik). */
    public const HASIL_TERLALU_CEPAT = 'terlalu_cepat';

    /** Ditolak kuota pengiriman per email (10/jam). */
    public const HASIL_KUOTA = 'kuota';

    /** Gagal kirim (SMTP/mailer) — fail-closed. */
    public const HASIL_GAGAL = 'gagal';

    private const KIRIM_MAKS_PER_JAM = 10;

    private const KIRIM_JENDELA_DETIK = 3600;

    private const KIRIM_JEDA_DETIK = 60;

    /** Buat + kirim kode masuk, kembalikan hasil jujurnya (konstanta HASIL_*).
     * Pemanggil sesudah kata sandi benar boleh membedakan pesan ke pengguna (tidak
     * ada alasan anti-enumerasi di titik ini —). */
    public function kirimDenganHasil(User $user, bool $adalahKirimUlang = false): string
    {
        $email = $user->email;

        // Mailer 'log' di production menulis isi email (termasuk
        // kode) ke laravel.log — tolak sebelum kode dibuat (pola
        // yang sama dengan kode verifikasi registrasi).
        if (MailerAman::ditolakDiProduction()) {
            Log::warning('KODE MASUK: ditolak — mailer efektif mengandung transport log/array di production', ['email' => $email]);

            return self::HASIL_GAGAL;
        }

        // R06: login ulang (bukan kirim-ulang eksplisit) selagi kode lama masih
        // berlaku memakai kode yang sama — tidak menghanguskannya, tidak membanjiri
        // inbox, tidak membakar kuota.
        if (! $adalahKirimUlang) {
            $aktif = LoginVerificationCode::where('email', $email)
                ->whereNull('used_at')
                ->latest()
                ->first();

            if ($aktif !== null && $aktif->isUsable()) {
                Log::info('Kode masuk masih berlaku, tidak dikirim ulang', ['email' => $email, 'hasil' => self::HASIL_MASIH_BERLAKU]);

                return self::HASIL_MASIH_BERLAKU;
            }
        }

        // Jeda + kuota per email untuk SEMUA pengiriman (kirim pertama maupun
        // kirim-ulang, kunci yang sama). Hunt 22 M1: slot DIRESERVASI atomik
        // (cek + hit di bawah kunci per-email) SEBELUM kerja lambat
        // (hash + SMTP) — gelombang request bersamaan tidak lagi semuanya
        // lolos cek sebelum hit pertama tercatat. Slot hanya dikembalikan
        // bila pengiriman terbukti gagal (SMTP/race kode), lihat di bawah.
        // Cap waktu reservasi (Hunt 23 A-r03): pengembalian slot hanya
        // sah selama masih dalam jendela jeda reservasi ini.
        $padaReservasi = null;

        try {
            $hasilReservasi = GerbangMasuk::denganKunciEmail('kode-masuk-kirim-kunci', $email, function () use ($email, &$padaReservasi) {
                if (RateLimiter::tooManyAttempts($this->kunciJeda($email), 1)) {
                    return self::HASIL_TERLALU_CEPAT;
                }

                if (RateLimiter::attempts($this->kunciKuota($email)) >= self::KIRIM_MAKS_PER_JAM) {
                    return self::HASIL_KUOTA;
                }

                RateLimiter::hit($this->kunciJeda($email), self::KIRIM_JEDA_DETIK);
                RateLimiter::hit($this->kunciKuota($email), self::KIRIM_JENDELA_DETIK);
                $padaReservasi = now()->timestamp;

                return null;
            });
        } catch (LockTimeoutException) {
            Log::warning('Kirim kode masuk ditolak: kunci reservasi sibuk', ['email' => $email, 'hasil' => self::HASIL_GAGAL]);

            return self::HASIL_GAGAL;
        }

        if ($hasilReservasi === self::HASIL_TERLALU_CEPAT) {
            Log::warning('Kirim kode masuk ditolak: terlalu cepat', ['email' => $email, 'hasil' => self::HASIL_TERLALU_CEPAT]);

            return self::HASIL_TERLALU_CEPAT;
        }

        if ($hasilReservasi === self::HASIL_KUOTA) {
            Log::warning('Kirim kode masuk ditolak: batas per email', ['email' => $email, 'hasil' => self::HASIL_KUOTA]);

            return self::HASIL_KUOTA;
        }

        $panjangKode = max(4, (int) config('otp.length', 6));
        $kode = (string) random_int((int) (10 ** ($panjangKode - 1)), (int) (10 ** $panjangKode - 1));
        $kodeHash = Hash::make($kode);

        // Simpan salinan kode lama (bila ada) supaya kegagalan SMTP bisa
        // memulihkannya: pengguna tidak kehilangan kode yang masih berlaku hanya
        // karena kirim-ulang gagal terkirim.
        $kodeLama = LoginVerificationCode::where('email', $email)->first();

        try {
            ImmediateTransaction::run(function () use ($email, $kodeHash) {
                LoginVerificationCode::where('email', $email)->delete();

                LoginVerificationCode::create([
                    'email' => $email,
                    'code_hash' => $kodeHash,
                    'expires_at' => now()->addMinutes((int) config('otp.expires_minutes', 10)),
                    'attempts' => 0,
                    'used_at' => null,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Kode request lain yang menang; email kita tidak terkirim,
            // jadi slot reservasi dikembalikan (tidak membakar kuota).
            $this->kembalikanSlotKirim($email, $padaReservasi);
            Log::info('Kirim kode masuk bersamaan: kode sudah dibuat request lain', ['email' => $email]);

            return self::HASIL_GAGAL;
        }

        try {
            Mail::to($email)->send(new LoginVerificationCodeMail(
                $kode,
                (int) config('otp.expires_minutes', 10),
            ));

            // Jeda + kuota sudah di-hit saat reservasi di atas.
            return self::HASIL_TERKIRIM;
        } catch (\Throwable $e) {
            // SMTP terbukti gagal: slot reservasi dikembalikan supaya
            // kegagalan pengiriman tidak membakar jeda/kuota pengguna.
            $this->kembalikanSlotKirim($email, $padaReservasi);
            // Hapus HANYA baris ber-hash kode sendiri (kirim-ulang
            // bersamaan bisa sudah mengganti kode aktif).
            $terhapus = LoginVerificationCode::where('email', $email)
                ->where('code_hash', $kodeHash)
                ->whereNull('used_at')
                ->delete();

            // Pulihkan kode lama yang masih berlaku bila baris kita
            // yang terhapus dan belum ada kode pengganti dari
            // request bersamaan (UNIQUE email menjaga balapannya).
            if ($terhapus > 0 && $kodeLama !== null && $kodeLama->isUsable()) {
                try {
                    LoginVerificationCode::create([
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

            Log::warning('Kirim kode masuk gagal dikirim', ['email' => $email, 'jenis' => class_basename($e)]);

            return self::HASIL_GAGAL;
        }
    }

    /** Pembungkus bool untuk pemanggil lama: terkirim/masih berlaku = true. */
    public function kirim(User $user, bool $adalahKirimUlang = false): bool
    {
        return in_array(
            $this->kirimDenganHasil($user, $adalahKirimUlang),
            [self::HASIL_TERKIRIM, self::HASIL_MASIH_BERLAKU],
            true,
        );
    }

    /** Sisa jeda antar-kiriman (detik) untuk pesan jujur ke pengguna. */
    public function sisaJedaKirimDetik(string $email): int
    {
        return max(0, RateLimiter::availableIn($this->kunciJeda($email)));
    }

    /** Sidik kata sandi saat proses masuk tertunda dibuat: hash satu-arah dari hash
     * kata sandi + penanda password_changed_at. Kata sandi diganti/reset di tempat
     * lain -> sidik berubah -> pending lama hangus. */
    public static function sidikSandi(User $user): string
    {
        $diubah = $user->password_changed_at instanceof \DateTimeInterface
            ? (string) $user->password_changed_at->getTimestamp()
            : '';

        return hash('sha256', (string) $user->password.'|'.$diubah);
    }

    /** Umur absolut maksimum proses masuk tertunda (detik): 30 menit. */
    public const PENDING_UMUR_MAKS_DETIK = 1800;

    /** Isi slot proses masuk tertunda untuk satu guard: 'dibuat' = awal umur
     * absolut, 'kedaluwarsa' = jendela kode berjalan (boleh diperpanjang
     * kirim-ulang yang benar-benar terkirim, tidak melewati dibuat + 30 menit). */
    public static function buatPending(User $user, string $guard, ?int $kodeKedaluwarsa = null): array
    {
        $sekarang = now()->timestamp;

        return [
            'user_id' => $user->id,
            'guard' => $guard,
            'dibuat' => $sekarang,
            'kedaluwarsa' => $sekarang + ((int) config('otp.expires_minutes', 10)) * 60,
            // Hunt 22 r13: kedaluwarsa kode MILIK pending/sesi ini —
            // hitung mundur halaman kode memakai ini, bukan kode
            // terbaru email itu (yang bisa milik sesi/browser lain).
            'kode_kedaluwarsa' => $kodeKedaluwarsa,
            'sidik_sandi' => self::sidikSandi($user),
        ];
    }

    /** Simpan slot proses masuk tertunda WARGA: guard selain 'web' DITOLAK keras —
     * pending kode tidak boleh dibuat untuk admin dengan cara apa pun. */
    public static function simpanPending(Request $request, User $user, string $guard, ?int $kodeKedaluwarsa = null): void
    {
        if ($guard !== 'web' || $user->isAdmin()) {
            throw new \InvalidArgumentException('Pending kode masuk hanya untuk warga (guard web).');
        }

        $semua = $request->session()->get('masuk_pending');

        if (! is_array($semua) || isset($semua['user_id'])) {
            $semua = [];
        }

        unset($semua['admin']);
        $semua['web'] = self::buatPending($user, 'web', $kodeKedaluwarsa);
        $request->session()->put('masuk_pending', $semua);
    }

    /** Pesan status jujur untuk hasil kirim yang berhasil (Hunt 21 M3). */
    public static function pesanStatusKirim(string $hasil): ?string
    {
        return match ($hasil) {
            self::HASIL_TERKIRIM => 'Kode verifikasi '.max(4, (int) config('otp.length', 6)).' digit telah dikirim ke email Anda. Masukkan kode itu untuk menyelesaikan proses masuk.',
            self::HASIL_MASIH_BERLAKU => 'Kode verifikasi yang masih berlaku sudah dikirim ke email Anda sebelumnya. Masukkan kode itu untuk menyelesaikan proses masuk, atau minta kode baru bila tidak sampai.',
            default => null,
        };
    }

    /** Pesan gagal jujur untuk hasil kirim yang ditolak/gagal (Hunt 21 M3). */
    public function pesanGagalKirim(string $hasil, string $email): ?string
    {
        return match ($hasil) {
            self::HASIL_TERLALU_CEPAT => 'Kode verifikasi baru terlalu cepat diminta. Tunggu sekitar '.max(1, $this->sisaJedaKirimDetik($email)).' detik lagi, lalu coba lagi. Kode terakhir yang masih berlaku tetap bisa dipakai.',
            self::HASIL_KUOTA => 'Batas pengiriman kode verifikasi masuk per jam sudah tercapai. Coba lagi nanti; kode terakhir yang masih berlaku tetap bisa dipakai.',
            self::HASIL_GAGAL => 'Kode verifikasi masuk gagal dikirim ke email Anda. Coba lagi nanti; kode sebelumnya yang masih berlaku tetap bisa dipakai.',
            default => null,
        };
    }

    /** Periksa kode masuk. Benar = kode ditandai terpakai (sekali pakai, dicek ulang
     * di transaksi) dan true. Salah = anggaran tebakan per email naik; mencapai
     * batas per kode -> hangus. */
    public function periksa(string $email, string $kode): bool
    {
        // Anggaran tebakan gagal per email LINTAS kode + lockout progresif (pola
        // 'verifikasi-kode-global:' registrasi).
        $kunciGlobal = 'kode-masuk-tebakan-global:'.$email;

        if (RateLimiter::tooManyAttempts($kunciGlobal.':kunci', 1)) {
            Hash::check($kode, '$2y$12$zvE84dMnDZanyenJ2jWUxOZGuB9efytA17S/ytTGxJ0g8NqvekMve');
            Log::warning('Kode masuk gagal: lockout tebakan per email', ['email' => $email, 'hasil' => 'lockout']);

            return false;
        }

        // Klaim slot tebakan atomik bersyarat sebelum Hash::check: tebakan paralel
        // melebihi batas ditolak tanpa dievaluasi hash-nya.
        $maksAttempts = (int) config('otp.max_attempts', 5);
        $record = LoginVerificationCode::where('email', $email)
            ->whereNull('used_at')
            ->latest()
            ->first();

        // Klaim diikat ke baris yang dibaca ini: bila kode diganti
        // bersamaan, klaim pada baris lama gagal (0 baris) dan
        // tebakan tidak dievaluasi terhadap kode penggantinya.
        $diklaim = $record === null ? 0 : LoginVerificationCode::whereKey($record->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', $maksAttempts)
            ->increment('attempts');

        if ($diklaim === 0) {
            // Samakan waktu dengan jalur kode hidup.
            Hash::check($kode, '$2y$12$zvE84dMnDZanyenJ2jWUxOZGuB9efytA17S/ytTGxJ0g8NqvekMve');
            Log::warning('Kode masuk gagal: kode tidak valid', ['email' => $email, 'hasil' => 'kode_tidak_valid']);

            return false;
        }

        $record = $record->fresh();

        if ($record === null) {
            Hash::check($kode, '$2y$12$zvE84dMnDZanyenJ2jWUxOZGuB9efytA17S/ytTGxJ0g8NqvekMve');
            Log::warning('Kode masuk gagal: kode tidak valid', ['email' => $email, 'hasil' => 'kode_tidak_valid']);

            return false;
        }

        if (! Hash::check($kode, $record->code_hash)) {
            // Anggaran global naik untuk SETIAP tebakan salah yang
            // dievaluasi, lintas kode (M1).
            RateLimiter::hit($kunciGlobal, LockoutProgresif::JENDELA_DETIK);

            if (RateLimiter::attempts($kunciGlobal) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                LockoutProgresif::kenakan($kunciGlobal.':kunci', $kunciGlobal.':kunci-ke', $kunciGlobal);
                Log::warning('Kode masuk gagal: lockout tebakan per email tercapai', ['email' => $email, 'hasil' => 'lockout']);
            }

            if ($record->attempts >= $maksAttempts) {
                LoginVerificationCode::whereKey($record->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]);
                Log::warning('Kode masuk gagal: kode hangus', ['email' => $email, 'hasil' => 'kode_hangus']);

                // R04: tebakan kode terhadap email akun admin terlihat di Riwayat
                // Audit saat kode hangus (bukan tiap tebakan, supaya audit tidak
                // dibanjiri). Hunt 22 r16: admin tidak punya kode masuk —
                // ini tebakan ke email admin, namanya harus jujur begitu.
                $pemilik = User::where('email', $email)->first();
                if ($pemilik !== null && $pemilik->isAdmin()) {
                    AdminAuditLog::catat(
                        $pemilik->id,
                        'kode_masuk_admin_hangus',
                        'Tebakan kode ke email admin hangus sesudah '.$maksAttempts.' tebakan salah.',
                    );
                }
            } else {
                Log::warning('Kode masuk gagal: kode salah', ['email' => $email, 'hasil' => 'kode_salah']);
            }

            return false;
        }

        $berhasil = ImmediateTransaction::run(function () use ($email, $record) {
            // Hunt 23 A-S2/B-S5: kunci baris kode (no-op di SQLite,
            // serial di MySQL) untuk cek + habiskan sekali-pakai.
            $segar = LoginVerificationCode::whereKey($record->id)->lockForUpdate()->first();

            // attempts boleh sudah mencapai batas oleh klaim kita
            // sendiri (evaluasi ke-5 yang benar) — yang menentukan
            // di sini hanya belum terpakai + belum kedaluwarsa.
            if ($segar === null || $segar->used_at !== null || ! $segar->expires_at->isFuture()) {
                return false;
            }

            // Sekali pakai: semua kode email ini habis.
            LoginVerificationCode::where('email', $email)->delete();

            return true;
        }, 3);

        if ($berhasil) {
            // Keberhasilan membersihkan anggaran tebakan per email
            // (pola verifikasi registrasi) — pengguna sah tidak
            // mewarisi sisa anggaran percobaan gagal sebelumnya.
            RateLimiter::clear($kunciGlobal);
            Log::info('Kode masuk berhasil', ['email' => $email, 'hasil' => 'berhasil']);
        }

        return $berhasil;
    }

    /** Kembalikan satu slot reservasi jeda + kuota (Hunt 22 M1) — hanya
     * untuk pengiriman yang terbukti tidak terkirim. Di bawah kunci
     * per-email yang sama dan hanya bila penghitung masih > 0, supaya
     * pengembalian sesudah jendela kedaluwarsa tidak menciptakan slot
     * negatif/ekstra. Hunt 23 A-r03: hanya bila masih dalam jendela
     * jeda reservasi itu sendiri ($padaReservasi + 60 detik) — SMTP
     * yang gagal sesudah >60 detik tidak boleh menghapus jeda/kuota
     * kiriman berikutnya; slot basi hangus (gagal-tertutup). */
    private function kembalikanSlotKirim(string $email, ?int $padaReservasi): void
    {
        if ($padaReservasi === null
            || now()->timestamp - $padaReservasi >= self::KIRIM_JEDA_DETIK) {
            return;
        }

        try {
            GerbangMasuk::denganKunciEmail('kode-masuk-kirim-kunci', $email, function () use ($email) {
                if (RateLimiter::attempts($this->kunciJeda($email)) > 0) {
                    RateLimiter::decrement($this->kunciJeda($email), self::KIRIM_JEDA_DETIK);
                }

                if (RateLimiter::attempts($this->kunciKuota($email)) > 0) {
                    RateLimiter::decrement($this->kunciKuota($email), self::KIRIM_JENDELA_DETIK);
                }
            });
        } catch (LockTimeoutException) {
            // Slot tidak terembalikan = jeda/kuota terhitung seperti
            // terkirim; gagal-tertutup, bukan celah banjir.
            Log::warning('Kembalikan slot kirim kode masuk gagal: kunci sibuk', ['email' => $email]);
        }
    }

    private function kunciJeda(string $email): string
    {
        return 'kode-masuk-kirim-ulang-jeda:'.$email;
    }

    private function kunciKuota(string $email): string
    {
        return 'kode-masuk-kirim-ulang-global:'.$email;
    }
}
