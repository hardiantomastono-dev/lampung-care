<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Support\MailerAman;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;

/** Pemeriksa pra-deploy: gagal bila konfigurasi produksi berbahaya (APP_DEBUG, APP_URL
 * https, cookie Secure, trusted proxy, mail OTP, APP_KEY, SESSION_DRIVER/CACHE_STORE,
 * storage, migrasi). Di luar produksi hanya peringatan; tidak mengubah .env. */
class DeployCheck extends Command
{
    protected $signature = 'deploy:check';

    protected $description = 'Periksa konfigurasi berbahaya sebelum deploy — gagal bila ada pemeriksaan produksi yang tidak lolos (APP_DEBUG, APP_URL, SESSION_SECURE_COOKIE, trusted proxy, kredensial mail OTP, MAIL_MAILER, MAIL_PASSWORD, APP_KEY, symlink/direktori storage, SESSION_DRIVER, CACHE_STORE, SESSION_BLOCK, fingerprint APP_KEY, tabel cache/sessions, ekstensi PHP, format APP_KEY, storage bisa-ditulis, file SQLite, migrasi pending, WA_GATEWAY_URL).';

    public function handle(): int
    {
        $env = (string) config('app.env');
        $debug = (bool) config('app.debug');
        $isProduction = $env === 'production';

        $failures = [];
        $warnings = [];

        // Di produksi: kegagalan. Di luar produksi: hanya peringatan.
        $catat = function (string $pesan) use ($isProduction, &$failures, &$warnings): void {
            if ($isProduction) {
                $failures[] = $pesan;
            } else {
                $warnings[] = $pesan;
            }
        };

        // --- APP_DEBUG (OWASP #16, perilaku lama dipertahankan) ---
        if ($isProduction && $debug) {
            $failures[] = 'APP_DEBUG=true saat APP_ENV=production. '
                .'Halaman error akan menampilkan jejak stack + potongan kode sumber + nilai env ke pengunjung. '
                .'Setel APP_DEBUG=false di .env produksi, lalu jalankan deploy:check ulang.';
        }

        // --- (S-20a) APP_URL harus domain asli https ---
        $url = (string) config('app.url', '');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $urlOk = $scheme === 'https'
            && $host !== ''
            && ! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);

        if (! $urlOk) {
            $catat("APP_URL harus domain asli https di produksi (saat ini: '{$url}'). "
                .'Tautan konfirmasi ganti email admin dibuat dari APP_URL, jadi APP_URL http/localhost membuat tautan itu tidak aman atau salah alamat — dan cookie Secure mengikuti APP_URL. '
                .'Setel APP_URL=https://domain-anda di .env produksi, lalu jalankan deploy:check ulang.');
        }

        // QR kode lacak meng-encode APP_URL apa adanya. Bila host APP_URL masih
        // localhost/127.0.0.1, QR ter-render normal tapi hasil pindaian mengarah ke
        // host yang tidak bisa dibuka dari HP warga.
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            $warnings[] = "APP_URL masih menunjuk host lokal ('{$url}') — kode QR kode lacak meng-encode APP_URL apa adanya, jadi hasil pindaian QR dari HP warga tidak bisa dibuka. Setel APP_URL ke domain produksi (https) sebelum deploy.";
        }

        // SESSION_DRIVER=database syarat deploy. Pencabutan sesi admin menghapus
        // baris dari tabel `sessions` (AdminController::cabutSesiAdminLain,
        // AuthController::cabutSesiAdminMilikUser).
        if ((string) config('session.driver', '') !== 'database') {
            $catat('SESSION_DRIVER harus database di produksi (saat ini: \''.config('session.driver', '').'\') — pencabutan sesi admin hanya bekerja dengan driver database (menghapus baris tabel sessions); di driver lain sesi admin curian bertahan melewati ganti kata sandi. '
                .'Setel SESSION_DRIVER=database di .env produksi (dan pastikan tabel sessions sudah termigrasi), lalu jalankan deploy:check ulang.');
        }

        // CACHE_STORE harus persisten antar-request. SEMUA kontrol keamanan
        // berbasis RateLimiter bergantung pada cache store yang persisten: lockout
        // login admin/warga, lockout OTP request/tebakan.
        // Hunt 30 A-r07: persistensi dinilai dari DRIVER EFEKTIF
        // definisi store aktif (termasuk anak failover), bukan NAMA
        // store — store bernama 'database' berdriver array/file dulu
        // lolos hijau padahal semua lockout mati diam-diam, dan store
        // kustom persisten bernama lain gagal palsu.
        $cacheStore = (string) config('cache.default', '');
        $driverCacheEfektif = $this->driverCacheAktif();
        $driverCacheTidakPersisten = array_values(array_diff($driverCacheEfektif, ['database', 'redis', 'memcached']));

        if ($driverCacheEfektif === [] || $driverCacheTidakPersisten !== []) {
            $catat("CACHE_STORE harus database, redis, atau memcached (driver efektif) di produksi (store aktif: '{$cacheStore}', driver efektif: '".implode('/', $driverCacheEfektif ?: ['(tidak ada)'])."') — lockout login/OTP/lacak/Riwayat berbasis RateLimiter hanya bekerja bila cache persisten antar-request; dengan driver itu lockout diam-diam tidak bekerja dan brute-force tidak terkunci. "
                .'Setel CACHE_STORE=database di .env produksi (dan pastikan definisi store-nya benar-benar berdriver database), lalu jalankan deploy:check ulang.');
        }

        // Hunt 30 B-r11: anak rantai cache/queue tak terdefinisi,
        // rantai failover tanpa anak, dan driver asing digagalkan —
        // dulu hijau lalu melempar di pemakaian pertama.
        foreach ($this->masalahRantaiCache() as $masalahCache) {
            $catat('Rantai cache aktif bermasalah: '.$masalahCache.' — cache akan melempar saat pertama dipakai. Perbaiki definisi cache.stores / CACHE_STORE, lalu jalankan deploy:check ulang.');
        }
        foreach ($this->masalahRantaiQueue() as $masalahQueue) {
            $catat('Rantai queue aktif bermasalah: '.$masalahQueue.' — job akan melempar saat pertama dikirim. Perbaiki definisi queue.connections / QUEUE_CONNECTION, lalu jalankan deploy:check ulang.');
        }

        // Tabel cache/sessions ADA bila driver database. Hunt 30
        // A-r07: tabel cache dituntut dari driver efektif, bukan nama
        // store. Hunt 31 A-r03: nama tabel + koneksi dari DEFINISI
        // efektif (store database aktif: connection/table +
        // lock_connection/lock_table bawaan cache_locks; sesi:
        // session.connection/session.table), bukan nama+koneksi
        // default — DB_CACHE_CONNECTION ke database kedua yang belum
        // termigrasi dulu hijau-palsu, tabel kustom yang benar ada
        // gagal palsu, dan cache_locks tidak pernah diperiksa.
        // Gerbang migrations pada koneksi DEFAULT saja (aplikasi
        // sudah pernah migrasi): koneksi target yang belum pernah
        // termigrasi justru skenario A-r03 yang harus gagal, bukan
        // dilewati; instalasi yang sama sekali belum migrasi tetap
        // perilaku lama (cek tabel dilewati).
        try {
            $aplikasiSudahMigrasi = Schema::hasTable('migrations');
        } catch (\Throwable) {
            $aplikasiSudahMigrasi = true;
        }
        $tabelDiperiksa = [];
        $periksaTabel = function (?string $koneksi, string $tabel, string $pesan) use ($catat, &$tabelDiperiksa, $aplikasiSudahMigrasi): void {
            if (! $aplikasiSudahMigrasi) {
                return;
            }
            $kunci = ($koneksi ?? '').'|'.$tabel;
            if (isset($tabelDiperiksa[$kunci])) {
                return;
            }
            $tabelDiperiksa[$kunci] = true;

            try {
                if (Schema::connection($koneksi)->hasTable($tabel)) {
                    return;
                }
            } catch (\Throwable) {
                // Koneksi tidak bisa dibuka/tak terdefinisi: tabelnya
                // jelas tidak bisa dipakai — laporkan, jangan hijau.
            }

            $catat($pesan);
        };

        foreach ($this->definisiCacheAktif() as $definisiCache) {
            if (strtolower(trim((string) ($definisiCache['driver'] ?? ''))) !== 'database') {
                continue;
            }
            $koneksiCache = trim((string) ($definisiCache['connection'] ?? '')) ?: null;
            $tabelCache = trim((string) ($definisiCache['table'] ?? '')) ?: 'cache';
            $koneksiLock = trim((string) ($definisiCache['lock_connection'] ?? '')) ?: $koneksiCache;
            $tabelLock = trim((string) ($definisiCache['lock_table'] ?? '')) ?: 'cache_locks';
            $labelKoneksiCache = $koneksiCache ?? (string) config('database.default', '');
            $labelKoneksiLock = $koneksiLock ?? (string) config('database.default', '');

            $periksaTabel($koneksiCache, $tabelCache,
                "Cache aktif berdriver database tapi tabel '{$tabelCache}' TIDAK ADA pada koneksi '{$labelKoneksiCache}' (definisi store cache aktif) — semua lockout RateLimiter (login, OTP, /lacak, Riwayat) akan melempar QueryException dan 500. Jalankan migrasi (`php artisan migrate`) pada koneksi itu, atau perbaiki DB_CACHE_CONNECTION/DB_CACHE_TABLE, lalu jalankan deploy:check ulang.");
            $periksaTabel($koneksiLock, $tabelLock,
                "Cache aktif berdriver database tapi tabel kunci '{$tabelLock}' TIDAK ADA pada koneksi '{$labelKoneksiLock}' (definisi store cache aktif) — kunci cache (lockout RateLimiter) akan melempar QueryException dan 500. Jalankan migrasi (`php artisan migrate`) pada koneksi itu, atau perbaiki DB_CACHE_LOCK_CONNECTION/DB_CACHE_LOCK_TABLE, lalu jalankan deploy:check ulang.");
        }

        if ((string) config('session.driver', '') === 'database') {
            $koneksiSesi = trim((string) (config('session.connection') ?? '')) ?: null;
            $tabelSesi = trim((string) (config('session.table') ?? '')) ?: 'sessions';
            $labelKoneksiSesi = $koneksiSesi ?? (string) config('database.default', '');
            $periksaTabel($koneksiSesi, $tabelSesi,
                "SESSION_DRIVER=database tapi tabel sesi '{$tabelSesi}' TIDAK ADA pada koneksi '{$labelKoneksiSesi}' (session.connection/session.table) — sesi tidak bisa disimpan dan login akan 500. Jalankan migrasi (`php artisan migrate`) pada koneksi itu, atau perbaiki SESSION_CONNECTION/SESSION_TABLE, lalu jalankan deploy:check ulang.");
        }

        // SESSION_BLOCK tidak boleh 0 di produksi. config/session.php: 'block'
        // adalah jumlah detik kunci sesi dipegang (anti-replay captcha +
        // serialisasi request sesi yang sama); 0 = kunci mati.
        if ((int) config('session.block', 10) === 0) {
            $catat('SESSION_BLOCK=0 di produksi — kunci sesi (anti-replay captcha) dimatikan. Hapus SESSION_BLOCK dari .env produksi (bawaan 10) atau setel ke angka > 0, lalu jalankan deploy:check ulang.');
        }

        // Ekstensi PHP yang dipakai fitur inti. Deploy ZIP tidak menjalankan
        // `composer install`, jadi platform check composer TIDAK PERNAH berjalan di
        // server produksi. Ekstensi PDO mengikuti driver database aktif —
        // instalasi MySQL tidak dituntut pdo_sqlite, dan sebaliknya
        // (Hunt 27 C-r10).
        foreach ($this->ekstensiWajib() as $ekstensi => $kegunaan) {
            if (! extension_loaded($ekstensi)) {
                $catat("Ekstensi PHP '{$ekstensi}' TIDAK DIMUAT di instalasi PHP ini — fitur inti yang memakainya akan gagal di produksi ({$kegunaan}). Pasang ekstensi itu di PHP produksi, lalu jalankan deploy:check ulang.");
            }
        }

        // SESSION_SECURE_COOKIE harus true saat production: bila false, cookie sesi
        // bisa terkirim lewat HTTP polos dan dibajak. Jangan hanya mengandalkan
        // APP_URL https.
        if (! (bool) config('session.secure')) {
            if ($isProduction && $scheme === 'https') {
                $failures[] = 'APP_URL sudah https:// tapi SESSION_SECURE_COOKIE harus true dan saat ini TIDAK true — cookie sesi bisa terkirim lewat HTTP polos dan dibajak. Setel SESSION_SECURE_COOKIE=true secara eksplisit di .env produksi (jangan hanya mengandalkan APP_URL — bila situs di-serve HTTPS di balik proxy sementara APP_URL masih http, cookie Secure ikut hilang), lalu jalankan deploy:check ulang.';
            } else {
                $catat('SESSION_SECURE_COOKIE harus true di produksi — kalau tidak, cookie sesi bisa terkirim lewat HTTP polos dan dibajak. '
                    .'Setel SESSION_SECURE_COOKIE=true di .env produksi (nilai ini otomatis true bila APP_URL sudah https; bila APP_URL sudah https tapi pemeriksaan ini masih gagal, berarti ada yang menimpa SESSION_SECURE_COOKIE=false secara eksplisit).');
            }
        }

        // --- (S-20c) Trusted proxy terkonfigurasi, bukan wildcard ---
        $proxies = $this->trustedProxiesTerkonfigurasi();

        if ($proxies === null || $proxies === [] || $proxies === '') {
            $catat('Trusted proxy BELUM dikonfigurasi — daftar di bootstrap/app.php ($middleware->trustProxies(at: [...])) masih kosong. '
                .'Bila aplikasi duduk di balik proxy publik (mis. load balancer hosting), tambahkan IP proxy itu ke daftar — kalau tidak, X-Forwarded-Proto tidak dibaca sehingga isSecure() salah dan cookie Secure / redirect HTTPS bisa rusak. '
                .'Bila deploy langsung tanpa proxy (seperti sekarang), pastikan daftar berisi proxy lokal / jaringan privat saja (127.0.0.1, ::1, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16).');
        } elseif ($this->trustedProxiesMengandungWildcard($proxies)) {
            $catat("Trusted proxy memakai wildcard '*' — siapa pun bisa memalsukan header X-Forwarded-For dan mereset semua pembatas berbasis IP (throttle /lapor, /masuk, /admin/login, /dukung). "
                .'Hapus \'*\' dari daftar di bootstrap/app.php dan ganti dengan IP proxy yang sebenarnya.');
        }

        // Rentang privat penuh = GAGAL di produksi. Daftar saat ini mempercayai
        // SELURUH 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 — host mana pun di
        // rentang itu bisa memalsukan X-Forwarded-For.
        if ($this->trustedProxiesMemakaiRentangPrivat($proxies)) {
            $catat('Trusted proxy masih memakai rentang privat PENUH (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16) — host mana pun di rentang itu bisa memalsukan X-Forwarded-For dan mereset semua pembatas berbasis IP. SEMPITKAN daftar di bootstrap/app.php ke IP proxy produksi yang sebenarnya (lihat README bagian "Trusted proxies"); jangan biarkan rentang penuh di produksi.');
        }

        // --- (S-20d) Kredensial mail OTP terisi ---
        // Hunt 30 A-r07/B-r11: username/host/kata sandi SMTP diperiksa
        // pada definisi mailer daun yang BENAR-BENAR bertransport smtp
        // di bawah (mailerSmtp), bukan selalu mail.mailers.smtp —
        // mailer non-SMTP tidak lagi dituntut username SMTP, dan
        // username kosong pada definisi smtp kustom yang dipakai
        // tidak lagi lolos.
        $fromAddress = trim((string) (config('mail.from.address') ?? ''));

        if ($fromAddress === '' || $fromAddress === 'hello@example.com' || ! filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            $catat("MAIL_FROM_ADDRESS belum diisi alamat pengirim yang benar (saat ini: '{$fromAddress}'). "
                .'Isi MAIL_FROM_ADDRESS di .env produksi — biasanya sama dengan MAIL_USERNAME — lalu jalankan deploy:check ulang.');
        }

        // MAIL_MAILER saat production. config/mail.php default mailer = 'log': bila
        // .env produksi tertinggal MAIL_MAILER=log, URL verifikasi bertanda tangan
        // (token reset akun) tertulis polos ke storage/logs/laravel.log.
        $mailer = trim((string) config('mail.default', ''));

        // Hunt 29 B-r11: mailer kosong / tidak terdefinisi (salah ketik
        // MAIL_MAILER) bukan transport log/array, jadi dulu lolos —
        // padahal kiriman kode pertama akan melempar di runtime.
        if (! MailerAman::mailerTerdefinisi($mailer)) {
            $catat("MAIL_MAILER kosong atau tidak terdefinisi di config mail.mailers (saat ini: '{$mailer}') — semua kiriman kode/tautan akan melempar saat runtime. "
                .'Setel MAIL_MAILER=smtp di .env produksi (dengan MAIL_USERNAME/MAIL_PASSWORD Gmail pengirim), lalu jalankan deploy:check ulang.');
        }

        $transportBerbahaya = MailerAman::transportBerbahaya($mailer);
        if ($transportBerbahaya !== []) {
            $catat("MAIL_MAILER={$mailer} saat production — mailer efektif mengandung transport ".implode('/', $transportBerbahaya).' (termasuk lewat rantai failover/roundrobin): '
                .(in_array('log', $transportBerbahaya, true)
                    ? 'kode/tautan bertanda tangan bisa tertulis polos ke storage/logs/laravel.log saat transport utama gagal. '
                    : 'mail (termasuk OTP) bisa ditelan tanpa dikirim — warga tidak pernah menerima OTP. ')
                .'Setel MAIL_MAILER=smtp di .env produksi (dengan MAIL_USERNAME/MAIL_PASSWORD Gmail pengirim) dan pastikan rantai failover/roundrobin tidak memuat log/array, lalu jalankan deploy:check ulang.');
        }

        // Hunt 30 A-r07/B-r11: anak failover/roundrobin tak
        // terdefinisi, rantai tanpa anak, transport asing — gagal,
        // bukan hijau lalu melempar di kiriman kode pertama.
        foreach (MailerAman::masalahRantai($mailer) as $masalahMailer) {
            $catat('Rantai mailer aktif bermasalah: '.$masalahMailer.' — kiriman kode/tautan pertama akan melempar/gagal di runtime. Perbaiki definisi mail.mailers / MAIL_MAILER, lalu jalankan deploy:check ulang.');
        }

        // H13-M20 + Hunt 29 B-r11 + Hunt 30 A-r07/B-r11: mailer
        // bertransport smtp tanpa username/host/kata sandi = OTP tidak
        // akan pernah terkirim. Ketiganya diperiksa pada definisi
        // mailer yang BENAR-BENAR bertransport smtp (termasuk anak
        // failover/roundrobin + mailer kustom), bukan selalu
        // mail.mailers.smtp.
        foreach (MailerAman::mailerSmtp($mailer) as $namaMailerSmtp) {
            $definisiSmtp = (array) config("mail.mailers.{$namaMailerSmtp}", []);
            // Hunt 31 A-r04: field url (MAIL_URL pada definisi smtp
            // bawaan) menimpa host/port/username/password di
            // MailManager::getConfig — kredensial dinilai dari URL
            // itu bila ada, bukan dituntut dobel di field terpisah.
            // Hunt 31 C-r07: pesan menyebut kunci config definisi
            // ini sebagai sumber kebenaran; nama env bawaan hanya
            // contoh untuk definisi 'smtp' bawaan.
            $contohEnv = $namaMailerSmtp === 'smtp'
                ? static fn (string $env): string => " (untuk definisi smtp bawaan: {$env} di .env produksi)"
                : static fn (string $env): string => '';
            $contohEnvKosong = $namaMailerSmtp === 'smtp'
                ? static fn (string $env): string => " (untuk definisi smtp bawaan: {$env} kosong)"
                : static fn (string $env): string => '';
            // Hunt 32 A-r04: nilai dinilai adalah konfigurasi
            // EFEKTIF sesudah ConfigurationUrlParser — parser yang
            // sama yang dipakai MailManager::getConfig. Komponen
            // query (?scheme=&port=&username=) menimpa segalanya di
            // runtime dan komponen kosong (smtp://@host, ?username=)
            // menimpa field terisi; parse_url mentah + fallback ke
            // field memberi hijau-palsu untuk keduanya. Scheme URL
            // menjadi TRANSPORT efektif (Arr::pull driver), jadi
            // hanya smtp:// yang sah di sini — smtps:// dan tls://
            // menjadi transport tak dikenal dan melempar di kiriman
            // pertama. URL kosong-string juga menghilangkan
            // transport (isset(url) benar, parser tidak memberi
            // driver).
            $efektifSmtp = $definisiSmtp;
            $transportEfektifSmtp = strtolower(trim((string) ($definisiSmtp['transport'] ?? $namaMailerSmtp)));
            $urlTidakTerbaca = false;
            if (array_key_exists('url', $definisiSmtp) && $definisiSmtp['url'] !== null) {
                try {
                    $terparseSmtp = (new ConfigurationUrlParser)->parseConfiguration($definisiSmtp);
                    $efektifSmtp = array_merge($definisiSmtp, $terparseSmtp);
                    $transportMentahSmtp = $efektifSmtp['driver'] ?? null;
                    $transportEfektifSmtp = is_scalar($transportMentahSmtp)
                        ? trim((string) $transportMentahSmtp)
                        : '';
                    unset($efektifSmtp['driver']);
                } catch (\Throwable) {
                    $urlTidakTerbaca = true;
                    $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi mail.mailers.{$namaMailerSmtp}.url tidak bisa dibaca sebagai URL".$contohEnv('MAIL_URL').' — kiriman kode/tautan pertama akan gagal di runtime. '
                        ."Perbaiki mail.mailers.{$namaMailerSmtp}.url (mis. smtp://pengguna:kata-sandi@host:587), lalu jalankan deploy:check ulang.");
                }
                if (! $urlTidakTerbaca && $transportEfektifSmtp !== 'smtp') {
                    $labelTransportSmtp = $transportEfektifSmtp === '' ? '(kosong)' : $transportEfektifSmtp;
                    $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi transport efektifnya '{$labelTransportSmtp}' sesudah mail.mailers.{$namaMailerSmtp}.url dibaca".$contohEnv('MAIL_URL').' — scheme pada url (dan komponen query driver) menjadi transport di MailManager, jadi hanya smtp:// yang sah; smtps://, tls://, ssl://, starttls://, dan url kosong membuat kiriman kode/tautan pertama melempar. '
                        ."Perbaiki mail.mailers.{$namaMailerSmtp}.url menjadi smtp://pengguna:kata-sandi@host:587 (enkripsi implicit TLS lewat mail.mailers.{$namaMailerSmtp}.scheme = smtps / port 465), atau kosongkan url itu sama sekali (null, bukan string kosong), lalu jalankan deploy:check ulang.");
                }
            }
            $nilaiEfektifSmtp = static function (string $field) use ($efektifSmtp): string {
                $nilai = $efektifSmtp[$field] ?? null;

                return is_scalar($nilai) && ! is_bool($nilai) ? trim((string) $nilai) : '';
            };

            if ($nilaiEfektifSmtp('username') === '') {
                $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi username-nya kosong (mail.mailers.{$namaMailerSmtp}.username kosong pada nilai efektif sesudah url/query dibaca)".$contohEnvKosong('MAIL_USERNAME').' — OTP reset kata sandi tidak bisa dikirim tanpa akun pengirim. '
                    ."Isi mail.mailers.{$namaMailerSmtp}.username".$contohEnv('MAIL_USERNAME').' dengan alamat Gmail pengirim (dan pastikan komponen pengguna/query username pada url tidak kosong menimpanya), lalu jalankan deploy:check ulang.');
            }
            if ($nilaiEfektifSmtp('host') === '') {
                $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi host-nya kosong (mail.mailers.{$namaMailerSmtp}.host kosong pada nilai efektif sesudah url/query dibaca)".$contohEnvKosong('MAIL_HOST').' — koneksi SMTP tidak punya tujuan. '
                    ."Isi mail.mailers.{$namaMailerSmtp}.host".$contohEnv('MAIL_HOST').' (mis. smtp.gmail.com), lalu jalankan deploy:check ulang.');
            }
            if ($nilaiEfektifSmtp('password') === '') {
                $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi kata sandinya kosong (mail.mailers.{$namaMailerSmtp}.password kosong pada nilai efektif sesudah url/query dibaca)".$contohEnvKosong('MAIL_PASSWORD').' — OTP reset kata sandi tidak bisa dikirim (SMTP gagal autentikasi). '
                    ."Isi mail.mailers.{$namaMailerSmtp}.password".$contohEnv('MAIL_PASSWORD').' dengan kata sandi aplikasi Gmail pengirim, lalu jalankan deploy:check ulang.');
            }

            // Hunt 31 B-r06 + Hunt 32 A-r04: port efektif tak sah
            // (bukan angka utuh / di luar 1–65535 / string kosong —
            // Dsn Symfony menuntut ?int, '' melempar TypeError)
            // gagal. Hanya null yang sah sebagai bawaan Symfony.
            $portSmtp = $efektifSmtp['port'] ?? null;
            if ($portSmtp !== null
                && (is_bool($portSmtp) || ! is_scalar($portSmtp)
                    || trim((string) $portSmtp) === ''
                    || ! is_numeric($portSmtp) || (int) $portSmtp != $portSmtp
                    || (int) $portSmtp < 1 || (int) $portSmtp > 65535)) {
                $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi port-nya tidak sah (mail.mailers.{$namaMailerSmtp}.port = '".(is_scalar($portSmtp) && ! is_bool($portSmtp) ? trim((string) $portSmtp) : gettype($portSmtp))."' pada nilai efektif sesudah url/query dibaca)".$contohEnv('MAIL_PORT').' — port SMTP harus angka 1–65535, kiriman kode/tautan pertama akan gagal di runtime. '
                    ."Perbaiki mail.mailers.{$namaMailerSmtp}.port".$contohEnv('MAIL_PORT').' (mis. 587 atau 465), lalu jalankan deploy:check ulang.');
            }

            // Hunt 32 A-r04: scheme efektif hanya smtp/smtps/kosong
            // — persis yang didukung Symfony EsmtpTransportFactory
            // (peka huruf besar/kecil). tls/ssl/starttls yang dulu
            // dinyatakan sah melempar UnsupportedSchemeException di
            // kiriman pertama.
            $schemeSmtp = $efektifSmtp['scheme'] ?? null;
            if ($schemeSmtp !== null && $schemeSmtp !== ''
                && ! in_array($schemeSmtp, ['smtp', 'smtps'], true)) {
                $labelSchemeSmtp = is_scalar($schemeSmtp) && ! is_bool($schemeSmtp)
                    ? trim((string) $schemeSmtp)
                    : gettype($schemeSmtp);
                $catat("Mailer '{$namaMailerSmtp}' bertransport smtp tapi scheme-nya tidak sah (mail.mailers.{$namaMailerSmtp}.scheme = '{$labelSchemeSmtp}' pada nilai efektif sesudah url/query dibaca)".$contohEnv('MAIL_SCHEME').' — nilai yang dikenal Symfony hanya kosong, smtp, atau smtps; tls/ssl/starttls melempar saat kiriman kode/tautan pertama. '
                    ."Perbaiki mail.mailers.{$namaMailerSmtp}.scheme".$contohEnv('MAIL_SCHEME').' (kosong untuk STARTTLS port 587, smtps untuk implicit TLS port 465), lalu jalankan deploy:check ulang.');
            }

            // Hunt 32 A-r04: field encryption tidak dibaca
            // createSmtpTransport sama sekali — memvalidasinya
            // sebagai penentu enkripsi memberi rasa aman palsu.
            // Terisi = peringatan jujur (bukan kegagalan: runtime
            // mengabaikannya), enkripsi ditentukan scheme/port.
            $enkripsiSmtp = $efektifSmtp['encryption'] ?? null;
            if ($enkripsiSmtp !== null
                && (! is_scalar($enkripsiSmtp) || trim((string) $enkripsiSmtp) !== '')) {
                $warnings[] = "Mailer '{$namaMailerSmtp}' mengisi mail.mailers.{$namaMailerSmtp}.encryption".$contohEnv('MAIL_ENCRYPTION').' — field itu DIABAIKAN Laravel/Symfony sekarang dan tidak menentukan enkripsi SMTP. Enkripsi ditentukan scheme/port efektif (kosong/smtp + 587 = STARTTLS, smtps + 465 = implicit TLS); hapus encryption supaya tidak memberi rasa aman palsu.';
            }
        }

        // Hunt 30 A-r07: transport API tanpa kredensialnya (ses/
        // postmark/resend, termasuk anak roundrobin bawaan) dulu
        // hijau lalu gagal di kiriman pertama.
        foreach (MailerAman::mailerDaun($mailer) as $namaMailerDaun => $transportDaun) {
            $definisiDaun = (array) config("mail.mailers.{$namaMailerDaun}", []);
            $kosong = static fn ($nilai): bool => ! is_scalar($nilai) || trim((string) $nilai) === '';
            // Hunt 31 A-r04/B-r06: mailgun + cloudflare ikut diperiksa
            // mengikuti sumber yang BENAR-BENAR dibaca MailManager:
            // mailgun memakai definisi mailer bila 'secret' ada di
            // sana, selain itu services.mailgun (secret+domain);
            // cloudflare account_id/token dari definisi mailer atau
            // services.cloudflare (token, atau key lama). Catatan:
            // config/services.php proyek ini BELUM punya entri
            // mailgun/cloudflare — tanpa entri itu (membaca
            // MAILGUN_SECRET/MAILGUN_DOMAIN resp.
            // CLOUDFLARE_ACCOUNT_ID/CLOUDFLARE_TOKEN dari env) atau
            // kredensial pada definisi mailer, cek ini gagal dengan
            // benar, bukan hijau palsu.
            $kredensialHilang = match ($transportDaun) {
                'ses', 'ses-v2' => ($kosong(config('services.ses.key'))
                    || $kosong(config('services.ses.secret')))
                    ? 'AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY' : null,
                'postmark' => $kosong(config('services.postmark.key'))
                    ? 'POSTMARK_API_KEY' : null,
                'resend' => $kosong(config('services.resend.key'))
                    ? 'RESEND_API_KEY' : null,
                'mailgun' => (function () use ($definisiDaun, $namaMailerDaun, $kosong): ?string {
                    $sumber = isset($definisiDaun['secret'])
                        ? $definisiDaun
                        : (array) config('services.mailgun', []);
                    if ($kosong($sumber['secret'] ?? null) || $kosong($sumber['domain'] ?? null)) {
                        return isset($definisiDaun['secret'])
                            ? "mail.mailers.{$namaMailerDaun}.secret/mail.mailers.{$namaMailerDaun}.domain"
                            : 'services.mailgun.secret/services.mailgun.domain (config/services.php belum punya entri mailgun — tambahkan entri itu membaca MAILGUN_SECRET/MAILGUN_DOMAIN, atau isi secret+domain pada definisi mailer)';
                    }

                    return null;
                })(),
                'cloudflare' => ($kosong($definisiDaun['account_id'] ?? config('services.cloudflare.account_id'))
                    || $kosong($definisiDaun['token'] ?? $definisiDaun['key']
                        ?? config('services.cloudflare.token') ?? config('services.cloudflare.key')))
                    ? "services.cloudflare.account_id/services.cloudflare.token atau mail.mailers.{$namaMailerDaun}.account_id/mail.mailers.{$namaMailerDaun}.token (config/services.php belum punya entri cloudflare — tambahkan entri itu membaca CLOUDFLARE_ACCOUNT_ID/CLOUDFLARE_TOKEN, atau isi account_id+token pada definisi mailer)"
                    : null,
                default => null,
            };
            if ($kredensialHilang !== null) {
                $catat("Mailer '{$namaMailerDaun}' bertransport {$transportDaun} tapi kredensialnya kosong ({$kredensialHilang}) — kiriman kode/tautan pertama akan gagal di runtime. "
                    .'Isi kredensial itu, atau setel MAIL_MAILER=smtp dengan MAIL_USERNAME/MAIL_PASSWORD Gmail pengirim, lalu jalankan deploy:check ulang.');
            }
        }

        // WA_GATEWAY_URL harus https bila OTP_DRIVER=wa-gateway.
        // WaGatewayOtpSender::send() gagal TERTUTUP (return false) bila URL bukan
        // https — OTP tidak terkirim tapi auth tetap jalan.
        if ((string) config('otp.driver', 'email') === 'wa-gateway') {
            $urlGateway = trim((string) config('otp.wa_gateway.url', ''));
            $skemaGateway = strtolower((string) parse_url($urlGateway, PHP_URL_SCHEME));

            if ($urlGateway === '' || $skemaGateway !== 'https') {
                $catat("OTP_DRIVER=wa-gateway tapi WA_GATEWAY_URL bukan https (saat ini: '{$urlGateway}') — token gateway tidak boleh dikirim lewat HTTP polos dan OTP tidak akan terkirim (send() gagal tertutup). Setel WA_GATEWAY_URL=https://... di .env produksi, atau kembalikan OTP_DRIVER=email bila gateway WA tidak dipakai, lalu jalankan deploy:check ulang.");
            }
        }

        // APP_KEY terisi. Tanpa APP_KEY: enkripsi nama/WA pelapor, hash pencari WA,
        // dan HMAC IP/token semuanya tidak jalan (atau memakai kunci kosong yang
        // sama di semua instalasi).
        if (trim((string) config('app.key', '')) === '') {
            $catat('APP_KEY kosong — enkripsi data pelapor + hash WA + HMAC tidak bisa jalan. '
                .'Jalankan `php artisan key:generate` di server produksi (JANGAN menyalin APP_KEY dari instalasi lain — tiap instalasi wajib punya kunci sendiri), lalu jalankan deploy:check ulang.');
        }

        // Format APP_KEY: 'base64:' + decode 32 byte. Cek di atas hanya memastikan
        // kunci non-kosong — kunci seperti 'secret' atau 'base64:xxx' pendek LOLOS.
        $kunciApp = trim((string) config('app.key', ''));

        if ($kunciApp !== '') {
            $terdekode = str_starts_with($kunciApp, 'base64:')
                ? base64_decode(substr($kunciApp, 7), true)
                : false;

            if ($terdekode === false || strlen($terdekode) !== 32) {
                $catat('APP_KEY tidak valid — harus diawali \'base64:\' dan men-decode ke 32 byte (kunci AES-256). Kunci sekarang tidak memenuhi format itu, jadi enkripsi akan melempar saat pertama dipakai. Jalankan `php artisan key:generate` di server produksi (JANGAN menyalin APP_KEY dari instalasi lain), lalu jalankan deploy:check ulang.');
            }
        }

        // Fingerprint APP_KEY: kunci diganti diam-diam membuat hash WA basi dan
        // semua ciphertext gagal didekripsi. Baseline sha256 kunci dibandingkan di
        // periksaFingerprintAppKey().
        $this->periksaFingerprintAppKey((string) config('app.key', ''), $catat);

        // Symlink public/storage ada. Symlink di-gitignore, jadi ZIP deploy tidak
        // membawanya; instalasi baru wajib `php artisan storage:link` (README).
        if (! is_dir(public_path('storage')) || ! is_readable(public_path('storage'))) {
            $catat('public/storage TIDAK BISA DIBACA sebagai direktori — foto laporan + cerita akan 404 di instalasi ini. '
                .'Jalankan `php artisan storage:link` dari folder laravel/ (di Windows butuh Developer Mode / hak admin — bila gagal, aktifkan dulu, lalu jalankan ulang), lalu jalankan deploy:check ulang. '
                .'Bila storage/ sudah berupa direktori nyata (bukan symlink), periksa izin bacanya.');
        }

        // Storage bisa-ditulis, file SQLite ada + bisa-ditulis, tidak ada migrasi
        // pending — instalasi ZIP baru sering gagal di tiga hal ini.
        if (! is_writable(storage_path('app/public'))) {
            $catat('storage/app/public TIDAK BISA DITULIS — semua upload foto laporan + cerita akan gagal. Perbaiki izin tulis direktori itu, lalu jalankan deploy:check ulang.');
        }

        // File SQLite: ':memory:' (tes) dilewati — bukan file.
        if ((string) config('database.default', '') === 'sqlite') {
            $fileDb = (string) config('database.connections.sqlite.database', '');

            if ($fileDb !== '' && $fileDb !== ':memory:' && (! is_file($fileDb) || ! is_writable($fileDb))) {
                $catat("File database SQLite '{$fileDb}' tidak ada atau tidak bisa ditulis — aplikasi akan 500 di query pertama. Buat file itu (atau perbaiki izinnya) lalu jalankan migrasi, lalu jalankan deploy:check ulang.");
            }
        }

        $this->periksaMigrasiPending($catat);

        // GEMINI_API_KEY kosong di produksi = Mode Aturan. Tanpa kunci, Agen AI
        // tetap jalan Mode Aturan.
        if ($isProduction && trim((string) config('services.gemini.key', '')) === '') {
            $warnings[] = 'GEMINI_API_KEY kosong saat APP_ENV=production — Agen AI jalan Mode Aturan (aturan kata kunci, tanpa Gemini). Bila klasifikasi Gemini diinginkan, isi GEMINI_API_KEY di .env produksi (kunci yang sama dengan Nia AI bisa dipakai ulang); bila sengaja Mode Aturan, abaikan peringatan ini.';
        }

        // Data demo ikut ter-deploy? demo:clear manual dan tidak ada di runbook
        // deploy — bila lupa dijalankan, 8 laporan contoh tampil di produksi.
        if ($isProduction) {
            $this->periksaDataDemo($warnings);
        }

        // Log mengandung data pelapor? deploy:check tidak bisa membersihkan log,
        // tapi memberi peringatan supaya kebocoran ketahuan sebelum deploy.
        $this->periksaLogDataPelapor($warnings);

        // Bukti prune audit-log berjalan: tanpa schedule:run tiap menit, retensi 90
        // hari tidak pernah terjadi. Peringatan saja, tidak menggagalkan.
        $this->periksaPruneAuditLog($warnings);

        // Label peringatan mengikuti env: peringatan yang hanya muncul di
        // produksi (GEMINI_API_KEY, data demo, prune, log) tidak boleh
        // berlabel "(bukan produksi)" di server produksi (Hunt 27 C-r10).
        $labelPeringatan = $isProduction
            ? 'PERINGATAN deploy:check (tidak menggagalkan): '
            : 'PERINGATAN deploy:check (bukan produksi, tidak menggagalkan): ';

        foreach ($warnings as $warning) {
            $this->warn($labelPeringatan.$warning);
        }

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error('deploy:check GAGAL: '.$failure);
            }

            $this->error('deploy:check GAGAL: '.count($failures).' pemeriksaan produksi tidak lolos. Perbaiki .env / bootstrap/app.php sesuai pesan di atas, lalu jalankan deploy:check ulang.');

            return self::FAILURE;
        }

        $this->info("deploy:check lolos (APP_ENV={$env}, APP_DEBUG=".($debug ? 'true' : 'false').').');

        return self::SUCCESS;
    }

    /** Ekstensi PHP wajib => kegunaannya. Ekstensi PDO dipilih dari driver
     * koneksi database AKTIF (database.default → connections.*.driver),
     * bukan selalu pdo_sqlite: produksi MySQL menuntut pdo_mysql saja
     * (Hunt 27 C-r10). Driver cache/sesi/queue aktif redis/memcached
     * menuntut ekstensinya; koneksi PDO cache/sesi/queue hanya dituntut
     * bila driver aktifnya database (Hunt 29 A-r08/B-r11). Driver tak
     * dikenal tidak menuntut ekstensi tebakan. */
    private function ekstensiWajib(): array
    {
        $ekstensi = [
            'gd' => 'gd: pemrosesan foto laporan',
            'exif' => 'exif: orientasi foto',
            'mbstring' => 'mbstring: framework',
            'openssl' => 'openssl: framework + enkripsi',
            'fileinfo' => 'fileinfo: validasi mime foto unggahan',
        ];

        // Hunt 29 A-r08/B-r11: driver AKTIF cache/sesi/queue menentukan
        // ekstensi + koneksi PDO yang dituntut — store/koneksi yang
        // tidak aktif tidak menuntut apa pun.
        $driverCache = $this->driverCacheAktif();
        $driverSesi = [strtolower(trim((string) config('session.driver', '')))];
        $driverQueue = $this->driverQueueAktif();

        foreach (array_merge($driverCache, $driverSesi, $driverQueue) as $driver) {
            if ($driver === 'redis'
                && strtolower(trim((string) config('database.redis.client', 'phpredis'))) !== 'predis') {
                // Klien predis murni PHP tidak butuh ekstensi redis;
                // phpredis (bawaan) butuh.
                $ekstensi['redis'] = 'redis: cache/sesi/queue berdriver redis (klien phpredis)';
            }
            if ($driver === 'memcached') {
                $ekstensi['memcached'] = 'memcached: cache/sesi/queue berdriver memcached';
            }
        }

        $pdoPerDriver = [
            'sqlite' => 'pdo_sqlite',
            'mysql' => 'pdo_mysql',
            'mariadb' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            'sqlsrv' => 'pdo_sqlsrv',
        ];

        // Koneksi default selalu; koneksi cache/sesi/queue HANYA bila
        // driver aktifnya database (Hunt 28 B-r16 disaring Hunt 29
        // B-r11: DB_CACHE_CONNECTION mysql padahal cache file tidak
        // menuntut pdo_mysql).
        $namaKoneksi = [(string) config('database.default', '')];

        if (in_array('database', $driverCache, true)) {
            foreach ($this->definisiCacheAktif() as $definisi) {
                if (strtolower(trim((string) ($definisi['driver'] ?? ''))) === 'database') {
                    $namaKoneksi[] = (string) ($definisi['connection'] ?? '');
                    $namaKoneksi[] = (string) ($definisi['lock_connection'] ?? '');
                }
            }
        }

        if (in_array('database', $driverSesi, true)) {
            $namaKoneksi[] = (string) (config('session.connection') ?? '');
        }

        if (in_array('database', $driverQueue, true)) {
            foreach ($this->definisiQueueAktif() as $definisi) {
                if (strtolower(trim((string) ($definisi['driver'] ?? ''))) === 'database') {
                    $namaKoneksi[] = (string) ($definisi['connection'] ?? '');
                }
            }
        }

        foreach (array_filter(array_unique($namaKoneksi)) as $koneksi) {
            $driver = strtolower((string) config("database.connections.{$koneksi}.driver", $koneksi));
            if (isset($pdoPerDriver[$driver])) {
                $ekstensi[$pdoPerDriver[$driver]] = $pdoPerDriver[$driver].": database (koneksi '{$koneksi}', driver '{$driver}')";
            }
        }

        return $ekstensi;
    }

    /** Definisi store cache aktif (cache.default), menelusuri store
     * failover ke store anaknya. Store tak terdefinisi: namanya
     * sendiri dianggap driver dugaan. */
    private function definisiCacheAktif(): array
    {
        $hasil = [];
        $terlihat = [];
        $antre = [trim((string) config('cache.default', ''))];

        while ($antre !== []) {
            $nama = array_shift($antre);
            if ($nama === '' || isset($terlihat[$nama])) {
                continue;
            }
            $terlihat[$nama] = true;

            $definisi = config("cache.stores.{$nama}");
            if (! is_array($definisi)) {
                $hasil[] = ['driver' => $nama];
                continue;
            }

            if (strtolower(trim((string) ($definisi['driver'] ?? ''))) === 'failover') {
                foreach ((array) ($definisi['stores'] ?? []) as $anak) {
                    $antre[] = trim((string) $anak);
                }
                continue;
            }

            $hasil[] = $definisi;
        }

        return $hasil;
    }

    /** @return array<int, string> */
    private function driverCacheAktif(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $d): string => strtolower(trim((string) ($d['driver'] ?? ''))),
            $this->definisiCacheAktif()
        )));
    }

    /** Definisi koneksi queue aktif (queue.default), menelusuri
     * koneksi failover ke koneksi anaknya. */
    private function definisiQueueAktif(): array
    {
        $hasil = [];
        $terlihat = [];
        $antre = [trim((string) config('queue.default', ''))];

        while ($antre !== []) {
            $nama = array_shift($antre);
            if ($nama === '' || isset($terlihat[$nama])) {
                continue;
            }
            $terlihat[$nama] = true;

            $definisi = config("queue.connections.{$nama}");
            if (! is_array($definisi)) {
                $hasil[] = ['driver' => $nama];
                continue;
            }

            if (strtolower(trim((string) ($definisi['driver'] ?? ''))) === 'failover') {
                foreach ((array) ($definisi['connections'] ?? []) as $anak) {
                    $antre[] = trim((string) $anak);
                }
                continue;
            }

            $hasil[] = $definisi;
        }

        return $hasil;
    }

    /** @return array<int, string> */
    private function driverQueueAktif(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $d): string => strtolower(trim((string) ($d['driver'] ?? ''))),
            $this->definisiQueueAktif()
        )));
    }

    /** Masalah rantai store cache aktif (Hunt 30 B-r11): store/anak
     * failover tak terdefinisi, failover tanpa anak, driver asing.
     * Driver dikenal = create*Driver CacheManager Laravel. */
    private function masalahRantaiCache(): array
    {
        return $this->masalahRantaiDriver(
            trim((string) config('cache.default', '')),
            'cache.stores',
            'stores',
            ['apc', 'array', 'database', 'dynamodb', 'file', 'storage', 'memcached', 'null', 'redis', 'octane'],
            'store cache'
        );
    }

    /** Masalah rantai koneksi queue aktif (Hunt 30 B-r11): koneksi/
     * anak failover tak terdefinisi, failover tanpa anak, driver
     * asing. Driver dikenal = connector QueueServiceProvider. */
    private function masalahRantaiQueue(): array
    {
        return $this->masalahRantaiDriver(
            trim((string) config('queue.default', '')),
            'queue.connections',
            'connections',
            ['sync', 'null', 'database', 'beanstalkd', 'sqs', 'redis', 'deferred', 'background'],
            'koneksi queue'
        );
    }

    /** Penelusuran rantai failover generik cache/queue: nama teratas
     * kosong/tak terdefinisi juga masalah (runtime melempar), anak
     * tak terdefinisi/kosong masalah, driver daun asing masalah. */
    private function masalahRantaiDriver(string $namaAwal, string $awalanConfig, string $kunciAnak, array $driverDikenal, string $label): array
    {
        $masalah = [];
        $adaDaun = false;
        // Hunt 32 A-r05/B32-r06: deteksi siklus PER JALUR (tumpukan
        // leluhur DFS), bukan bendera daun global — cabang
        // bersiklus di samping daun sehat (a→[b,c], b→[a],
        // c=database) tetap masalah karena resolusi runtime a
        // rekursif lewat b. Simpul selesai tanpa siklus ditandai
        // supaya DAG sehat yang berbagi anak tidak salah dibaca.
        $selesai = [];
        $telusuri = function (string $nama, array $leluhur) use (&$telusuri, &$masalah, &$adaDaun, &$selesai, $awalanConfig, $kunciAnak, $driverDikenal, $label): void {
            if ($nama === '') {
                $masalah[] = $leluhur === []
                    ? "nama {$label} kosong"
                    : "ada anak rantai {$label} yang namanya kosong";

                return;
            }
            if (in_array($nama, $leluhur, true)) {
                $masalah[] = "rantai {$label} bersiklus pada jalur ".implode(' → ', [...$leluhur, $nama]);

                return;
            }
            if (isset($selesai[$nama])) {
                return;
            }

            $definisi = config("{$awalanConfig}.{$nama}");
            if (! is_array($definisi)) {
                $masalah[] = "{$label} '{$nama}' tidak terdefinisi di config {$awalanConfig}";
                $selesai[$nama] = true;

                return;
            }

            $driver = strtolower(trim((string) ($definisi['driver'] ?? '')));
            if ($driver === 'failover') {
                $anak = array_map(
                    static fn ($a): string => is_scalar($a) ? trim((string) $a) : '',
                    (array) ($definisi[$kunciAnak] ?? [])
                );
                if (array_filter($anak, static fn (string $a): bool => $a !== '') === []) {
                    $masalah[] = "{$label} '{$nama}' berdriver failover tetapi tidak punya anak";
                    $selesai[$nama] = true;

                    return;
                }
                foreach ($anak as $namaAnak) {
                    $telusuri($namaAnak, [...$leluhur, $nama]);
                }
                $selesai[$nama] = true;

                return;
            }

            $adaDaun = true;
            if (! in_array($driver, $driverDikenal, true)) {
                $masalah[] = "{$label} '{$nama}' memakai driver '{$driver}' yang tidak dikenal/didukung";
            }
            $selesai[$nama] = true;
        };
        $telusuri($namaAwal, []);

        // Hunt 31 A-r02: siklus tanpa satu pun daun tetap disebut
        // dengan frasa lamanya.
        if (! $adaDaun && $namaAwal !== ''
            && array_filter($masalah, static fn (string $m): bool => str_contains($m, 'bersiklus')) !== []) {
            $masalah[] = "rantai {$label} '{$namaAwal}' bersiklus/tidak punya driver daun";
        }

        return array_values(array_unique($masalah));
    }

    /** Baca daftar trusted proxy dari bootstrap/app.php (static $alwaysTrustProxies
     * di middleware TrustProxies). */
    private function trustedProxiesTerkonfigurasi(): array|string|null
    {
        try {
            $property = new ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies');
            $property->setAccessible(true);

            return $property->getValue();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Apakah daftar trusted proxy mengandung wildcard '*' / '**'? */
    private function trustedProxiesMengandungWildcard(array|string $proxies): bool
    {
        $daftar = is_string($proxies)
            ? array_map(trim(...), explode(',', $proxies))
            : $proxies;

        return in_array('*', $daftar, true) || in_array('**', $daftar, true);
    }

    /** Apakah daftar trusted proxy masih memakai rentang privat PENUH? Satu entri
     * rentang penuh saja sudah cukup untuk peringatan. */
    private function trustedProxiesMemakaiRentangPrivat(array|string|null $proxies): bool
    {
        if ($proxies === null || $proxies === '' || $proxies === []) {
            return false;
        }

        $daftar = is_string($proxies)
            ? array_map(trim(...), explode(',', $proxies))
            : $proxies;

        return in_array('10.0.0.0/8', $daftar, true)
            || in_array('172.16.0.0/12', $daftar, true)
            || in_array('192.168.0.0/16', $daftar, true);
    }

    /** Bukti prune audit-log berjalan: bila tabel admin_audit_logs ada dan berisi
     * baris lebih tua dari 90 hari, `audit-log:prune` + `schedule:run` tidak pernah
     * jalan — tambah peringatan (tidak pernah menggagalkan). */
    private function periksaPruneAuditLog(array &$warnings): void
    {
        try {
            if (! Schema::hasTable('admin_audit_logs')) {
                return;
            }

            // Hunt 26 C-r06: aksi surat memang dikecualikan prune
            // (penanda cetak ulang awet) — baris surat tua bukan bukti
            // prune macet, jadi dikeluarkan dari query bukti ini.
            $adaYangTua = DB::table('admin_audit_logs')
                ->where('created_at', '<', now()->subDays(90))
                ->whereNotIn('aksi', ['buka_surat_pengantar', 'cetak_surat_pengantar'])
                ->exists();

            if ($adaYangTua) {
                $warnings[] = 'Ada entri admin_audit_logs lebih tua dari 90 hari (selain aksi surat yang memang dikecualikan prune) — prune audit-log (audit-log:prune, terjadwal harian) TIDAK berjalan, jadi retensi 90 hari tidak terjadi. Pastikan penjadwal berjalan tiap menit (`php artisan schedule:run` — Windows Task Scheduler, lihat README bagian "Penjadwal (cron)") lalu jalankan `php artisan audit-log:prune` sekali secara manual.';
            }
        } catch (\Throwable) {
            // Bukan urusan deploy:check bila DB belum siap.
        }
    }

    /** Migrasi tertunda (R-11): bila repositori migrasi ada (tabel migrations —
     * artinya `php artisan migrate` pernah jalan) tapi ada file migrasi yang belum
     * dijalankan. */
    private function periksaMigrasiPending(callable $catat): void
    {
        try {
            $migrator = app(Migrator::class);

            if (! $migrator->repositoryExists()) {
                return;
            }

            $sudahJalan = $migrator->getRepository()->getRan();
            $file = $migrator->getMigrationFiles(database_path('migrations'));
            $tertunda = array_values(array_diff(array_keys($file), $sudahJalan));

            if ($tertunda !== []) {
                $catat('Ada '.count($tertunda).' migrasi yang belum dijalankan ('.implode(', ', array_slice($tertunda, 0, 5)).(count($tertunda) > 5 ? ', …' : '').') — query pertama ke kolom/tabel baru akan 500. Jalankan `php artisan migrate`, lalu jalankan deploy:check ulang.');
            }
        } catch (\Throwable) {
            // Bukan urusan deploy:check bila migrator tidak bisa dibaca.
        }
    }

    /** Data demo di produksi (R-7 + Hunt 22 M8): laporan is_demo DAN akun
     * demo juri is_demo (masuk tanpa kode email) sama-sama diperingatkan —
     * akun demo yang tertinggal adalah bypass kode yang masih hidup
     * (tidak pernah menggagalkan). */
    private function periksaDataDemo(array &$warnings): void
    {
        try {
            if (Schema::hasTable('reports')
                && DB::table('reports')->where('is_demo', true)->exists()) {
                $warnings[] = 'Masih ada laporan demo (is_demo) di database produksi — jalankan `php artisan demo:clear` sebelum deploy bila situs ini sudah bukan preview, supaya laporan contoh tidak tampil di produksi.';
            }

            if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_demo')
                && DB::table('users')->where('is_demo', true)->exists()) {
                $warnings[] = 'Masih ada akun demo juri (users.is_demo) di database produksi — akun ini masuk TANPA kode verifikasi email. Jalankan `php artisan demo:clear` (ikut menghapus akun demo) sesudah penjurian/preview selesai supaya bypass kode tidak tertinggal di produksi.';
            }
        } catch (\Throwable) {
            // Bukan urusan deploy:check bila DB belum siap.
        }
    }

    /** Pengaman rotasi APP_KEY: baseline fingerprint (sha256 kunci, nilainya tidak
     * pernah dicatat) di settings. Beda dari kunci sekarang + sudah ada data
     * terproteksi = gagal; jangan tulis baseline bila tabelnya hilang. */
    private function periksaFingerprintAppKey(string $kunci, callable $catat): void
    {
        if (trim($kunci) === '') {
            return; // Sudah digagalkan pemeriksaan APP_KEY di atas.
        }

        try {
            // Tabel settings hilang padahal data terproteksi ada = fail-closed.
            // Setting::get/set akan melempar bila tabel tidak ada — tangkap di sini
            // dan bedakan dua kasus di bawah.
            if (! Schema::hasTable('settings')) {
                if ($this->adaDataTerproteksiAppKey()) {
                    $catat('Tabel settings TIDAK ADA padahal sudah ada data terproteksi APP_KEY (laporan/user) — fingerprint baseline tidak bisa ditulis/dibaca, jadi rotasi APP_KEY liar tidak akan ketahuan. Jalankan migrasi dulu (`php artisan migrate`), lalu jalankan deploy:check ulang.');
                }

                return;
            }

            $sidik = hash('sha256', $kunci);
            $tersimpan = Setting::get('app_key_fingerprint');

            if ($tersimpan === null) {
                Setting::set('app_key_fingerprint', $sidik);

                return;
            }

            if (hash_equals($tersimpan, $sidik)) {
                return;
            }

            // Kunci BERBEDA dari baseline.
            if (! $this->adaDataTerproteksiAppKey()) {
                // Belum ada data yang terproteksi kunci ini — kunci
                // boleh diganti, baseline diperbarui (bukan gagal).
                Setting::set('app_key_fingerprint', $sidik);
                $this->info('deploy:check: fingerprint APP_KEY diperbarui — kunci berubah sebelum ada data (laporan/user masih kosong), jadi aman.');

                return;
            }

            $catat('APP_KEY BERUBAH sesudah ada data (fingerprint di settings tidak cocok dengan kunci sekarang) — enkripsi nama/WA pelapor + hash WA + HMAC yang lama memakai kunci lama dan TIDAK BISA dibaca dengan kunci ini. JANGAN deploy begitu saja: ikuti RUNBOOK-ROTASI-APP-KEY.md (backup → maintenance mode → `php artisan app-key:rotate` dengan kunci lama masih terpasang → baru ganti APP_KEY di .env → verifikasi), lalu jalankan deploy:check ulang.');
        } catch (\Throwable $e) {
            // JANGAN telan diam-diam: baca/tulis baseline gagal = catat warning,
            // supaya rotasi liar tetap ketahuan di deploy berikutnya.
            Log::warning('deploy:check: fingerprint APP_KEY tidak bisa dibaca/ditulis — baseline mungkin tidak tersimpan.', [
                'jenis' => class_basename($e),
            ]);
            $this->warn('PERINGATAN deploy:check: fingerprint APP_KEY tidak bisa dibaca/ditulis — baseline mungkin tidak tersimpan (periksa koneksi DB / tabel settings), jadi rotasi APP_KEY liar mungkin tidak ketahuan di deploy berikutnya.');
        }
    }

    /** Apakah sudah ada data yang terproteksi APP_KEY: laporan
     * (reporter_name/reporter_wa terenkripsi + reporter_wa_hash) atau user
     * (whatsapp terenkripsi). */
    private function adaDataTerproteksiAppKey(): bool
    {
        try {
            $laporanAda = Schema::hasTable('reports')
                && DB::table('reports')
                    ->whereNotNull('reporter_name')
                    ->orWhereNotNull('reporter_wa')
                    ->exists();

            $userAda = Schema::hasTable('users')
                && DB::table('users')->whereNotNull('whatsapp')->exists();

            return $laporanAda || $userAda;
        } catch (\Throwable) {
            return true;
        }
    }

    /** Peringatan kebocoran data pelapor di log: pindai 1 MB terakhir
     * storage/logs/laravel.log untuk baris yang cocok reporter_wa / address_detail. */
    private function periksaLogDataPelapor(array &$warnings): void
    {
        $pathLog = storage_path('logs/laravel.log');

        if (! is_file($pathLog) || ! is_readable($pathLog)) {
            return;
        }

        try {
            $ukuran = filesize($pathLog);

            if ($ukuran === false || $ukuran <= 0) {
                return;
            }

            // Baca maksimal 1 MB terakhir (log produksi bisa besar).
            $baca = min($ukuran, 1024 * 1024);
            $handle = fopen($pathLog, 'rb');

            if ($handle === false) {
                return;
            }

            fseek($handle, $ukuran - $baca);
            $isi = stream_get_contents($handle);
            fclose($handle);

            if (! is_string($isi) || $isi === '') {
                return;
            }

            $cocok = preg_match_all('/reporter_wa|address_detail/i', $isi);

            if ($cocok > 0) {
                $warnings[] = "Log aplikasi mengandung {$cocok} kemunculan 'reporter_wa' / 'address_detail' (1 MB terakhir storage/logs/laravel.log) — kemungkinan jejak exception lama yang mencatat payload request. Periksa baris itu, pastikan tidak ada nomor WA / alamat detail pelapor yang bocor, lalu rotasi log (hapus / arsipkan laravel.log lama). Kode sekarang tidak lagi mencatat field itu.";
            }
        } catch (\Throwable) {
            // Bukan urusan deploy:check bila log tidak bisa dibaca.
        }
    }
}
