<?php

namespace App\Http\Controllers;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\SimpleCaptcha;
use App\Support\GerbangMasuk;
use App\Support\LockoutProgresif;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AdminAuthController extends Controller
{
    /** Hash bcrypt dari string acak yang tidak dipakai akun mana pun — hanya umpan untuk
     * pemeriksaan hash dummy di login() (bukan kredensial). */
    private const DUMMY_PASSWORD_HASH = '$2y$12$zvE84dMnDZanyenJ2jWUxOZGuB9efytA17S/ytTGxJ0g8NqvekMve';

    /** Penanda reservasi login ditolak karena kunci reservasi sibuk
     * (LockTimeoutException) — BUKAN kunci lockout sungguhan, jadi
     * pesannya jujur "sistem sibuk" (Hunt 23 B-r8), bukan lockout
     * palsu "coba lagi setelah 1 menit". Tidak bisa bertabrakan
     * dengan kunci lockout asli (selalu berawalan 'admin-login'). */
    private const PENOLAK_SIBUK = 'sistem-sibuk';

    // Kunci login admin: throttle middleware (5/menit per IP) saja tidak cukup. Karena
    // itu ada lapis kedua: lockout progresif per kombinasi email+IP.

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
    private static function pesanLockout(string $kunciTerkunci): string
    {
        $menit = max(1, (int) ceil(RateLimiter::availableIn($kunciTerkunci) / 60));

        return 'Terlalu banyak percobaan masuk yang gagal. Coba lagi setelah '.$menit.' menit.';
    }

    /** Reservasi satu slot percobaan login admin SEBELUM Hash::check (Hunt 22
     * M1): cek lockout + ambang + hit penghitung per-(email, IP) dan global
     * atomik di bawah kunci per-email, supaya gelombang paralel tidak
     * mengevaluasi kata sandi melebihi anggaran. Kata sandi benar
     * membersihkan penghitung (login()); yang gagal diselesaikan
     * selesaikanLoginGagal(). Mengembalikan kunci lockout yang menolak
     * (untuk pesan sisa waktu), atau null bila slot tereservasi. Ambang
     * diperiksa SEBELUM menambah: percobaan yang masih dalam anggaran
     * (termasuk yang benar pada slot terakhir) tetap dievaluasi. */
    private function reservasiPercobaan(string $kunciPercobaan, string $kunciTerkunci, string $kunciHitung, string $email, string $ip, string $kunciGlobalPercobaan, string $kunciGlobalTerkunci, string $kunciGlobalHitung): ?string
    {
        try {
            return GerbangMasuk::denganKunciEmail('admin-login-kunci', $email, function () use ($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung) {
                if (RateLimiter::tooManyAttempts($kunciTerkunci, 1)) {
                    Log::warning('Login admin ditolak: lockout', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);

                    return $kunciTerkunci;
                }

                if (RateLimiter::tooManyAttempts($kunciGlobalTerkunci, 1)) {
                    Log::warning('Login admin ditolak: lockout global', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);

                    return $kunciGlobalTerkunci;
                }

                // Anggaran sudah habis oleh reservasi sebelumnya (mis.
                // gelombang paralel yang masih berjalan): kenakan lockout
                // sekarang, percobaan ini tidak dievaluasi hash-nya.
                $terkunci = [];

                if (RateLimiter::attempts($kunciPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN) {
                    self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                    $terkunci[] = 'per-IP';
                }

                if (RateLimiter::attempts($kunciGlobalPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                    self::kenakanLockout($kunciGlobalTerkunci, $kunciGlobalHitung, $kunciGlobalPercobaan);
                    $terkunci[] = 'global per email';
                }

                if ($terkunci !== []) {
                    $this->auditLockoutAdmin($email, $ip, $terkunci);
                    Log::warning('Login admin ditolak: lockout tercapai', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);

                    return $kunciTerkunci;
                }

                RateLimiter::hit($kunciPercobaan, LockoutProgresif::JENDELA_DETIK);
                RateLimiter::hit($kunciGlobalPercobaan, LockoutProgresif::JENDELA_DETIK);

                return null;
            });
        } catch (LockTimeoutException) {
            // Gagal-tertutup: kunci reservasi sibuk = jangan evaluasi,
            // tetapi jujur bukan lockout (Hunt 23 B-r8).
            Log::warning('Login admin ditolak: kunci reservasi sibuk', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);

            return self::PENOLAK_SIBUK;
        }
    }

    /** Selesaikan satu percobaan login admin yang gagal: penghitungnya
     * SUDAH naik saat reservasi (reservasiPercobaan), jadi di sini hanya
     * kenakan lockout progresif bila ambang tercapai + catat log. Tanpa
     * kata sandi yang dicoba. */
    private function selesaikanLoginGagal(string $kunciPercobaan, string $kunciTerkunci, string $kunciHitung, string $email, string $ip, string $kunciGlobalPercobaan, string $kunciGlobalTerkunci, string $kunciGlobalHitung): void
    {
        try {
            GerbangMasuk::denganKunciEmail('admin-login-kunci', $email, function () use ($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung) {
                $terkunci = [];

                if (RateLimiter::attempts($kunciPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN) {
                    self::kenakanLockout($kunciTerkunci, $kunciHitung, $kunciPercobaan);
                    $terkunci[] = 'per-IP';
                }

                if (RateLimiter::attempts($kunciGlobalPercobaan) >= LockoutProgresif::MAKS_PERCOBAAN_GLOBAL) {
                    self::kenakanLockout($kunciGlobalTerkunci, $kunciGlobalHitung, $kunciGlobalPercobaan);
                    $terkunci[] = 'global per email';
                }

                if ($terkunci !== []) {
                    // Hunt 22 r07: lockout tercapai terlihat di Riwayat
                    // Audit (bukan tiap kegagalan, supaya tidak banjir).
                    $this->auditLockoutAdmin($email, $ip, $terkunci);
                    Log::warning('Login admin ditolak: lockout tercapai', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);
                } else {
                    Log::warning('Login admin gagal', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);
                }
            });
        } catch (LockTimeoutException) {
            Log::warning('Login admin gagal (penyelesaian lockout tertunda: kunci sibuk)', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);
        }
    }

    /** Audit lockout login admin — hanya bila email itu benar-benar akun
     * admin (serangan ke email warga/tidak dikenal tidak mengotori Riwayat
     * Audit dan tidak punya admin_id untuk dicatat). */
    private function auditLockoutAdmin(string $email, string $ip, array $lingkup): void
    {
        $pemilik = User::where('email', $email)->first();

        if ($pemilik !== null && $pemilik->isAdmin()) {
            AdminAuditLog::catat(
                $pemilik->id,
                'lockout_login_admin',
                'Lockout login admin tercapai ('.implode(' + ', $lingkup).') dari IP '.$ip.'.',
            );
        }
    }

    public function showLoginForm(Request $request)
    {
        // Admin yang sudah login tidak perlu lagi melihat form masuk — langsung ke dasbor
        // admin (sama seperti login warga yang mengarahkan ke Riwayat Saya).
        if (Auth::guard('admin')->check()) {
            // Admin yang wajib ganti kata sandi diarahkan ke Pengaturan.
            if (GerbangMasuk::adminWajibGantiSandi()) {
                return redirect()->route('admin.settings')
                    ->with('error', 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');
            }

            return redirect()->route('admin.dashboard');
        }

        return view('admin.login', [
            // Soal captcha hitung-hitungan (kunci 'admin-masuk', berbeda dari kunci
            // 'masuk' warga supaya tantangan di kedua form tidak saling merusak bila
            // dibuka di tab berbeda) — sama seperti login warga (SimpleCaptcha).
            'captchaQuestion' => SimpleCaptcha::pastikan($request, 'admin-masuk'),
        ]);
    }

    public function login(Request $request)
    {
        // Hunt 22 r12: selama must_change, POST auth ditolak (ganti akun
        // bukan jalan keluar) — kecuali keluar/darurat. Samakan GET/POST.
        if (GerbangMasuk::adminWajibGantiSandi()) {
            return redirect()->route('admin.settings')
                ->with('error', 'Kiriman Anda belum tersimpan. Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');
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

        // Captcha — diperiksa sebelum lockout dihitung: hanya percobaan yang lolos
        // captcha yang mengisi penghitung lockout, supaya orang jahat tidak bisa mengunci
        // email admin dengan 10 percobaan gagal.
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'admin-masuk')) !== null) {
            return back()
                ->withErrors(['captcha' => $pesanCaptcha])
                ->onlyInput('email');
        }

        // Normalisasi email: huruf kecil + tanpa spasi — SQLite '=' case-sensitive, jadi
        // 'Admin@Contoh.id' dan 'admin@contoh.id' harus jadi satu akun (dan satu kunci
        // lockout) yang sama.
        $email = Str::lower(trim($credentials['email']));
        $ip = $request->ip();

        // Lockout progresif per (email, IP) — (kunci berbeda dari 'masuk:' warga supaya
        // tidak saling mengunci; lihat konstanta di atas untuk skemanya).
        $kunciPercobaan = 'admin-login:'.$email.':'.$ip;
        $kunciTerkunci = $kunciPercobaan.':kunci';
        $kunciHitung = $kunciPercobaan.':kunci-ke';

        // Lockout global per email — lapis tambahan di atas kunci per-(email, IP) di
        // atas, bukan pengganti. Akun admin hanya satu dan bernilai paling tinggi, jadi
        // tebakan terdistribusi terhadapnya yang ditutup di sini.
        $kunciGlobalPercobaan = 'admin-login-global:'.$email;
        $kunciGlobalTerkunci = $kunciGlobalPercobaan.':kunci';
        $kunciGlobalHitung = $kunciGlobalPercobaan.':kunci-ke';

        // Hunt 22 M1: reservasi slot percobaan atomik sebelum Hash::check.
        $kunciPenolak = $this->reservasiPercobaan($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung);

        if ($kunciPenolak !== null) {
            return back()
                ->withErrors(['email' => $kunciPenolak === self::PENOLAK_SIBUK
                    ? 'Sistem sedang sibuk, coba lagi sebentar.'
                    : self::pesanLockout($kunciPenolak)])
                ->onlyInput('email');
        }

        // Samakan waktu respons untuk email yang ada dan yang tidak ada (dummy hash),
        // samakan pesannya — anti-enumerasi. Kata sandi diperiksa manual supaya cek role
        // di bawah bisa membalas akun warga persis seperti kredensial salah.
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

        // Cek role: akun warga dibalas persis seperti kredensial salah supaya tidak bocor
        // bahwa akunnya ada tapi berrole warga.
        if (! $user->isAdmin()) {
            $this->selesaikanLoginGagal($kunciPercobaan, $kunciTerkunci, $kunciHitung, $email, $ip, $kunciGlobalPercobaan, $kunciGlobalTerkunci, $kunciGlobalHitung);

            return back()
                ->withErrors(['email' => 'Email atau kata sandi salah.'])
                ->onlyInput('email');
        }

        // Kata sandi benar membersihkan penghitung reservasi (termasuk
        // slot percobaan ini sendiri) — login sah tidak ikut terkunci.
        try {
            GerbangMasuk::denganKunciEmail('admin-login-kunci', $email, function () use ($kunciPercobaan, $kunciGlobalPercobaan) {
                RateLimiter::clear($kunciPercobaan);
                RateLimiter::clear($kunciGlobalPercobaan);
            });
        } catch (LockTimeoutException) {
            RateLimiter::clear($kunciPercobaan);
            RateLimiter::clear($kunciGlobalPercobaan);
        }

        // Kode verifikasi 6 digit khusus warga — admin masuk tanpa kode. Email + kata
        // sandi + bukti manusia benar = langsung Dashboard. Intended hanya halaman
        // Dashboard yang masih segar; intended halaman publik/basi dibuang.
        GerbangMasuk::siapkanIntendedUntukGuard($request, 'admin');

        // Hunt 22 r14: staf must_change mendarat di Pengaturan DULU dan
        // intended-nya TIDAK dikonsumsi — disimpan (umurnya disegarkan)
        // untuk sesudah kata sandi diganti.
        $wajibGantiSandi = (bool) $user->must_change_password;
        $tujuan = $wajibGantiSandi
            ? route('admin.settings')
            : GerbangMasuk::ambilIntended($request, 'admin', route('admin.dashboard'));

        if ($wajibGantiSandi) {
            GerbangMasuk::segarkanUmurIntended($request);
        }

        // Ganti akun tanpa keluar: kedua guard lama ditutup dan jejak akun sebelumnya
        // dibersihkan sebelum sesi admin diberikan.
        // ZIP #130: sesi dashboard dan website terpisah.
        Auth::guard('admin')->logout();
        GerbangMasuk::bersihkanJejakAkunLama($request);
        $request->session()->forget(['sesi_admin', 'admin_login_at', 'masuk_pending']);

        Auth::guard('admin')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        // Penanda sesi admin (sama seperti login admin lama).
        $request->session()->put('sesi_admin', true);
        $request->session()->put('admin_login_at', now()->timestamp);
        AdminAuditLog::catat($user->id, 'masuk_admin');
        Log::info('Login admin berhasil', ['email' => $email, 'ip' => $ip, 'guard' => 'admin']);

        if ($wajibGantiSandi) {
            return redirect()->to($tujuan)
                ->with('error', 'Kata sandi admin masih kata sandi awal — silakan ganti kata sandi terlebih dahulu.');
        }

        return redirect()->to($tujuan);
    }

    public function logout(Request $request)
    {
        // Tangkap id admin sebelum logout — sesudah logout guard tidak lagi mengenal
        // penggunanya (logout admin juga dicatat di jejak audit, sama seperti login
        // berhasil).
        $adminId = Auth::guard('admin')->id();

        // ZIP #130: keluar dashboard hanya menutup sesi dashboard,
        // sesi website tidak ikut keluar.
        Auth::guard('admin')->logout();
        $request->session()->forget(['sesi_admin', 'admin_login_at']);
        $request->session()->regenerate();

        if ($adminId !== null) {
            AdminAuditLog::catat($adminId, 'keluar_admin');
        }

        // Pesan keluar sendiri, tidak ditimpa status gerbang (invalidate di atas juga
        // membuang intended).
        return redirect()->route('admin.login')
            ->with('status', 'Anda sudah keluar dari Dashboard Admin.');
    }
}
