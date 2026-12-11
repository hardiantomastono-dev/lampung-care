<?php

/**
 * Skrip CLI pendamping test konkurensi ZIP #35 B1.
 *
 * Dipanggil oleh tests/Feature/Zip35B1SqliteRaceTest.php sebagai DUA
 * proses PHP terpisah yang berjalan PARALEL, masing-masing dengan
 * koneksi SQLite sendiri ke SATU file database yang sama — supaya
 * race condition antar-request benar-benar terjadi (di dalam satu
 * proses PHPUnit, RefreshDatabase membungkus test dalam transaksi
 * dan tidak ada konkurensi sungguhan).
 *
 * BUKAN perintah artisan: skrip ini hanya dipakai test, tidak
 * didaftarkan ke aplikasi dan tidak boleh dipakai di produksi.
 *
 * Pemakaian (env DB_DATABASE menunjuk file sqlite test):
 *   php concurrent_worker.php --mode=setup-support
 *       -> migrate:fresh + 1 laporan; cetak REPORT_ID=.. PUBLIC_ID=..
 *   php concurrent_worker.php --mode=run-support --public-id=.. --token=..
 *       -> POST /permasalahan/{public_id}/dukung lewat kernel HTTP;
 *          cetak RESULT=ok|per_laporan|global|other:<pesan>|unknown
 *   php concurrent_worker.php --mode=count-support --report-id=..
 *       -> cetak COUNT=<jumlah dukungan laporan itu>
 *   php concurrent_worker.php --mode=setup-report
 *       -> migrate:fresh + 4 laporan hari ini untuk satu nomor WA;
 *          cetak CATEGORY_ID=.. DISTRICT_ID=.. VILLAGE_ID=.. WA=..
 *   php concurrent_worker.php --mode=run-report --category-id=.. \
 *       --district-id=.. --village-id=.. --wa=..
 *       -> GET /lapor (ambil soal captcha) lalu POST /lapor lewat
 *          kernel HTTP; cetak RESULT=ok|limit|other:<status HTTP>
 *   php concurrent_worker.php --mode=count-report --wa=..
 *       -> cetak COUNT=<jumlah laporan hari ini untuk WA itu>
 *
 * Setiap proses memakai storage SEMENTARA sendiri (useStoragePath)
 * supaya foto yang diunggah worker tidak mengotori storage repo.
 * IP klien selalu 127.0.0.1 (REMOTE_ADDR) supaya batas per-IP
 * dihitung dari IP yang sama di kedua proses.
 */

use App\Mail\LoginVerificationCodeMail;
use App\Models\AdminAuditLog;
use App\Models\Category;
use App\Models\District;
use App\Models\PasswordResetOtp;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\ReportSupport;
use App\Models\Story;
use App\Models\User;
use App\Models\Village;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;

$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';

// Storage sementara per proses (foto upload worker ke sini).
// WAJIB buat subfolder framework (views/cache/sessions): tanpa itu
// Blade tidak bisa mengompilasi view dan semua halaman yang merender
// Blade gagal 500 "Please provide a valid cache path".
$storageSementara = sys_get_temp_dir().'/lc-b1-worker-'.getmypid();
foreach (['', '/framework', '/framework/views', '/framework/cache', '/framework/sessions', '/framework/testing', '/app', '/logs'] as $sub) {
    @mkdir($storageSementara.$sub, 0777, true);
}
$app->useStoragePath($storageSementara);

$app->make(ConsoleKernel::class)->bootstrap();

function arg(string $nama): ?string
{
    global $argv;

    foreach ($argv as $a) {
        if (str_starts_with($a, '--'.$nama.'=')) {
            return substr($a, strlen($nama) + 3);
        }
    }

    return null;
}

/** Baris lookup minimal + satu laporan (status baru_masuk). */
function buatLaporan(array $overrides = []): array
{
    static $lookup = null;

    if ($lookup === null) {
        $lookup = [
            'category' => Category::create(['name' => 'Jalan Rusak', 'slug' => 'jalan-rusak', 'sort_order' => 1]),
            'district' => District::create(['name' => 'Sukadana']),
        ];
        $lookup['village'] = Village::create(['district_id' => $lookup['district']->id, 'name' => 'Sukadana']);
    }

    $report = Report::create(array_merge([
        'title' => 'Jalan rusak parah di depan balai desa',
        'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
        'category_id' => $lookup['category']->id,
        'district_id' => $lookup['district']->id,
        'village_id' => $lookup['village']->id,
        'address_detail' => 'RT 03 RW 01, dekat balai desa',
        'reporter_name' => 'Budi Santoso',
        'reporter_wa' => '081234567890',
    ], $overrides));

    $report->forceFill([
        'tracking_code' => 'LC-'.Str::upper(Str::random(8)),
        'photo_path' => 'reports/contoh.jpg',
        'status' => Report::STATUS_BARU,
    ])->save();

    ReportStatusHistory::create([
        'report_id' => $report->id,
        'status' => Report::STATUS_BARU,
        'note' => 'Laporan diterima',
    ]);

    return [$report, $lookup];
}

/** Jawaban soal captcha "Berapa X + Y ?" (4 format soal, ZIP #34). */
function hitungJawabanCaptcha(string $soal): int
{
    $kata = ['dua' => 2, 'tiga' => 3, 'empat' => 4, 'lima' => 5, 'enam' => 6, 'tujuh' => 7, 'delapan' => 8, 'sembilan' => 9];
    $token = preg_split('/\s+/u', mb_strtolower($soal));
    $operand = fn (string $t): int => is_numeric($t) ? (int) $t : ($kata[$t] ?? -1);

    return match ($token[1]) {
        '+', 'tambah', 'ditambah' => $operand($token[0]) + $operand($token[2]),
        '−', '-', 'kurang', 'dikurangi' => $operand($token[0]) - $operand($token[2]),
        default => -1,
    };
}

/** Foto JPEG asli kecil (GD) untuk upload POST /lapor. */
function fotoJpegKecil(): UploadedFile
{
    $path = sys_get_temp_dir().'/lc-b1-foto-'.getmypid().'.jpg';
    $img = imagecreatetruecolor(8, 8);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
    imagejpeg($img, $path, 85);
    imagedestroy($img);

    return new UploadedFile($path, 'bukti.jpg', 'image/jpeg', null, true);
}

/**
 * H12-M12 — cookie jar worker admin: kumpulkan Set-Cookie dari tiap
 * respons supaya request berikutnya memakai sesi yang sama (login
 * meregenerasi id sesi; tanpa ini POST aksi kehilangan login).
 *
 * @param  array<string,string>  $jar
 */
function gabungCookie(array &$jar, $response): void
{
    foreach ($response->headers->getCookies() as $cookie) {
        $jar[$cookie->getName()] = $cookie->getValue();
    }
}

/**
 * ZIP #104 — login berkode sungguhan lewat HTTP untuk worker:
 * GET halaman masuk (captcha + _token), POST kata sandi, tangkap
 * kode dari Mail::fake proses ini, POST /masuk/kode. Akun dibuat
 * sendiri per proses (email unik pid) supaya dua worker paralel
 * tidak saling mengganti kode masuk (satu kode aktif per email).
 *
 * @param  array<string,string>  $jar
 */
function loginBerkodeWorker(HttpKernel $http, array &$jar, array $server, string $urlMasuk, string $email, string $password): bool
{
    $get = Request::create($urlMasuk, 'GET', [], $jar, [], $server);
    $respGet = $http->handle($get);
    $html = (string) $respGet->getContent();
    $http->terminate($get, $respGet);
    gabungCookie($jar, $respGet);

    // Soal captcha kini gambar; worker membaca soal dari sesi request.
    $kunci = str_contains($urlMasuk, '/admin/login') ? 'admin-masuk' : 'masuk';
    $soal = $get->session()->get('captcha_soal:'.$kunci);
    if (! is_string($soal)) {
        return false;
    }
    $m = [null, $soal];

    $token = '';
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $t)) {
        $token = $t[1];
    }

    Mail::fake();
    $post = Request::create($urlMasuk, 'POST', [
        'email' => $email,
        'password' => $password,
        'captcha' => (string) hitungJawabanCaptcha(trim($m[1])),
        '_token' => $token,
    ], $jar, [], $server);
    $respPost = $http->handle($post);
    $lokasi = (string) $respPost->headers->get('Location', '');
    $http->terminate($post, $respPost);
    gabungCookie($jar, $respPost);

    if (! str_contains($lokasi, '/masuk/kode')) {
        // ZIP #106: admin masuk tanpa kode — redirect langsung ke
        // Dashboard berarti login berhasil; kembali ke halaman
        // masuk berarti gagal.
        return $lokasi !== ''
            && ! str_contains($lokasi, '/masuk')
            && ! str_contains($lokasi, '/admin/login');
    }

    $terkirim = Mail::sent(LoginVerificationCodeMail::class)->last();
    if ($terkirim === null) {
        return false;
    }

    $getKode = Request::create('/masuk/kode', 'GET', [], $jar, [], $server);
    $respKode = $http->handle($getKode);
    $htmlKode = (string) $respKode->getContent();
    $http->terminate($getKode, $respKode);
    gabungCookie($jar, $respKode);

    $tokenKode = '';
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $htmlKode, $t)) {
        $tokenKode = $t[1];
    }

    $postKode = Request::create('/masuk/kode', 'POST', [
        'kode' => $terkirim->kode,
        '_token' => $tokenKode,
    ], $jar, [], $server);
    $respAkhir = $http->handle($postKode);
    $lokasiAkhir = (string) $respAkhir->headers->get('Location', '');
    $http->terminate($postKode, $respAkhir);
    gabungCookie($jar, $respAkhir);

    return ! str_contains($lokasiAkhir, '/masuk');
}

/** Login admin worker (akun admin sendiri per proses). */
function loginAdminWorker(HttpKernel $http, array &$jar, array $server): bool
{
    $admin = new User([
        'name' => 'Admin Worker',
        'email' => 'admin-worker-'.getmypid().'@lampungcare.local',
        'password' => Hash::make('AdminKuat123!'),
    ]);
    $admin->role = 'admin';
    $admin->peran = 'admin';
    $admin->is_super_admin = true;
    $admin->email_verified_at = now();
    $admin->save();

    return loginBerkodeWorker($http, $jar, $server, '/admin/login', $admin->email, 'AdminKuat123!');
}

/** Login warga worker (akun warga sendiri per proses). */
function loginWargaWorker(HttpKernel $http, array &$jar, array $server): bool
{
    $warga = User::factory()->create([
        'email' => 'warga-worker-'.getmypid().'@contoh.id',
        'password' => Hash::make('WargaKuat123!'),
    ]);

    return loginBerkodeWorker($http, $jar, $server, '/masuk', $warga->email, 'WargaKuat123!');
}

/**
 * H12-M12 — jalankan satu aksi admin lewat HTTP sesudah login:
 * ambil _token segar dari satu halaman admin, lalu POST aksi dan
 * kembalikan flash success/error-nya + status HTTP (status dipakai
 * diagnosis bila hasil 'unknown': 500/419/429 tanpa flash).
 *
 * @param  array<string,string>  $jar
 * @return array{0: string|null, 1: string|null, 2: int} [success, error, status]
 */
function aksiAdminWorker(HttpKernel $http, array &$jar, array $server, string $halamanToken, string $url, array $data = []): array
{
    $get = Request::create($halamanToken, 'GET', [], $jar, [], $server);
    $respGet = $http->handle($get);
    $html = (string) $respGet->getContent();
    $http->terminate($get, $respGet);
    gabungCookie($jar, $respGet);

    $token = '';
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $t)) {
        $token = $t[1];
    }

    $post = Request::create($url, 'POST', array_merge($data, ['_token' => $token]), $jar, [], $server);
    $respPost = $http->handle($post);
    $sukses = $post->session()->get('success');
    $galat = $post->session()->get('error');
    $status = $respPost->getStatusCode();
    $http->terminate($post, $respPost);

    return [is_string($sukses) ? $sukses : null, is_string($galat) ? $galat : null, $status];
}

try {
    $mode = arg('mode') ?? '';

    if ($mode === 'setup-support') {
        Artisan::call('migrate:fresh', ['--force' => true]);
        [$report] = buatLaporan();
        // R11-17: dukungan diblokir sampai laporan disetujui — laporan
        // untuk uji dukung harus berstatus disetujui.
        $report->forceFill(['status' => Report::STATUS_TERUSKAN])->save();
        // Hunt 22 M10: satu akun bersama untuk lomba dukungan paralel.
        User::factory()->create([
            'email' => 'warga-bersama@contoh.id',
            'password' => Hash::make('WargaKuat123!'),
        ]);
        echo 'REPORT_ID='.$report->id.PHP_EOL;
        echo 'PUBLIC_ID='.$report->public_id.PHP_EOL;
    } elseif ($mode === 'run-support') {
        $http = $app->make(HttpKernel::class);
        $jar = [];
        $emailBersama = arg('email');
        if ($emailBersama !== null && $emailBersama !== '') {
            // Hunt 22 M10: dua proses memakai akun yang sama. Login berkode
            // satu email tidak bisa paralel (satu kode aktif per email),
            // jadi login diserialisasi kunci berkas, lalu kedua proses
            // menunggu di penghalang supaya POST dukung tetap berlomba.
            $dirDb = dirname((string) env('DB_DATABASE'));
            $kunci = fopen($dirDb.'/support-login.lock', 'c');
            flock($kunci, LOCK_EX);
            $masuk = loginBerkodeWorker($http, $jar, ['REMOTE_ADDR' => '127.0.0.1'], '/masuk', $emailBersama, 'WargaKuat123!');
            flock($kunci, LOCK_UN);
            fclose($kunci);
            if ($masuk) {
                touch($dirDb.'/support-ready-'.getmypid());
                $tenggat = microtime(true) + 15;
                while (microtime(true) < $tenggat
                    && count(glob($dirDb.'/support-ready-*') ?: []) < 2) {
                    usleep(50000);
                }
            }
        } else {
            $masuk = loginWargaWorker($http, $jar, ['REMOTE_ADDR' => '127.0.0.1']);
        }
        if (! $masuk) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }
        $jar['lc_support'] = arg('token');
        $request = Request::create(
            '/permasalahan/'.arg('public-id').'/dukung', 'POST', [],
            $jar,
            [], ['REMOTE_ADDR' => '127.0.0.1']
        );
        $response = $http->handle($request);
        $error = $request->session()->get('support_error');
        $sukses = $request->session()->get('support_success');
        $http->terminate($request, $response);

        if (is_string($sukses) && $sukses !== '') {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif ($error === 'Anda sudah mendukung laporan ini dalam 24 jam terakhir.'
            || $error === 'Anda sudah mendukung laporan ini sebelumnya.') {
            echo 'RESULT=per_laporan'.PHP_EOL;
        } elseif (is_string($error) && str_starts_with($error, 'Batas dukungan ')) {
            echo 'RESULT=global'.PHP_EOL;
        } elseif (is_string($error) && $error !== '') {
            echo 'RESULT=other:'.$error.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.$response->getStatusCode().PHP_EOL;
        }
    } elseif ($mode === 'count-support') {
        echo 'COUNT='.ReportSupport::where('report_id', (int) arg('report-id'))->count().PHP_EOL;
    } elseif ($mode === 'setup-report') {
        Artisan::call('migrate:fresh', ['--force' => true]);
        // 4 laporan hari ini untuk satu WA — batasnya 5, jadi dari
        // dua worker yang berlomba hanya SATU yang boleh lolos.
        for ($i = 0; $i < 4; $i++) {
            buatLaporan(['title' => "Laporan awal ke-{$i} jalan rusak"]);
        }
        $lookup = [Category::first(), District::first()];
        $village = Village::first();
        echo 'CATEGORY_ID='.$lookup[0]->id.PHP_EOL;
        echo 'DISTRICT_ID='.$lookup[1]->id.PHP_EOL;
        echo 'VILLAGE_ID='.$village->id.PHP_EOL;
        echo 'WA=081234567890'.PHP_EOL;
    } elseif ($mode === 'run-report') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        if (! loginWargaWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        // GET /lapor dulu: soal captcha dibuat di session proses ini.
        $get = Request::create('/lapor', 'GET', [], $jar, [], $server);
        $respGet = $http->handle($get);
        $html = (string) $respGet->getContent();
        $http->terminate($get, $respGet);

        $soal = $get->session()->get('captcha_soal:lapor');
        if (! is_string($soal)) {
            echo 'RESULT=other:soal-captcha-tidak-ditemukan'.PHP_EOL;
            exit(0);
        }
        $m = [null, $soal];

        $jawaban = hitungJawabanCaptcha(trim($m[1]));

        // Cookie sesi dari GET supaya POST memakai session yang sama
        // (tempat soal captcha tersimpan; driver array seproses).
        $cookies = $jar;
        foreach ($respGet->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        $post = Request::create('/lapor', 'POST', [
            'title' => 'Jalan rusak parah di depan balai desa',
            'description' => 'Jalan di depan balai desa rusak parah dan membahayakan warga yang melintas setiap hari.',
            'category_id' => (int) arg('category-id'),
            'district_id' => (int) arg('district-id'),
            'village_id' => (int) arg('village-id'),
            'address_detail' => 'RT 03 RW 01, dekat balai desa',
            'reporter_name' => 'Budi Santoso',
            'reporter_wa' => arg('wa'),
            'captcha' => (string) $jawaban,
        ], $cookies, ['photo' => fotoJpegKecil()], $server);
        $respPost = $http->handle($post);
        $status = $respPost->getStatusCode();
        $lokasi = (string) $respPost->headers->get('Location', '');
        $http->terminate($post, $respPost);

        // Sukses = redirect sesudah lapor. Sejak ZIP #95 tujuannya
        // halaman sukses terpisah /lapor/berhasil (sebelumnya /lapor,
        // dulu lagi /lacak/{kode}); H20-r12 redirect itu membawa
        // ?k=<ref>, jadi cocokkan mengandung, bukan berakhiran.
        if ($status === 302 && (str_contains($lokasi, '/lacak/') || str_ends_with($lokasi, '/lapor') || str_contains($lokasi, '/lapor/berhasil'))) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif ($status === 429) {
            echo 'RESULT=limit'.PHP_EOL;
        } else {
            echo 'RESULT=other:'.$status.PHP_EOL;
        }
    } elseif ($mode === 'count-report') {
        // Hitung lewat reporter_wa_hash (temuan keamanan 2026-12-07):
        // kolom reporter_wa kini terenkripsi, pluck + normalisasi per
        // baris tidak lagi mungkin (nilai mentahnya ciphertext acak).
        $jumlah = Report::where('reporter_wa_hash', Report::hashWa(arg('wa') ?? ''))
            ->whereDate('created_at', today())
            ->count();
        echo 'COUNT='.$jumlah.PHP_EOL;
    } elseif ($mode === 'setup-otp') {
        // H15-M3: migrate:fresh + 1 warga + 1 OTP aktif yang
        // diketahui worker (hash dari '123456', berlaku 10 menit).
        // OTP polos TIDAK PERNAH dicetak ke log/db selain di sini
        // (file tes, OTP sekali-pakai untuk DB sementara ini saja).
        Artisan::call('migrate:fresh', ['--force' => true]);

        $user = User::factory()->create([
            'email' => 'warga@example.com',
            'password' => 'LamaKuat123!x',
        ]);
        $user->whatsapp = '081234567890';
        $user->save();

        PasswordResetOtp::create([
            'email' => 'warga@example.com',
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'used_at' => null,
        ]);

        echo 'EMAIL=warga@example.com'.PHP_EOL;
        echo 'OTP=123456'.PHP_EOL;
    } elseif ($mode === 'run-reset') {
        // H15-M3: POST /lupa-kata-sandi (langkah 2) dengan OTP yang
        // sama seperti worker paralel lainnya. Sesi di-priming
        // langsung di store array driver proses ini (email reset +
        // _token) — meniru warga yang sudah melewati langkah 1
        // (minta-kode) tanpa membuat OTP baru.
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];

        $store = $app->make('session')->driver();
        $store->setId(Str::random(40));
        $store->start();
        $token = Str::random(40);
        $store->put('_token', $token);
        $store->put('password_reset_email', arg('email'));
        $store->save();

        $cookies = [config('session.cookie') => Crypt::encrypt($store->getId(), false)];

        $post = Request::create('/lupa-kata-sandi', 'POST', [
            'otp' => arg('otp'),
            'password' => arg('password'),
            'password_confirmation' => arg('password'),
            '_token' => $token,
        ], $cookies, [], $server);
        $respPost = $http->handle($post);
        $status = $respPost->getStatusCode();
        $lokasi = (string) $respPost->headers->get('Location', '');
        $statusPesan = $post->session()->get('status');
        $http->terminate($post, $respPost);

        // back() tanpa Referer mengarah ke '/' — jadi penolakan
        // dikenali dari error validasi OTP di sesi, bukan dari
        // tujuan redirect. Dibaca SESUDAH terminate; sesudah save(),
        // Store::prepareErrorBagForSerialization() sudah mengubah
        // ViewErrorBag menjadi larik ['default' => MessageBag] —
        // tangani kedua bentuknya.
        $galat = $post->session()->get('errors');
        $galatOtp = [];

        if ($galat instanceof ViewErrorBag) {
            $galatOtp = $galat->get('otp');
        } elseif (is_array($galat)
            && isset($galat['default']['messages']['otp'])
        ) {
            // Bentuk sesudah save(): ['default' => ['format' => ...,
            // 'messages' => ['otp' => [...]]]] (bukan MessageBag).
            $galatOtp = (array) $galat['default']['messages']['otp'];
        }

        if ($status === 302 && str_contains($lokasi, '/masuk') && is_string($statusPesan) && str_contains($statusPesan, 'berhasil direset')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif ($galatOtp !== []) {
            echo 'RESULT=terpakai'.PHP_EOL;
        } else {
            echo 'RESULT=other:'.$status.':'.($lokasi ?: '-').PHP_EOL;
        }
    } elseif ($mode === 'count-reset') {
        // 1 bila OTP sudah terpakai (used_at terisi), 0 bila belum.
        $dipakai = PasswordResetOtp::where('email', arg('email'))->whereNotNull('used_at')->count();
        echo 'COUNT='.$dipakai.PHP_EOL;
    } elseif ($mode === 'setup-admin') {
        // H12-M12: migrate:fresh + admin + 4 laporan (baru_masuk,
        // diteruskan, selesai, selesai-tersembunyi) + 1 cerita draf.
        Artisan::call('migrate:fresh', ['--force' => true]);

        $admin = new User([
            'name' => 'Admin Tes',
            'email' => 'admin@lampungcare.local',
            'password' => Hash::make('AdminKuat123!'),
        ]);
        $admin->role = 'admin';
        $admin->peran = 'admin'; // H20-r01 fail-closed: peran wajib eksplisit
        $admin->is_super_admin = true;
        $admin->save();

        [$baru] = buatLaporan(['title' => 'Laporan baru untuk race setujui']);
        $baru->forceFill(['status' => Report::STATUS_BARU])->save();

        [$teruskan] = buatLaporan(['title' => 'Laporan diteruskan untuk race selesai']);
        $teruskan->forceFill(['status' => Report::STATUS_TERUSKAN])->save();

        [$selesai] = buatLaporan(['title' => 'Laporan selesai untuk race sembunyi']);
        $selesai->forceFill(['status' => Report::STATUS_SELESAI])->save();

        [$tersembunyi] = buatLaporan(['title' => 'Laporan tersembunyi untuk race tampil']);
        $tersembunyi->forceFill(['status' => Report::STATUS_SELESAI, 'is_hidden' => true])->save();

        $story = Story::create([
            'title' => 'Cerita draf untuk race terbit',
            'body' => 'Isi cerita masyarakat yang cukup panjang untuk lolos validasi minimal lima puluh karakter.',
            'author_name' => 'Warga Tes',
            'published_at' => null,
        ]);

        echo 'REPORT_BARU_ID='.$baru->id.PHP_EOL;
        echo 'REPORT_TERUSKAN_ID='.$teruskan->id.PHP_EOL;
        echo 'REPORT_SELESAI_ID='.$selesai->id.PHP_EOL;
        echo 'REPORT_TERSEMBUNYI_ID='.$tersembunyi->id.PHP_EOL;
        echo 'STORY_ID='.$story->id.PHP_EOL;
    } elseif ($mode === 'run-approve') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        $id = (int) arg('report-id');

        if (! loginAdminWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        [$sukses, $galat, $status] = aksiAdminWorker($http, $jar, $server,
            '/admin/laporan/'.$id, '/admin/laporan/'.$id.'/setujui',
            ['dari_status' => Report::STATUS_BARU]);

        if (is_string($sukses) && str_contains($sukses, 'disetujui')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif (is_string($galat) && str_contains($galat, 'sudah berubah')) {
            echo 'RESULT=basi'.PHP_EOL;
        } elseif (is_string($galat) && $galat !== '') {
            echo 'RESULT=other:'.$galat.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.($status ?? '?').PHP_EOL;
        }
    } elseif ($mode === 'run-complete') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        $id = (int) arg('report-id');

        if (! loginAdminWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        [$sukses, $galat, $status] = aksiAdminWorker($http, $jar, $server,
            '/admin/laporan/'.$id, '/admin/laporan/'.$id.'/selesai');

        if (is_string($sukses) && str_contains($sukses, 'ditandai selesai')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif (is_string($galat) && str_contains($galat, 'tidak bisa ditandai selesai')) {
            echo 'RESULT=ditolak'.PHP_EOL;
        } elseif (is_string($galat) && $galat !== '') {
            echo 'RESULT=other:'.$galat.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.($status ?? '?').PHP_EOL;
        }
    } elseif ($mode === 'run-hide') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        $id = (int) arg('report-id');

        if (! loginAdminWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        [$sukses, $galat, $status] = aksiAdminWorker($http, $jar, $server,
            '/admin/laporan/'.$id, '/admin/laporan/'.$id.'/sembunyikan');

        if (is_string($sukses) && str_contains($sukses, 'sudah disembunyikan')) {
            echo 'RESULT=sudah'.PHP_EOL;
        } elseif (is_string($sukses) && str_contains($sukses, 'disembunyikan dari daftar')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif (is_string($galat) && $galat !== '') {
            echo 'RESULT=other:'.$galat.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.($status ?? '?').PHP_EOL;
        }
    } elseif ($mode === 'run-unhide') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        $id = (int) arg('report-id');

        if (! loginAdminWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        [$sukses, $galat, $status] = aksiAdminWorker($http, $jar, $server,
            '/admin/laporan/'.$id, '/admin/laporan/'.$id.'/tampilkan');

        if (is_string($sukses) && str_contains($sukses, 'sudah tampil')) {
            echo 'RESULT=sudah'.PHP_EOL;
        } elseif (is_string($sukses) && str_contains($sukses, 'ditampilkan lagi')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif (is_string($galat) && $galat !== '') {
            echo 'RESULT=other:'.$galat.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.($status ?? '?').PHP_EOL;
        }
    } elseif ($mode === 'run-publish-story') {
        $http = $app->make(HttpKernel::class);
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        $jar = [];
        $id = (int) arg('story-id');

        if (! loginAdminWorker($http, $jar, $server)) {
            echo 'RESULT=other:login-gagal'.PHP_EOL;
            exit(0);
        }

        [$sukses, $galat, $status] = aksiAdminWorker($http, $jar, $server,
            '/admin/cerita', '/admin/cerita/'.$id.'/terbit');

        if (is_string($sukses) && str_contains($sukses, 'sudah diterbitkan')) {
            echo 'RESULT=sudah'.PHP_EOL;
        } elseif (is_string($sukses) && str_contains($sukses, 'diterbitkan')) {
            echo 'RESULT=ok'.PHP_EOL;
        } elseif (is_string($galat) && $galat !== '') {
            echo 'RESULT=other:'.$galat.PHP_EOL;
        } else {
            echo 'RESULT=unknown:'.($status ?? '?').PHP_EOL;
        }
    } elseif ($mode === 'count-history') {
        echo 'COUNT='.ReportStatusHistory::where('report_id', (int) arg('report-id'))
            ->where('status', arg('status') ?? '')
            ->count().PHP_EOL;
    } elseif ($mode === 'count-audit') {
        echo 'COUNT='.AdminAuditLog::where('aksi', arg('aksi') ?? '')->count().PHP_EOL;
    } elseif ($mode === 'status-report') {
        $report = Report::find((int) arg('report-id'));
        echo 'STATUS='.($report?->status ?? 'hilang').PHP_EOL;
    } elseif ($mode === 'hidden-report') {
        $report = Report::find((int) arg('report-id'));
        echo 'HIDDEN='.($report && $report->is_hidden ? '1' : '0').PHP_EOL;
    } elseif ($mode === 'story-published') {
        $story = Story::find((int) arg('story-id'));
        echo 'PUBLISHED='.($story && $story->published_at !== null ? '1' : '0').PHP_EOL;
    } else {
        fwrite(STDERR, 'Mode tidak dikenal: '.$mode.PHP_EOL);
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
