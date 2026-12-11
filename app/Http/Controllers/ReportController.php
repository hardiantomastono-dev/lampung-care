<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\NormalizesBlankInput;
use App\Models\Category;
use App\Models\District;
use App\Models\Report;
use App\Models\ReportStatusHistory;
use App\Models\User;
use App\Models\Village;
use App\Services\AiAgent\AiAgentService;
use App\Services\PhotoStorage;
use App\Services\QrCode\QrCodeGenerator;
use App\Services\SimpleCaptcha;
use App\Services\SupportService;
use App\Support\ImmediateTransaction;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    use NormalizesBlankInput;

    // Batas laporan untuk satu nomor WA ternormalisasi: maksimal 5 laporan per jendela
    // geser 24 jam.
    private const LAPORAN_HARIAN_PER_WA = 5;

    /** Batas laporan global per IP: maks. 20 per jendela geser 24 jam di semua nomor WA.
     * Throttle route saja tidak cukup. */
    private const LAPORAN_HARIAN_PER_IP = 20;

    /** Batas laporan per akun (Hunt 22 r02): maks. 20 per jendela geser 24
     * jam, sejajar batas per IP — rotasi IP+WA tidak lagi menghindari batas. */
    private const LAPORAN_HARIAN_PER_AKUN = 20;

    // Satu pesan generik untuk semua penolakan batas harian (per IP maupun per WA). Pesan
    // ini sengaja tanpa menyebut nomor, perangkat, maupun angka batasnya. "besok" salah
    // untuk jendela geser 24 jam (slot bebas 24 jam sesudah laporan tertua.
    private const PESAN_BATAS_HARIAN = 'Batas laporan (24 jam) sudah tercapai. Batas dihitung dari 24 jam terakhir — coba lagi nanti, slot bebas 24 jam sesudah laporan tertua Anda dalam jendela itu.';

    // Kunci session halaman sukses terpisah (/lapor/berhasil) + umur tampilnya. Token
    // form sekali pakai (idempotency): hash token yang diterbitkan create() dan yang
    // sudah terkirim disimpan di session.
    private const SESSION_BERHASIL = 'laporan_berhasil';

    private const SESSION_TOKEN_BARU = 'laporan_token_baru';

    private const SESSION_TOKEN_TERKIRIM = 'laporan_token_terkirim';

    private const MENIT_HALAMAN_BERHASIL = 30;

    // Service disuntikkan lewat constructor (dependency injection), bukan dipanggil
    // statis — mudah diganti / di-mock.
    public function __construct(
        private PhotoStorage $photoStorage,
        private SupportService $supportService,
    ) {}

    /** Daftar laporan publik (pindahan dari HomeController): kartu berfoto + filter +
     * pencarian. Laporan yang ditolak tidak tampil di sini (hanya laporan yang masih
     * berproses / selesai). */
    public function index(Request $request)
    {
        $filters = $this->parseFilterPublik($request);

        $query = Report::query()
            ->with(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'])
            ->withCount('supports')
            // Laporan yang ditolak dikecualikan dari daftar publik.
            ->where('status', '!=', Report::STATUS_TOLAK)
            // Hunt 22 M3: sesudah latch demo-keluar menyala, demo juga keluar
            // dari /permasalahan (daftar + pencarian + filter) — definisi
            // yang sama dengan beranda/peta.
            ->when(HomeController::demoSudahKeluar(), fn ($q) => $q->bukanDemoEfektif())
            // Laporan darurat di atas, baru terbaru. Tiebreaker id sesudah latest() —
            // daftar ini dipaginasi, tanpa tiebreaker baris sedetik yang sama berurutan
            // tak tentu antar-halaman.
            ->orderByDesc('is_darurat')
            ->latest()
            ->orderBy('id', 'desc');

        // Selama latch belum menyala laporan demo tampil di daftar publik
        // berlabel data demo; sesudah latch demo keluar dari daftar ini juga.
        $this->terapkanFilterPublik($query, $filters);

        return view('reports.index', [
            'reports' => $query->paginate(12)->withQueryString(),
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            'filters' => $filters,
            'statusLabels' => Report::publicStatusLabels(),
        ]);
    }

    /** Baca + amankan parameter filter GET. Filter yang tidak valid cukup diabaikan
     * (halaman tetap 200). */
    private function parseFilterPublik(Request $request): array
    {
        $q = $request->query('q');
        $q = is_string($q) ? trim(mb_substr($q, 0, 100)) : null;

        // Status 'ditolak' diabaikan di filter publik (bukan daftar kosong): laporan
        // ditolak memang tidak pernah tampil di daftar publik (where status != ditolak di
        // index())
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, array_keys(Report::statusLabels()), true)
            && $status !== Report::STATUS_TOLAK
            ? $status
            : null;

        return [
            'q' => $q,
            // ID kategori/kecamatan yang tidak ada di DB diabaikan (Report::filterId) —
            // sama seperti filterIdAdmin: bukan error, bukan daftar kosong.
            'category_id' => Report::filterId($request->query('category_id'), Category::class),
            'district_id' => Report::filterId($request->query('district_id'), District::class),
            'status' => $status,
        ];
    }

    /** Terapkan filter publik (pencarian + kategori + kecamatan + status). */
    private function terapkanFilterPublik(Builder $query, array $filters): void
    {
        if (! empty($filters['q'])) {
            // Pencarian KATA utuh saja. Token "lampung"/"timur" cocok semua laporan
            // (semua laporan memang di Lampung Timur, konsisten dengan data-q kartu
            // beranda) — tetapi hanya sebagai kata utuh itu sendiri.
            $token = array_values(array_filter(
                preg_split('/\s+/u', mb_strtolower(trim($filters['q']))) ?: [],
                fn ($t) => $t !== ''
            ));
            // Hunt 28 A-r05/B-r09: punctuasi tepi token dibuang ("banjir,"
            // / '"banjir"' menyalin judul tetap ketemu). Token yang seluruhnya
            // punctuasi dipertahankan literal (mis. "*").
            $token = array_map(function ($t) {
                // Hunt 32 B32-r11: tanda gabung (\p{M}) bagian kata,
                // bukan punctuasi tepi — definisi yang sama dengan
                // pemisah kata-utuh kedua jalur DB di bawah.
                $bersih = preg_replace('/^[^\p{L}\p{N}\p{M}]+|[^\p{L}\p{N}\p{M}]+$/u', '', $t);

                return ($bersih === null || $bersih === '') ? $t : $bersih;
            }, $token);
            $token = array_values(array_diff($token, ['lampung', 'timur']));

            foreach ($token as $kata) {
                // Pencarian judul + kategori + kecamatan + desa: pencarian server
                // /permasalahan wajib semedan dengan pencarian beranda (data-q kartu).
                // Pencocokan tracking_code tetap dilarang.
                $query->where(function ($q) use ($kata) {
                    $q->where(function ($q2) use ($kata) {
                        $this->whereKataUtuh($q2, 'title', $kata);
                        $q2->whereNotIn('status', [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN]);
                    })
                        ->orWhereHas('category', fn ($rel) => $this->whereKataUtuh($rel, 'name', $kata))
                        ->orWhereHas('district', fn ($rel) => $this->whereKataUtuh($rel, 'name', $kata))
                        ->orWhereHas('village', fn ($rel) => $this->whereKataUtuh($rel, 'name', $kata))
                        ->orWhere(function ($q2) use ($kata) {
                            $this->whereKataUtuh($q2, 'description', $kata);
                            $q2->whereNotIn('status', [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN]);
                        });
                });
            }
        }

        if ($filters['category_id'] !== null) {
            $query->where('category_id', $filters['category_id']);
        }

        if ($filters['district_id'] !== null) {
            $query->where('district_id', $filters['district_id']);
        }

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }
    }

    /** Cocokkan satu kata utuh di kolom teks: kata harus berdiri
     * sendiri, diapit pemisah apa pun (bukan huruf/angka).
     *
     * Hunt 27 B-r4: pemisah kata bukan hanya spasi/tanda sesudah
     * tertentu — tanda kutip, kurung siku/kurawal, elipsis, garis
     * miring, tab, dan baris baru juga pemisah ("\"Banjir\" melanda",
     * "[Banjir]", "banjir\nwarga", "banjir/warga" sebelumnya hilang
     * dari pencarian). Satu ekspresi per kolom, portabel per driver:
     * SQLite GLOB atas lower(kolom) ter-padding spasi dengan kelas
     * [^a-z0-9] sebagai pemisah (REPLACE bersarang per tanda
     * membuat parser SQLite overflow saat lima kolom digabung),
     * MySQL REGEXP_LIKE dengan kelas yang sama. Underscore/persen
     * di kata pencarian literal di kedua pola. */
    private function whereKataUtuh($query, string $kolom, string $kata): void
    {
        $driver = method_exists($query, 'getConnection')
            ? $query->getConnection()->getDriverName()
            : 'sqlite';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // Hunt 28 SEDANG 2 + A-r05: MariaDB juga regexp_like; pemisah
            // sadar huruf/angka Unicode, bukan hanya ASCII.
            // Hunt 32 B32-r11: definisi pemisah DISAMAKAN dengan
            // jalur SQLite — bukan pemisah = huruf/angka/tanda
            // gabung (\p{L}\p{N}\p{M}); tanda gabung yang menempel
            // di huruf terakhir membuat kata berbeda ("cafe" tidak
            // cocok "cafe"+combining acute) di KEDUA jalur.
            $query->whereRaw(
                "regexp_like({$kolom}, ?, 'i')",
                ['(^|[^\\p{L}\\p{N}\\p{M}])'.preg_quote($kata, '/').'([^\\p{L}\\p{N}\\p{M}]|$)']
            );

            return;
        }

        if ($driver !== 'sqlite') {
            // Driver tak dikenal: JANGAN diam-diam sintaks GLOB SQLite
            // (500 di MariaDB/pgsql). Fallback aman LIKE biasa ter-escape.
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($kata)).'%';
            $query->whereRaw("lower({$kolom}) like ? escape '!'", [$term]);

            return;
        }

        // SQLite: GLOB case-sensitive, lower() hanya ASCII. Huruf
        // non-ASCII di kata dibuat kelas dua-kasus ([éÉ]) supaya
        // "évakuasi" ketemu "Évakuasi" — KECUALI uppercase-nya
        // multi-karakter (ß→SS): kelas [ßSS] rusak, jadi huruf itu
        // literal saja ("straße" ketemu "straße", tidak diklaim
        // ketemu "STRASSE" — Hunt 29 B-r12). Kelas pemisah memuat
        // SUBRENTANG huruf/angka/tanda gabung Unicode luas supaya
        // "caf" tidak cocok "cafế", "banjir" tidak cocok
        // "banjir水", "cafe" tidak cocok "cafe"+combining acute
        // (Hunt 29 A-r04/B-r12). Hunt 30 A-r05/B-r02: rentang blok
        // utuh dipersempit supaya tanda baca di dalam bloknya
        // (koma Arab ،, maqaf Ibrani ־, titik tengah Katakana ・,
        // danda Devanagari ।, tanda tanya Arab ؟) kembali jadi
        // pemisah — "banjir،" cocok kata-utuh "banjir" — dan blok
        // huruf utama lain ditambah (Armenia, Georgia, Bengali,
        // Tamil, Tibet, Myanmar, Ethiopic, Lao, Khmer, Yi, µ/²
        // Latin-1) supaya "banjirե"/"banjirღ"/"banjirꀀ"/"banjirµ"/
        // "banjir²" TIDAK cocok. Hunt 32 B32-r11: subrentang di
        // bawah dibersihkan jadi HANYA \p{L}\p{N}\p{M} (definisi
        // yang sama dengan cabang MariaDB) — simbol/tanda baca di
        // dalam rentang terdaftar (Tibet So/Po 0F85/0FBE-0FDA,
        // Yunani 0375/03F6, Arab 06D4/06FE, Bengali 09FA,
        // modifier Sk A720-A721/A789-A78A, 30A0) dan lubang Cn
        // (belum terassign) di dalam rentang terdaftar kini
        // pemisah di kedua jalur, dan tanda gabung Tibet yang
        // terlewat (0F18-0F19/0F35/0F37/0F39/0F3E-0F3F/0FC6)
        // ditambah. Batas jujur sisa beda: ini tetap daftar
        // subrentang, bukan \p{L}\p{N}\p{M} penuh — huruf/angka/
        // tanda gabung di LUAR daftar (aksara kuno/astral/langka,
        // sebagian tanda gabung blok lain) adalah pemisah di
        // SQLite tetapi bukan pemisah di MariaDB, dan versi
        // Unicode kedua mesin bisa berbeda untuk codepoint baru.
        $kataGlob = '';
        foreach (mb_str_split(mb_strtolower($kata)) as $huruf) {
            if (in_array($huruf, ['[', ']', '*', '?'], true)) {
                $kataGlob .= '['.$huruf.']';
            } elseif (ord($huruf[0]) > 127
                && mb_strlen(mb_strtoupper($huruf)) === 1
                && mb_strtoupper($huruf) !== $huruf) {
                $kataGlob .= '['.$huruf.mb_strtoupper($huruf).']';
            } else {
                $kataGlob .= $huruf;
            }
        }

        $pemisah = '[^a-z0-9'
            // Latin-1 huruf/angka (termasuk ª µ º ² ³ ¹ ¼ ½ ¾).
            ."\u{00AA}\u{00B2}-\u{00B3}\u{00B5}\u{00B9}-\u{00BA}\u{00BC}-\u{00BE}"
            ."\u{00C0}-\u{00D6}\u{00D8}-\u{00F6}\u{00F8}-\u{00FF}"
            ."\u{0100}-\u{02AF}" // Latin Extended-A/B + IPA
            ."\u{02B0}-\u{02C1}\u{02C6}-\u{02D1}\u{02E0}-\u{02E4}\u{02EC}\u{02EE}" // modifier letters
            ."\u{0300}-\u{036F}" // combining diacritical marks
            // Greek tanpa 037E/0387 (tanda baca).
            ."\u{0370}-\u{0374}\u{0376}-\u{0377}\u{037A}-\u{037D}\u{037F}\u{0386}\u{0388}-\u{038A}\u{038C}\u{038E}-\u{03A1}\u{03A3}-\u{03F5}\u{03F7}-\u{03FF}"
            ."\u{0400}-\u{0481}\u{0483}-\u{052F}" // Cyrillic (0482 simbol dikecualikan)
            ."\u{0531}-\u{0556}\u{0559}\u{0561}-\u{0587}" // Armenia
            // Ibrani tanpa maqaf 05BE + tanda baca 05C0/05C3/05C6/05F3-05F5.
            ."\u{0591}-\u{05BD}\u{05BF}\u{05C1}-\u{05C2}\u{05C4}-\u{05C5}\u{05C7}\u{05D0}-\u{05EA}\u{05F0}-\u{05F2}"
            // Arab tanpa tanda baca 060C/061B/061D-061F/066A-066D dst.
            ."\u{0610}-\u{061A}\u{0620}-\u{064A}\u{064B}-\u{0669}\u{066E}-\u{06D3}"
            ."\u{06D6}-\u{06DC}\u{06DF}-\u{06E8}\u{06EA}-\u{06FC}\u{06FF}"
            ."\u{0750}-\u{077F}\u{08A0}-\u{08E1}\u{08E3}-\u{08FF}" // Arab supplement/extended
            // Devanagari tanpa danda 0964-0965 + tanda 0970.
            ."\u{0900}-\u{0963}\u{0966}-\u{096F}\u{0971}-\u{097F}"
            // Bengali huruf/angka/tanda gabung.
            ."\u{0981}-\u{0983}\u{0985}-\u{098C}\u{098F}-\u{0990}\u{0993}-\u{09A8}\u{09AA}-\u{09B0}"
            ."\u{09B2}\u{09B6}-\u{09B9}\u{09BC}-\u{09C4}\u{09C7}-\u{09C8}\u{09CB}-\u{09CE}"
            ."\u{09D7}\u{09DC}-\u{09DD}\u{09DF}-\u{09E3}\u{09E6}-\u{09F1}\u{09F4}-\u{09F9}\u{09FC}"
            // Tamil huruf/angka/tanda gabung.
            ."\u{0B82}-\u{0B83}\u{0B85}-\u{0B8A}\u{0B8E}-\u{0B90}\u{0B92}-\u{0B95}\u{0B99}-\u{0B9A}"
            ."\u{0B9C}\u{0B9E}-\u{0B9F}\u{0BA3}-\u{0BA4}\u{0BA8}-\u{0BAA}\u{0BAE}-\u{0BB9}"
            ."\u{0BBE}-\u{0BC2}\u{0BC6}-\u{0BC8}\u{0BCA}-\u{0BCD}\u{0BD0}\u{0BD7}\u{0BE6}-\u{0BF2}"
            ."\u{0F18}-\u{0F19}\u{0F20}-\u{0F33}\u{0F35}\u{0F37}\u{0F39}\u{0F3E}-\u{0F47}\u{0F49}-\u{0F6C}" // Tibet L/N/M saja (So/Po/Cn = pemisah, Hunt 32 B32-r11)
            ."\u{0F71}-\u{0F84}\u{0F86}-\u{0F97}\u{0F99}-\u{0FBC}\u{0FC6}"
            ."\u{1000}-\u{102A}\u{102C}-\u{103A}\u{103C}-\u{103E}\u{1040}-\u{1049}\u{1050}-\u{109D}" // Myanmar
            ."\u{10A0}-\u{10C5}\u{10C7}\u{10CD}\u{10D0}-\u{10FA}\u{10FC}-\u{10FF}" // Georgia
            ."\u{1100}-\u{11FF}" // Hangul Jamo
            ."\u{1200}-\u{1248}\u{124A}-\u{124D}\u{1250}-\u{1256}\u{1258}\u{125A}-\u{125D}\u{1260}-\u{1288}" // Ethiopic L/N/M saja (1360-1368 tanda baca + lubang Cn dikecualikan)
            ."\u{128A}-\u{128D}\u{1290}-\u{12B0}\u{12B2}-\u{12B5}\u{12B8}-\u{12BE}\u{12C0}\u{12C2}-\u{12C5}"
            ."\u{12C8}-\u{12D6}\u{12D8}-\u{1310}\u{1312}-\u{1315}\u{1318}-\u{135A}\u{135D}-\u{135F}\u{1369}-\u{137C}"
            ."\u{1780}-\u{17D3}\u{17D7}\u{17DC}-\u{17DD}\u{17E0}-\u{17E9}" // Khmer
            // Thai tanpa 0E2F/0E4F/0E5A-0E5B; Lao huruf/angka.
            ."\u{0E01}-\u{0E2E}\u{0E30}-\u{0E3A}\u{0E40}-\u{0E46}\u{0E4C}-\u{0E4E}\u{0E50}-\u{0E59}"
            ."\u{0E81}-\u{0E82}\u{0E84}\u{0E86}-\u{0E8A}\u{0E8C}-\u{0EA3}\u{0EA5}\u{0EA7}-\u{0EAE}\u{0EB0}-\u{0EB9}\u{0EBB}-\u{0EBC}"
            ."\u{0EC0}-\u{0EC4}\u{0EC6}\u{0EC8}-\u{0ECD}\u{0ED0}-\u{0ED9}\u{0EDC}-\u{0EDF}"
            ."\u{1C90}-\u{1CBA}\u{1CBD}-\u{1CBF}" // Georgia Mtavruli
            ."\u{1E00}-\u{1EFF}" // Latin Extended Additional (Vietnam)
            ."\u{2C60}-\u{2C7F}\u{2D00}-\u{2D25}\u{2D27}\u{2D2D}" // Latin Extended-C + Georgia kecil L/N/M saja
            ."\u{A722}-\u{A788}\u{A78B}-\u{A7CA}\u{A7D0}-\u{A7D1}\u{A7D3}\u{A7D5}-\u{A7D9}\u{A7F2}-\u{A7FF}" // Latin Extended-D L/N/M saja
            // Hiragana + Katakana tanpa titik tengah 30FB.
            ."\u{3041}-\u{3096}\u{3099}-\u{309A}\u{309D}-\u{309F}\u{30A1}-\u{30FA}\u{30FC}-\u{30FF}\u{31F0}-\u{31FF}"
            ."\u{3400}-\u{4DBF}\u{4E00}-\u{9FFF}" // CJK
            ."\u{A000}-\u{A48C}" // Yi syllables (radikal Yi A490-A4C6 kategori So = pemisah, Hunt 31 B-r02)
            ."\u{AC00}-\u{D7A3}" // Hangul syllables
            ."\u{FF10}-\u{FF19}\u{FF21}-\u{FF3A}\u{FF41}-\u{FF5A}" // fullwidth alnum
            .']';

        $query->whereRaw(
            "(' ' || lower({$kolom}) || ' ') glob ?",
            ['*'.$pemisah.$kataGlob.$pemisah.'*']
        );
    }

    public function create(Request $request)
    {
        // Token idempotency sekali pakai untuk form ini (tiap tab/GET dapat token
        // sendiri). Hanya hash-nya yang disimpan di session; token mentah hidup di hidden
        // input.
        $tokenKiriman = Str::random(40);
        $tokenBaru = $request->session()->get(self::SESSION_TOKEN_BARU, []);
        $tokenBaru = is_array($tokenBaru) ? $tokenBaru : [];
        $batasToken = now()->subHours(2)->timestamp;
        $tokenBaru = array_filter($tokenBaru, fn ($ts) => is_int($ts) && $ts > $batasToken);
        $tokenBaru[hash('sha256', $tokenKiriman)] = now()->timestamp;
        // Maks 20 token menggantung (tab/refresh lama dibuang).
        $tokenBaru = array_slice($tokenBaru, -20, null, true);
        $request->session()->put(self::SESSION_TOKEN_BARU, $tokenBaru);

        // Prefill nama + WA dari akun yang sedang masuk (guard warga maupun staf).
        // Laporan untuk orang lain tetap mungkin, user_id pengirimnya yang tercatat.
        // old() di view tetap menang sesudah error validasi.
        $akun = $request->user() ?? auth('admin')->user();

        // Hunt 22 r04: halaman pribadi (prefill nama + WA penuh akun) tidak
        // boleh disimpan cache/bfcache komputer bersama.
        return response()->view('reports.create', [
            'tokenKiriman' => $tokenKiriman,
            'prefillNama' => $akun?->name,
            'prefillWa' => $akun?->whatsapp,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'districts' => District::orderBy('name')->get(),
            // Soal captcha form lapor (kunci 'lapor' — berbeda dari
            // 'masuk'/'admin-masuk'/'daftar'/'riwayat' supaya tantangan tiap form tidak
            // saling merusak).
            'captchaQuestion' => SimpleCaptcha::pastikan($request, 'lapor'),
        ])->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function store(Request $request)
    {
        // Token idempotency form (hidden input dari create()). Tanpa token (klien lama)
        // jalur lama tetap jalan tanpa idempotency.
        $token = $request->input('token_kiriman');
        $token = is_string($token) ? trim($token) : '';
        $hashToken = $token !== '' ? hash('sha256', $token) : null;

        if ($hashToken !== null) {
            $terkirim = $request->session()->get(self::SESSION_TOKEN_TERKIRIM, []);
            $ref = is_array($terkirim) ? ($terkirim[$hashToken] ?? null) : null;
            if (is_string($ref) && $ref !== '') {
                return redirect()->route('reports.success', ['k' => $ref]);
            }
        }

        $validated = $this->validasiLaporanBaru($request);

        if ($hashToken === null) {
            return $this->storeInti($request, $validated)[0];
        }

        $tokenBaru = $request->session()->get(self::SESSION_TOKEN_BARU, []);
        if (! is_array($tokenBaru) || ! isset($tokenBaru[$hashToken])) {
            return back()
                ->withErrors(['token_kiriman' => 'Formulir ini sudah kedaluwarsa atau sudah terkirim. Muat ulang halaman Lapor lalu kirim lagi.'])
                ->withInput()
                ->setStatusCode(422);
        }

        // Klaim atomik token: Cache::add hanya berhasil untuk satu request (store
        // database/file mengunci) — double-submit bersamaan (dua POST membaca session
        // yang sama) tidak bisa dua-duanya lolos.
        $kunciKlaim = 'lapor-token:'.$hashToken;
        $diklaim = false;
        for ($percobaan = 0; $percobaan < 50; $percobaan++) {
            if (Cache::add($kunciKlaim, 'proses', 600)) {
                $diklaim = true;
                break;
            }
            $statusKlaim = Cache::get($kunciKlaim);
            if (is_string($statusKlaim) && str_starts_with($statusKlaim, 'terkirim:')) {
                return redirect()->route('reports.success', ['k' => substr($statusKlaim, 9)]);
            }
            if ($percobaan < 49) {
                usleep(100_000);
            }
        }

        if (! $diklaim) {
            return back()
                ->withErrors(['token_kiriman' => 'Kiriman Anda sedang diproses. Tunggu sebentar, lalu periksa halaman Lacak/Riwayat Saya sebelum mengirim lagi.'])
                ->withInput()
                ->setStatusCode(409);
        }

        try {
            [$respons, $ref] = $this->storeInti($request, $validated);
        } catch (\Throwable $e) {
            Cache::forget($kunciKlaim);
            throw $e;
        }

        if ($ref === null) {
            // Gagal (captcha/batas/foto): klaim dilepas, token tetap bisa dipakai untuk
            // mengirim ulang sesudah koreksi.
            Cache::forget($kunciKlaim);
        } else {
            Cache::put($kunciKlaim, 'terkirim:'.$ref, self::MENIT_HALAMAN_BERHASIL * 60);
            $tokenBaru = $request->session()->get(self::SESSION_TOKEN_BARU, []);
            if (is_array($tokenBaru)) {
                unset($tokenBaru[$hashToken]);
                $request->session()->put(self::SESSION_TOKEN_BARU, $tokenBaru);
            }
            $terkirim = $request->session()->get(self::SESSION_TOKEN_TERKIRIM, []);
            $terkirim = is_array($terkirim) ? $terkirim : [];
            $terkirim[$hashToken] = $ref;
            $request->session()->put(self::SESSION_TOKEN_TERKIRIM, array_slice($terkirim, -20, null, true));
        }

        return $respons;
    }

    /** Isi store() sesudah token idempotency ditangani.
     * @return array{0: RedirectResponse, 1: ?string} respons + ref kiriman bila laporan benar-benar tersimpan (null bila ditolak: captcha/batas/foto). */
    private function storeInti(Request $request, array $validated): array
    {

        // Captcha — diperiksa sebelum batas harian dan sebelum foto diproses: hanya
        // kiriman yang lolos captcha yang menghabiskan kuota / kerja. Verifikasi
        // kepemilikan nomor WA via OTP WA tidak bisa dilakukan.
        if (($pesanCaptcha = SimpleCaptcha::periksaDenganPesan($request, 'lapor')) !== null) {
            return [back()
                ->withErrors(['captcha' => $pesanCaptcha])
                ->withInput()
                ->setStatusCode(422), null];
        }

        // Batas harian global per IP: dicek sebelum foto diproses supaya tidak buang
        // kerja. Kiriman yang gagal di tengah jalan tidak menghabiskan kuota.
        if ($this->melewatiBatasHarianIp($request)) {
            return [back()
                ->withErrors(['reporter_wa' => self::PESAN_BATAS_HARIAN])
                ->withInput()
                ->setStatusCode(429), null];
        }

        // Batas harian per nomor WA: throttle route per IP saja tidak cukup — satu nomor
        // WA bisa dipakai membanjiri laporan dari banyak IP. Pesan generik — sama dengan
        // batas per IP, tanpa menyebut nomor maupun angka batasnya.
        if ($this->melewatiBatasHarianWa($validated['reporter_wa'])) {
            return [back()
                ->withErrors(['reporter_wa' => self::PESAN_BATAS_HARIAN])
                ->withInput()
                ->setStatusCode(429), null];
        }

        // Batas harian per akun (r02) — dicek sebelum foto diproses, pesan
        // generik yang sama dengan batas IP/WA.
        if ($this->melewatiBatasHarianAkun($request)) {
            return [back()
                ->withErrors(['reporter_wa' => self::PESAN_BATAS_HARIAN])
                ->withInput()
                ->setStatusCode(429), null];
        }

        $penolakan = $this->pastikanDesaDiKecamatan($validated);

        if ($penolakan !== null) {
            return [$penolakan, null];
        }

        // Foto wajib gambar beneran dan disimpan bersih (encode ulang dengan GD: EXIF/GPS
        // dan byte tempelan hilang) — lihat App\Services\PhotoStorage, dipakai bersama
        // jalur admin.
        $photoPath = $this->photoStorage->storeCleanPhoto($request->file('photo'));

        if ($photoPath === null) {
            // Foto tidak dapat diproses — PhotoStorage menolak bila bukan gambar valid,
            // di luar JPG/PNG/WebP, di atas 24 megapiksel, atau sisi terpanjang di atas
            // 8000 piksel.
            return [back()
                ->withErrors(['photo' => 'Foto tidak dapat diproses. Pastikan file adalah gambar JPG, PNG, atau WebP yang valid (maksimal 24 megapiksel dan sisi terpanjang 8000 piksel).'])
                ->withInput()
                ->setStatusCode(422), null];
        }

        try {
            $report = $this->simpanLaporanBaru($request, $validated, $photoPath);
        } catch (ValidationException $e) {
            // Batas harian tercapai di pemeriksaan kedua (di dalam transaksi) — foto yang
            // sudah disimpan dihapus, lalu respons 429 yang sama dengan pemeriksaan
            // pertama.
            $this->photoStorage->hapus($photoPath);

            return [back()
                ->withErrors($e->errors())
                ->withInput()
                ->setStatusCode(429), null];
        } catch (\Throwable $e) {
            $this->photoStorage->hapus($photoPath);

            throw $e;
        }

        // Laporan berhasil tersimpan. Rollback (mis. batas per WA) ikut membatalkan baris
        // kiriman, jadi hanya kiriman sukses yang menghabiskan kuota.

        // Agen AI Tahap 2 (Langkah 4): analisis jalan sinkron di latar belakang sesudah
        // laporan tersimpan (sesudah commit) — status baru_masuk → diperiksa_ai →
        // menunggu_admin.
        try {
            app(AiAgentService::class)->analyze($report);
        } catch (\Throwable) {
            Log::warning('Analisis AI sesudah kirim laporan gagal.', [
                'report_id' => $report->id,
            ]);
        }

        // Sesudah terkirim, pengguna dialihkan ke halaman sukses terpisah
        // (/lapor/berhasil) — banner sukses + kode + QR tidak lagi menempel di atas form
        // Lapor.
        $ref = Str::random(16);
        $antrean = $request->session()->get(self::SESSION_BERHASIL, []);
        $antrean = is_array($antrean) && ! isset($antrean['tracking_code']) ? $antrean : [];
        $sekarang = now()->timestamp;
        $antrean = array_filter($antrean, fn ($e) => is_array($e) && is_int($e['kedaluwarsa_pada'] ?? null) && $e['kedaluwarsa_pada'] > $sekarang);
        $antrean[$ref] = [
            'tracking_code' => $report->tracking_code,
            'kedaluwarsa_pada' => now()->addMinutes(self::MENIT_HALAMAN_BERHASIL)->timestamp,
        ];
        $request->session()->put(self::SESSION_BERHASIL, array_slice($antrean, -20, null, true));

        return [redirect()->route('reports.success', ['k' => $ref]), $ref];
    }

    /** Halaman sukses terpisah sesudah laporan terkirim: ucapan berhasil + kode lacak
     * besar + Salin Kode + QR + cara memantau, semua di tengah. Refresh dalam jendela 30
     * menit tetap menampilkan kode yang sama. */
    public function berhasil(Request $request)
    {
        // Antrean kode per kiriman (ref => kode). ?k=<ref> memilih kiriman itu persis
        // (dua tab tidak tertukar); tanpa ref tampil kiriman sah terbaru dari browser
        // ini.
        $data = $request->session()->get(self::SESSION_BERHASIL);
        $antrean = [];
        if (is_array($data) && isset($data['tracking_code'])) {
            $antrean['_lama'] = $data;
        } elseif (is_array($data)) {
            $antrean = $data;
        }

        $sekarang = now()->timestamp;
        $antrean = array_filter($antrean, fn ($e) => is_array($e)
            && is_string($e['tracking_code'] ?? null)
            && preg_match('/^LC-[A-Z0-9]{8}$/', $e['tracking_code']) === 1
            && is_int($e['kedaluwarsa_pada'] ?? null)
            && $e['kedaluwarsa_pada'] > $sekarang);
        if ($antrean === []) {
            $request->session()->forget(self::SESSION_BERHASIL);
        } else {
            $request->session()->put(self::SESSION_BERHASIL, $antrean);
        }

        $ref = $request->query('k');
        $entri = null;
        $refTerpilih = null;
        if (is_string($ref) && $ref !== '') {
            // Ref diminta tapi tidak ada di session ini: jangan tampilkan kiriman lain —
            // itu persis kekeliruan r12.
            $entri = $antrean[$ref] ?? null;
            $refTerpilih = $entri !== null ? $ref : null;
        } elseif ($antrean !== []) {
            $refTerpilih = array_key_last($antrean);
            $entri = $antrean[$refTerpilih];
        }

        $kode = $entri['tracking_code'] ?? null;

        // Laporan yang sudah dihapus permanen admin tidak lagi ditampilkan kodenya (dan
        // session basi/tamper yang menunjuk kode tak dikenal ikut tertolak di sini).
        $laporanBerhasil = is_string($kode) ? Report::where('tracking_code', $kode)->first(['id', 'is_demo', 'user_id']) : null;
        $sah = $laporanBerhasil !== null;

        if (! $sah) {
            // Entri yang menunjuk laporan tak dikenal dibuang dari antrean (entri kiriman
            // lain tidak ikut hilang).
            if ($refTerpilih !== null) {
                unset($antrean[$refTerpilih]);
                if ($antrean === []) {
                    $request->session()->forget(self::SESSION_BERHASIL);
                } else {
                    $request->session()->put(self::SESSION_BERHASIL, $antrean);
                }
            }

            return redirect()
                ->route('reports.create')
                ->with('error', 'Halaman laporan berhasil hanya bisa dibuka langsung sesudah mengirim laporan, dan kode lacak tidak bisa ditampilkan lagi dari halaman itu. Bila kode lacak sudah Anda simpan, pantau statusnya di halaman Lacak atau Riwayat Saya.');
        }

        // Kode QR kode lacak: QR hanya bonus — bila gagal dibuat (mis. APP_URL terlalu
        // panjang), halaman sukses tetap tampil dan kode lacak tetap bisa disalin; QR-nya
        // saja yang tidak muncul. Log tanpa kode lacak (rahasia).
        $trackingQr = null;
        try {
            $trackingQr = app(QrCodeGenerator::class)->dataUri(
                route('track.show', ['kode' => $kode])
            );
        } catch (\Throwable $e) {
            Log::warning('Kode QR lacak gagal dibuat.', [
                'jenis' => class_basename($e),
            ]);
        }

        return response()
            ->view('reports.berhasil', [
                'trackingCode' => $kode,
                'trackingQr' => $trackingQr,
                'menitBerlaku' => self::MENIT_HALAMAN_BERHASIL,
                // Hunt 23 S7: kalimat berhasil laporan demo tidak
                // menjanjikan pemeriksaan admin.
                'isDemo' => $laporanBerhasil?->isDemoEfektif() ?? false,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    /** Apakah nomor WA ini sudah mencapai batas laporan. Dihitung lewat kolom
     * reporter_wa_hash (HMAC-SHA256 dari WA ternormalisasi). Hash membuat 08... / 62... /
     * +62... yang sama tetap terhitung satu nomor. */
    private function melewatiBatasHarianWa(string $wa): bool
    {
        $jumlah24Jam = Report::where('reporter_wa_hash', Report::hashWa($wa))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        return $jumlah24Jam >= self::LAPORAN_HARIAN_PER_WA;
    }

    /** Apakah akun yang sedang masuk sudah mencapai batas laporan per akun
     * (jendela geser 24 jam, dihitung dari laporan terikat user_id akun
     * itu)? Tanpa akun masuk (jalur tamu lama) batas ini tidak berlaku. */
    private function melewatiBatasHarianAkun(Request $request): bool
    {
        $akun = $request->user() ?? auth('admin')->user();

        if ($akun === null) {
            return false;
        }

        return Report::where('user_id', $akun->id)
            ->where('created_at', '>=', now()->subDay())
            ->count() >= self::LAPORAN_HARIAN_PER_AKUN;
    }

    /** Hash pencari IP untuk tabel laporan_ip (sebelumnya laporan_harian_ip): IP hanya
     * disimpan sebagai HMAC-SHA256 (kunci APP_KEY), bukan IP mentah — sama seperti
     * ip_hash dukungan (SupportService). */
    private function hashIpLapor(Request $request): string
    {
        return hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
    }

    /** Apakah IP ini sudah mencapai batas laporan global? Jendela geser 24 jam — hitung
     * baris kiriman di laporan_ip dalam 24 jam terakhir, bukan counter tanggal hari ini. */
    private function melewatiBatasHarianIp(Request $request): bool
    {
        // Fast-path (baca saja, di luar transaksi): hitungan dari tabel kiriman —
        // pemeriksaan kedua yang mengikat ada di dalam simpanLaporanBaru().
        $jumlah = DB::table('laporan_ip')
            ->where('ip_hash', $this->hashIpLapor($request))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        return $jumlah >= self::LAPORAN_HARIAN_PER_IP;
    }

    /** Catat kiriman ini di tabel laporan_ip dan kembalikan hitungan kiriman IP ini dalam
     * 24 jam terakhir. Rollback transaksi ikut membatalkan baris kiriman ini. */
    private function catatKirimanIp(Request $request): int
    {
        $hash = $this->hashIpLapor($request);

        DB::table('laporan_ip')->insert([
            'ip_hash' => $hash,
            'created_at' => now(),
        ]);

        return (int) DB::table('laporan_ip')
            ->where('ip_hash', $hash)
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    /** Aturan validasi form laporan baru + pesan error Bahasa Indonesia. (Aturan keamanan
     * — dipindah apa adanya, jangan diubah isinya.) */
    private function validasiLaporanBaru(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'min:10', 'max:150'],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'village_id' => ['required', 'integer', 'exists:villages,id'],
            'address_detail' => ['required', 'string', 'min:5', 'max:255'],
            'photo' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
            // Nama pelapor opsional bila kosong simpan null; di admin tampil "Anonim".
            // Nama tidak pernah tampil di publik.
            'reporter_name' => ['nullable', 'string', 'max:100'],
            // WA wajib: dipakai untuk memberi kabar status laporan via WhatsApp. Nomor
            // seperti itu bukan nomor sungguhan dan membuat verifikasi Riwayat Saya
            // fail-open (hash_equals('', '')).
            'reporter_wa' => ['required', 'string', 'regex:/^\+?(08\d{8,13}|62\d{8,13})$/', function ($attribute, $value, $fail) {
                if (Report::normalisasiWa((string) $value) === '') {
                    $fail('Nomor WhatsApp tidak valid. Gunakan nomor WhatsApp aktif Anda (bukan nomor contoh seperti 6200000000).');
                }
            }],
            // Laporan Darurat: checkbox form; bila true, simpanLaporanBaru() juga mengisi
            // urgency='tinggi'.
            'is_darurat' => ['nullable', 'boolean'],
            // Captcha hitung-hitungan: wajib diisi; kebenarannya diperiksa di store()
            // sebelum batas harian — gagal captcha tidak menghabiskan kuota apa pun.
            'captcha' => ['required', 'string'],
            // Token idempotency form (opsional untuk klien lama; form resmi selalu
            // mengirimnya).
            'token_kiriman' => ['nullable', 'string', 'max:64'],
        ], [
            'title.required' => 'Judul laporan wajib diisi.',
            'title.min' => 'Judul laporan minimal 10 karakter.',
            'title.max' => 'Judul laporan maksimal 150 karakter.',
            'description.required' => 'Isi laporan wajib diisi.',
            'description.min' => 'Isi laporan minimal 20 karakter.',
            'description.max' => 'Isi laporan maksimal 5000 karakter.',
            'category_id.required' => 'Kategori wajib dipilih.',
            'category_id.integer' => 'Kategori yang dipilih tidak valid.',
            'category_id.exists' => 'Kategori yang dipilih tidak ditemukan.',
            'district_id.required' => 'Kecamatan wajib dipilih.',
            'district_id.integer' => 'Kecamatan yang dipilih tidak valid.',
            'district_id.exists' => 'Kecamatan yang dipilih tidak ditemukan.',
            'village_id.required' => 'Desa wajib dipilih.',
            'village_id.integer' => 'Desa yang dipilih tidak valid.',
            'village_id.exists' => 'Desa yang dipilih tidak ditemukan.',
            'address_detail.required' => 'Detail alamat wajib diisi.',
            'address_detail.min' => 'Detail alamat minimal 5 karakter.',
            'address_detail.max' => 'Detail alamat maksimal 255 karakter.',
            'photo.required' => 'Foto bukti wajib diunggah.',
            'photo.file' => 'Foto harus berupa file gambar yang valid.',
            'photo.max' => 'Ukuran foto maksimal 5 MB.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
            'reporter_name.max' => 'Nama pelapor maksimal 100 karakter.',
            'reporter_wa.required' => 'Nomor WhatsApp wajib diisi sebagai kunci verifikasi Riwayat Saya.',
            'reporter_wa.regex' => 'Nomor WhatsApp harus format Indonesia (08xxxxxxxxxx, 62xxxxxxxxxx, atau +62xxxxxxxxxx), 10–15 digit.',
            'captcha.required' => SimpleCaptcha::PESAN_WAJIB,
        ]);
    }

    /** Desa harus berada di kecamatan yang dipilih. Mengembalikan respons 422 bila tidak
     * cocok, atau null bila cocok (lanjut simpan). */
    private function pastikanDesaDiKecamatan(array $validated): ?RedirectResponse
    {
        $village = Village::find($validated['village_id']);

        if ($village === null || (int) $village->district_id !== (int) $validated['district_id']) {
            return back()
                ->withErrors(['village_id' => 'Desa yang dipilih tidak berada di kecamatan yang dipilih.'])
                ->withInput()
                ->setStatusCode(422);
        }

        return null;
    }

    /** Simpan laporan di bawah kunci kuota (Hunt 23 A-S2): batas per WA
     * dan per IP tidak punya baris jangkar, jadi diserialisasi kunci
     * cache per kunci kuota (pola denganKunciEmail) — urutan kunci
     * selalu WA lalu IP, mengelilingi transaksi hitung-lalu-simpan
     * sampai commit. Batas per akun memakai lockForUpdate baris user di
     * dalam transaksi. Di SQLite BEGIN IMMEDIATE sudah serial; kunci
     * ini yang menjaga pola yang sama di MySQL. Timeout kunci =
     * ValidationException jujur (store membalas 429, foto dihapus). */
    private function simpanLaporanBaru(Request $request, array $validated, string $photoPath): Report
    {
        $kunciWa = 'kuota-laporan-wa:'.Report::hashWa($validated['reporter_wa']);
        $kunciIp = 'kuota-laporan-ip:'.$this->hashIpLapor($request);

        try {
            return Cache::lock($kunciWa, 30)->block(5, fn () => Cache::lock($kunciIp, 30)->block(
                5,
                fn () => $this->simpanLaporanBaruTerkunci($request, $validated, $photoPath)
            ));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'reporter_wa' => 'Sistem sedang sibuk memproses kiriman lain — coba lagi sebentar.',
            ]);
        }
    }

    /** Simpan laporan + riwayat awal 'baru_masuk' dalam satu transaksi. Hanya diisi bila
     * kolom latitude/longitude sudah ada (dibuat data via migrasi). */
    private function simpanLaporanBaruTerkunci(Request $request, array $validated, string $photoPath): Report
    {
        return ImmediateTransaction::run(function () use ($request, $validated, $photoPath) {
            // Pemeriksaan batas harian kedua. Hanya satu yang lolos, yang kalah melempar
            // ValidationException (transaksi rollback) dan store() membalas 429 yang
            // sama.
            // Hunt 23 A-S2: kunci baris user sebagai jangkar batas per
            // akun sebelum menghitung (no-op SQLite, serial di MySQL).
            $akunKuota = $request->user() ?? auth('admin')->user();
            if ($akunKuota !== null) {
                User::whereKey($akunKuota->id)->lockForUpdate()->first();
            }
            if ($this->melewatiBatasHarianWa($validated['reporter_wa'])) {
                throw ValidationException::withMessages([
                    'reporter_wa' => self::PESAN_BATAS_HARIAN,
                ]);
            }

            // Pemeriksaan batas per akun kedua, di dalam transaksi yang sama
            // (dua kiriman bersamaan dari akun sama tidak lolos berdua).
            if ($this->melewatiBatasHarianAkun($request)) {
                throw ValidationException::withMessages([
                    'reporter_wa' => self::PESAN_BATAS_HARIAN,
                ]);
            }

            // Pemeriksaan batas per IP kedua — baris kiriman dicatat di dalam transaksi
            // yang sama, sebelum simpan.
            if ($this->catatKirimanIp($request) > self::LAPORAN_HARIAN_PER_IP) {
                throw ValidationException::withMessages([
                    'reporter_wa' => self::PESAN_BATAS_HARIAN,
                ]);
            }

            // Nama / WA kosong (string '') dinormalisasi ke null supaya di admin tampil
            // "Anonim" dan tidak tersimpan string kosong. is_darurat=true ⇒
            // urgency='tinggi' juga, supaya statistik "mendesak", pin merah.
            $isDarurat = (bool) ($validated['is_darurat'] ?? false);

            // 'tracking_code', 'photo_path', 'status', dan 'urgency' tidak ada di
            // $fillable Report — ditulis lewat assignment langsung di bawah (jalur
            // tepercaya), bukan mass assignment.
            $data = [
                'title' => $validated['title'],
                'description' => $validated['description'],
                'category_id' => $validated['category_id'],
                'district_id' => $validated['district_id'],
                'village_id' => $validated['village_id'],
                'address_detail' => $validated['address_detail'],
                'reporter_name' => $this->nullIfBlank($validated['reporter_name'] ?? null),
                'reporter_wa' => $this->nullIfBlank($validated['reporter_wa'] ?? null),
                'is_darurat' => $isDarurat,
                // 'urgency' tidak ada di $data mass-assignment di bawah: sejak 'urgency'
                // dikeluarkan dari $fillable Report (tidak boleh diisi lewat mass
                // assignment).
            ];

            $koordinat = $this->koordinatKecamatan((int) $validated['district_id']);

            if ($koordinat !== null && Schema::hasColumn('reports', 'latitude') && Schema::hasColumn('reports', 'longitude')) {
                $data['latitude'] = $koordinat[0];
                $data['longitude'] = $koordinat[1];
            }

            // Create + save dibungkus retry terbatas (maks 3x) bila menabrak unique
            // tracking_code / public_id. Pelanggaran unik di luar kedua kolom itu
            // dilempar langsung (bukan tabrakan kode).
            $report = null;
            $percobaan = 0;

            while ($percobaan < 3) {
                $percobaan++;

                try {
                    if ($report === null || ! $report->exists) {
                        $report = Report::create($data);
                    }

                    $report->urgency = $isDarurat ? 'tinggi' : 'sedang';
                    // Ikat laporan ke akun pengirim (sesi masuk server, bukan input form
                    // — user_id tidak ada di $fillable). Riwayat Saya menampilkan laporan
                    // akun ini tanpa kode+WA.
                    $akunPengirim = $request->user() ?? auth('admin')->user();
                    $report->user_id = $akunPengirim?->id;
                    // Hunt 22 M9: laporan dari akun demo juri ditandai
                    // is_demo — tampil berlabel DATA DEMO, dikecualikan dari
                    // statistik asli + pemicu latch demo-keluar, dan tidak
                    // dapat didukung, sama seperti laporan contoh lain.
                    if ($akunPengirim !== null && (bool) $akunPengirim->is_demo) {
                        $report->is_demo = true;
                    }
                    $report->tracking_code = $this->generateTrackingCode();
                    $report->photo_path = $photoPath;
                    $report->status = Report::STATUS_BARU;
                    // reporter_wa_hash tidak diisi di sini — hook saving di
                    // Report::boot() mengisinya otomatis dari reporter_wa.
                    $report->save();

                    break;
                } catch (UniqueConstraintViolationException $e) {
                    $pesan = $e->getMessage();

                    if ($percobaan >= 3
                        || (! str_contains($pesan, 'tracking_code') && ! str_contains($pesan, 'public_id'))
                    ) {
                        throw $e;
                    }

                    if ($report === null || ! $report->exists) {
                        $report = null;
                    }
                    // Bila $report sudah exists: perulangan berikut memakai baris itu
                    // lagi dengan tracking_code baru.
                }
            }

            ReportStatusHistory::create([
                'report_id' => $report->id,
                'status' => 'baru_masuk',
                'note' => 'Laporan diterima',
            ]);

            return $report;
        });
    }

    /** Detail laporan lewat public_id (case-sensitive, tanpa normalisasi). Kode lacak
     * rahasia tidak dipakai di sini. */
    public function show(Request $request, string $publicId)
    {
        if (! preg_match('/^[A-Za-z0-9]{16}$/', $publicId)) {
            abort(404);
        }

        $report = Report::where('public_id', $publicId)
            ->with(['category.institution', 'district', 'village', 'institution', 'aiCategory.institution', 'user:id,is_demo'])
            ->withCount('supports')
            ->firstOrFail();

        // Hunt 22 M3: sesudah latch demo-keluar menyala, detail laporan demo
        // ikut keluar (404, konsisten dengan daftar/peta/beranda).
        if ($report->isDemoEfektif() && HomeController::demoSudahKeluar()) {
            abort(404);
        }

        // Laporan yang ditolak admin tidak lagi 404 lewat tautan publik — tautan bagikan
        // WA (wa.me/?text=...) yang sudah tersebar akan rusak bila halaman ini 404.
        if ($report->status === Report::STATUS_TOLAK) {
            return view('reports.ditolak');
        }

        return view('reports.show', [
            'report' => $report,
            'statusLabels' => Report::publicStatusLabels(),
            'stages' => $report->displayStages(),
            'supportsCount' => $report->supports_count,
            // Sudah-mendukung per akun (cookie lama era tamu tetap dihormati di dalam
            // service).
            'alreadySupported' => $this->supportService->alreadySupported(
                $report,
                $request,
                ($request->user() ?? auth('admin')->user())?->id
            ),
            // Laporan dengan dukungan terbanyak (tanpa laporan ini dan tanpa laporan
            // ditolak) untuk bagian "juga didukung banyak warga" di halaman detail.
            'mostSupported' => Report::query()
                ->with(['category', 'district', 'user:id,is_demo'])
                ->withCount('supports')
                ->where('id', '!=', $report->id)
                // Laporan demo tidak ikut.
                ->bukanDemoEfektif()
                ->where('status', '!=', Report::STATUS_TOLAK)
                ->whereNotIn('status', [Report::STATUS_BARU, Report::STATUS_AI, Report::STATUS_ADMIN])
                ->orderByDesc('supports_count')
                ->orderByDesc('created_at')
                // Tiebreaker id.
                ->orderByDesc('id')
                ->take(3)
                ->get(),
        ]);
    }

    public function villages(District $district)
    {
        return response()->json(
            $district->villages()->orderBy('name')->get(['id', 'name'])
        );
    }

    /** Titik pusat kecamatan untuk marker peta — perkiraan, pusat kecamatan, bukan
     * koordinat desa/lokasi persis (jangan mengarang titik desa).
     *
     * @return array{0: float, 1: float}|null [latitude, longitude] */
    private function koordinatKecamatan(int $districtId): ?array
    {
        $district = District::find($districtId);

        if ($district === null) {
            return null;
        }

        $nama = $district->name;

        if (is_file(config_path('district-coordinates.php'))) {
            $peta = require config_path('district-coordinates.php');

            if (is_array($peta) && isset($peta[$nama]) && is_array($peta[$nama])) {
                $titik = $peta[$nama];

                // Format config data: ['latitude' => x, 'longitude' => y]; format numerik
                // [lat, lng] juga diterima.
                $lat = $titik['latitude'] ?? $titik[0] ?? null;
                $lng = $titik['longitude'] ?? $titik[1] ?? null;

                if (is_numeric($lat) && is_numeric($lng)) {
                    return [(float) $lat, (float) $lng];
                }
            }
        }

        // Config koordinat mencakup semua kecamatan; kecamatan tanpa entri mengembalikan
        // null, laporan tetap tersimpan.
        return null;
    }

    private function generateTrackingCode(): string
    {
        do {
            $code = 'LC-'.Str::upper(Str::random(8));
        } while (Report::where('tracking_code', $code)->exists());

        return $code;
    }
}
