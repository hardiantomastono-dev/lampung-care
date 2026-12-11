<?php

namespace App\Models;

use App\Support\ImmediateTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/** Pengaturan key-value dashboard admin (tabel settings), termasuk warna aksen dan
 * glass frost; nilai tidak sah jatuh ke bawaan. */
class Setting extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'key';

    protected $fillable = ['key', 'value'];

    /** Kunci warna aksen dashboard admin. */
    public const ACCENT_COLOR_KEY = 'accent_color';

    /** Kunci penanda urutan simpan warna aksen terakhir — Hunt 30
     * B-r10/C-r01 + Hunt 31 B-r03. Format baru:
     * "v2|<sesi halaman terakhir>|<nomor urut>|<generasi global>|
     * <cap waktu server ms>" — generasi + cap waktu monoton naik
     * pada SETIAP simpan yang diterima (termasuk request tanpa
     * sesi/urutan), sehingga halaman yang dibuka sebelum simpan
     * terakhir (basis generasi di akhir sesi_aksen "-g<N>") bisa
     * ditolak server bila fetch basinya mendarat belakangan.
     * Format lama "<sesi>|<nomor urut>" tetap terbaca (generasi 0). */
    public const ACCENT_URUTAN_KEY = 'accent_color_urutan';

    /** Batas masuk akal generasi aksen (Hunt 32 B32-r04/A-r03):
     * generasi naik satu per simpan yang diterima, jadi nilai di
     * atas ini hanya bisa lahir dari basis generasi kiriman
     * klien yang tak masuk akal / penanda lama yang teracuni.
     * Basis di atas generasi tersimpan diabaikan (diperlakukan
     * tanpa basis), dan penanda tersimpan di atas batas ini
     * dipulihkan ke batas ini pada simpan berikutnya — tanpa
     * sunting database manual dan tanpa float. */
    private const GENERASI_AKSEN_MAKS_WAJAR = 1_000_000_000_000;

    /** Warna aksen bawaan: hijau gelap dari desain yang disetujui. */
    public const DEFAULT_ACCENT_COLOR = '#1B4332';

    /** Kunci tingkat keburaman panel kaca (0–100). */
    public const GLASS_FROST_KEY = 'glass_frost';

    /** Glass frost bawaan: panel kaca buram penuh (100%). */
    public const DEFAULT_GLASS_FROST = 100;

    /** Blur panel kaca pada frost 100% (px) — dipakai glassBlurPx(). */
    public const GLASS_BLUR_MAX_PX = 18;

    /** Cache per-request supaya layout admin tidak query berulang. */
    protected static array $cache = [];

    /** Nilai set() yang masih di dalam transaksi (Hunt 31 B-r03):
     * key => ['id' => token, 'value' => ?string]. Nilai ini hanya
     * dipindah ke $cache sesudah commit; bila transaksi rollback,
     * dibuang dan cache lama diinvalidasi supaya request ini tidak
     * memegang nilai baru yang sebenarnya tidak tersimpan. */
    protected static array $cacheTertunda = [];

    private static int $urutanTertunda = 0;

    /** Kosongkan cache (dipakai tes; di produksi tiap request proses baru). */
    public static function flushCache(): void
    {
        static::$cache = [];
        static::$cacheTertunda = [];
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        // Nilai yang baru di-set di transaksi yang sama terbaca
        // (tanpa masuk cache permanen per-request sebelum commit).
        if (array_key_exists($key, static::$cacheTertunda)) {
            return static::$cacheTertunda[$key]['value'];
        }

        if (array_key_exists($key, static::$cache)) {
            return static::$cache[$key];
        }

        try {
            $value = static::where('key', $key)->value('value');
        } catch (QueryException) {
            // Tabel belum ada (mis. sebelum migrasi dijalankan):
            // pakai bawaan, jangan jatuhkan halaman admin.
            $value = null;
        }

        return static::$cache[$key] = $value ?? $default;
    }

    public static function set(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);

        // Hunt 31 B-r03: di dalam transaksi, cache per-request
        // JANGAN langsung memegang nilai baru — audit yang
        // melempar sesudahnya me-rollback database, dan halaman
        // error request yang sama tidak boleh menampilkan nilai
        // yang tidak jadi tersimpan. Nilai ditunda: sesudah
        // commit masuk cache, sesudah rollback dibuang +
        // cache lama diinvalidasi (dibaca ulang dari database).
        $id = ++static::$urutanTertunda;
        $sesudahCommit = function () use ($key, $id, $value) {
            if ((static::$cacheTertunda[$key]['id'] ?? null) === $id) {
                unset(static::$cacheTertunda[$key]);
                static::$cache[$key] = $value;
            }
        };
        $sesudahRollback = function () use ($key, $id) {
            if ((static::$cacheTertunda[$key]['id'] ?? null) === $id) {
                unset(static::$cacheTertunda[$key], static::$cache[$key]);
            }
        };

        // Hunt 32 B32-r02: jalur produksi SQLite berjalan di
        // ImmediateTransaction (BEGIN IMMEDIATE mentah) yang
        // TIDAK menaikkan transactionLevel() — deteksi level saja
        // membuat cache tertunda tidak pernah aktif di SQLite.
        // Daftarkan ke bingkai transaksi mentah bila ada; bila
        // tidak, transaksi Laravel biasa (MySQL / DB::transaction
        // / run() yang bergabung ke transaksi luar) memakai
        // afterCommit/afterRollBack. Di luar transaksi apa pun,
        // nilai langsung masuk cache seperti semula.
        static::$cacheTertunda[$key] = ['id' => $id, 'value' => $value];
        if (ImmediateTransaction::daftarkanSetelahTransaksi($sesudahCommit, $sesudahRollback)) {
            return;
        }

        $koneksi = static::query()->getConnection();
        if ($koneksi->transactionLevel() === 0) {
            unset(static::$cacheTertunda[$key]);
            static::$cache[$key] = $value;

            return;
        }

        $koneksi->afterCommit($sesudahCommit);
        $koneksi->afterRollBack($sesudahRollback);
    }

    /** Kunci latch "demo sudah keluar" (Hunt 22 M2): sekali menyala, data demo
     * tidak pernah kembali ke permukaan publik walau laporan pemicunya
     * disembunyikan/dikembalikan/dihapus. */
    public const DEMO_SUDAH_KELUAR_KEY = 'demo_sudah_keluar';

    /** Apakah latch demo-keluar menyala? Dibaca langsung dari tabel (melewati
     * cache per-request) supaya nilai basi antar-proses/tes tidak menghidupkan
     * atau mematikan latch diam-diam. Tabel belum ada = belum menyala. */
    public static function demoLatchMenyala(): bool
    {
        try {
            return static::where('key', static::DEMO_SUDAH_KELUAR_KEY)->value('value') === '1';
        } catch (QueryException) {
            return false;
        }
    }

    /** Nyalakan latch demo-keluar (sekali jalan; tidak ada jalur aplikasi yang
     * mematikannya). Kegagalan tulis (tabel belum ada) tidak menjatuhkan
     * halaman — pemicu query hidup di HomeController tetap berlaku. */
    public static function nyalakanDemoLatch(): void
    {
        try {
            static::set(static::DEMO_SUDAH_KELUAR_KEY, '1');
        } catch (QueryException) {
            // Tabel settings belum ada (sebelum migrasi): latch ditulis pada
            // pemeriksaan berikutnya sesudah migrasi berjalan.
        }
    }

    /** Matikan latch — HANYA untuk tes/reset manual pengelola; tidak dipanggil
     * jalur aplikasi mana pun. RefreshDatabase juga membersihkannya. */
    public static function resetDemoLatch(): void
    {
        try {
            static::where('key', static::DEMO_SUDAH_KELUAR_KEY)->delete();
        } catch (QueryException) {
            // Tabel belum ada: tidak ada yang perlu direset.
        }
        unset(static::$cache[static::DEMO_SUDAH_KELUAR_KEY], static::$cacheTertunda[static::DEMO_SUDAH_KELUAR_KEY]);
    }

    /** Urai penanda urutan aksen (format v2 maupun lama).
     *
     * @return array{sesi: ?string, urutan: ?int, generasi: int, cap_ms: int} */
    private static function uraiPenandaAksen(?string $penanda): array
    {
        $penanda = (string) $penanda;
        if (str_starts_with($penanda, 'v2|')) {
            $bagian = explode('|', $penanda);
            // v2|sesi|urutan|generasi|cap_ms (sesi tidak memuat '|':
            // regex sesi_aksen controller hanya [A-Za-z0-9_-]).
            return [
                'sesi' => ($bagian[1] ?? '') !== '' ? $bagian[1] : null,
                'urutan' => isset($bagian[2]) && is_numeric($bagian[2]) ? (int) $bagian[2] : null,
                'generasi' => isset($bagian[3]) && is_numeric($bagian[3]) ? max(0, (int) $bagian[3]) : 0,
                'cap_ms' => isset($bagian[4]) && is_numeric($bagian[4]) ? max(0, (int) $bagian[4]) : 0,
            ];
        }

        [$sesi, $urutan] = array_pad(explode('|', $penanda, 2), 2, null);

        return [
            'sesi' => $sesi !== null && $sesi !== '' ? $sesi : null,
            'urutan' => is_numeric($urutan) ? (int) $urutan : null,
            'generasi' => 0,
            'cap_ms' => 0,
        ];
    }

    /** Generasi global simpan aksen saat ini — dicetak halaman
     * Pengaturan sebagai basis "-g<N>" di akhir sesi_aksen
     * (Hunt 31 B-r03). Dibaca langsung dari tabel (melewati cache
     * per-request) supaya basis halaman tidak basi. */
    public static function generasiAksen(): int
    {
        try {
            $penanda = static::where('key', static::ACCENT_URUTAN_KEY)->value('value');
        } catch (QueryException) {
            return 0;
        }

        return static::uraiPenandaAksen(is_string($penanda) ? $penanda : null)['generasi'];
    }

    /** Simpan warna aksen dengan penjaga urutan per sesi halaman
     * (Hunt 30 B-r10/C-r01) + penanda global monoton (Hunt 31
     * B-r03). WAJIB dipanggil di dalam transaksi
     * (ImmediateTransaction di controller) supaya baca-penanda +
     * tulis warna atomik terhadap request bersamaan; baris
     * dikunci lockForUpdate untuk MySQL/MariaDB.
     *
     * Setiap simpan yang DITERIMA menaikkan generasi global +
     * cap waktu server (monoton, tidak mundur walau jam server
     * mundur) — termasuk request tanpa sesi/urutan (form lama)
     * dan sesi halaman lain. Halaman Pengaturan mencetak basis
     * generasi saat halaman dibuka di akhir sesi_aksen
     * ("<acak>-g<N>"): fetch dari halaman yang basisnya lebih
     * tua dari generasi tersimpan DAN bukan sesi penyimpan
     * terakhir ditolak (409 + warna aktif), jadi klik basi
     * lintas tab/muat-ulang tidak menimpa simpan yang lebih
     * baru. Klik berikutnya dari sesi penyimpan terakhir tetap
     * diterima lewat nomor urutnya. Request tanpa basis
     * (form/sesi lama) tetap diterima seperti Hunt 30 — server
     * tidak bisa membedakan klik sadar dari fetch basi tanpa
     * basis — tetapi tetap menggerakkan penanda global,
     * sehingga fetch ber-basis yang lebih tua sesudahnya
     * tertolak. Warna sama persis dengan yang aktif selalu
     * idempoten (diterima, tanpa audit, penanda tidak bergerak).
     *
     * @return array{diterima: bool, warna_aktif: string, audit: bool} */
    public static function simpanWarnaAksen(string $warna, ?string $sesi, ?int $urutan): array
    {
        $warna = strtoupper($warna);

        // Pisahkan basis generasi dari sesi halaman bila ada.
        // Hunt 32 B32-r04: digit basis dibatasi sebelum (int) —
        // basis 60 digit menjenuhkan (int) ke PHP_INT_MAX lalu
        // generasi+1 menjadi float yang meracuni penanda.
        // Basis lebih dari 18 digit pasti tak masuk akal
        // (generasi sah dicetak server dan naik satu per
        // simpan) — abaikan basisnya, sesi tetap dipakai.
        $sesiDasar = $sesi !== null && $sesi !== '' ? $sesi : null;
        $basisGenerasi = null;
        if ($sesiDasar !== null && preg_match('/^(.*)-g(\d+)$/', $sesiDasar, $m)) {
            $sesiDasar = $m[1] !== '' ? $m[1] : null;
            $digitBasis = ltrim($m[2], '0');
            $basisGenerasi = strlen($digitBasis) <= 18
                ? (int) ($digitBasis === '' ? '0' : $digitBasis)
                : null;
        }

        // Pastikan kedua baris ada supaya bisa dikunci dibaca
        // segar (melewati cache per-request yang bisa basi).
        static::query()->insertOrIgnore([
            ['key' => static::ACCENT_COLOR_KEY, 'value' => null],
            ['key' => static::ACCENT_URUTAN_KEY, 'value' => null],
        ]);
        $baris = static::query()
            ->whereIn('key', [static::ACCENT_COLOR_KEY, static::ACCENT_URUTAN_KEY])
            ->lockForUpdate()
            ->pluck('value', 'key');

        $aktifMentah = $baris[static::ACCENT_COLOR_KEY] ?? null;
        $warnaAktif = is_string($aktifMentah) && preg_match('/^#[0-9a-fA-F]{6}$/', $aktifMentah)
            ? strtoupper($aktifMentah)
            : static::DEFAULT_ACCENT_COLOR;

        $penanda = static::uraiPenandaAksen(
            is_string($baris[static::ACCENT_URUTAN_KEY] ?? null) ? $baris[static::ACCENT_URUTAN_KEY] : null
        );

        // Hunt 32 B32-r04/A-r03: basis generasi dicetak server
        // saat halaman dibuka dan generasi hanya naik, jadi
        // basis DI ATAS generasi tersimpan mustahil sah —
        // perlakukan sebagai tanpa basis (seperti form lama),
        // jangan biarkan ia menggerakkan penanda global.
        if ($basisGenerasi !== null && $basisGenerasi > $penanda['generasi']) {
            $basisGenerasi = null;
        }

        // Hunt 32 B32-r03: warna sama persis dengan yang aktif
        // SELALU idempoten sungguhan — segar maupun basi:
        // diterima, tanpa audit, generasi/penanda tidak
        // bergerak, tab lain tidak ikut basi. (Sebelumnya hanya
        // cabang basi yang idempoten; simpan segar berwarna
        // sama menaikkan generasi + menulis audit perubahan
        // yang tidak ada.)
        if ($warna === $warnaAktif) {
            return ['diterima' => true, 'warna_aktif' => $warnaAktif, 'audit' => false];
        }

        $sesiSama = $sesiDasar !== null && $penanda['sesi'] === $sesiDasar;

        // Basi sesesi sama (Hunt 30): urutan tidak lebih baru dari
        // yang sudah commit dari halaman yang sama.
        $basiSesesi = $sesiSama && $urutan !== null && $penanda['urutan'] !== null
            && $urutan <= $penanda['urutan'];
        // Basi lintas tab/muat-ulang (Hunt 31): halaman dibuka
        // sebelum simpan terakhir dan bukan penyimpan terakhir.
        $basiLintasSesi = $basisGenerasi !== null && ! $sesiSama
            && $basisGenerasi < $penanda['generasi'];

        if ($basiSesesi || $basiLintasSesi) {
            // Warna sama persis sudah diterima idempoten di atas;
            // yang sampai sini pasti warna berbeda yang basi.
            return [
                'diterima' => false,
                'warna_aktif' => $warnaAktif,
                'audit' => false,
            ];
        }

        // Diterima: gerakkan penanda global monoton. Urutan
        // tersimpan dipertahankan bila request tanpa urutan dari
        // sesi penyimpan terakhir, supaya klik basi sesesi itu
        // tetap tertolak sesudahnya.
        // Hunt 32 B32-r04: generasi baru selalu int wajar.
        // Penanda lama yang teracuni (generasi di atas batas
        // wajar, mis. float 9.22E+18 dari basis raksasa)
        // dipulihkan ke batas wajar pada simpan ini; simpan
        // berikutnya naik monoton lagi dari sana. Basis yang
        // sah tidak pernah di atas generasi tersimpan (sudah
        // disaring di atas), jadi max() tidak lagi bisa
        // melahirkan float.
        $generasiBaru = $penanda['generasi'] > static::GENERASI_AKSEN_MAKS_WAJAR
            ? static::GENERASI_AKSEN_MAKS_WAJAR
            : max($penanda['generasi'], $basisGenerasi ?? 0) + 1;
        $capBaru = max(
            (int) floor(microtime(true) * 1000),
            min($penanda['cap_ms'], PHP_INT_MAX - 1) + 1
        );
        $urutanBaru = $urutan ?? ($sesiSama ? ($penanda['urutan'] ?? 0) : 0);
        static::set(static::ACCENT_URUTAN_KEY, implode('|', [
            'v2', $sesiDasar ?? '', $urutanBaru, $generasiBaru, $capBaru,
        ]));
        static::set(static::ACCENT_COLOR_KEY, $warna);

        return ['diterima' => true, 'warna_aktif' => $warna, 'audit' => true];
    }

    /** Warna aksen aktif (tersimpan, atau hijau gelap bawaan). */
    public static function accentColor(): string
    {
        $value = static::get(static::ACCENT_COLOR_KEY, static::DEFAULT_ACCENT_COLOR);

        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value)
            ? strtoupper($value)
            : static::DEFAULT_ACCENT_COLOR;
    }

    /** Tingkat keburaman panel kaca (0–100). Nilai tersimpan yang tidak sah (bukan
     * integer 0–100) jatuh ke bawaan 100. */
    public static function glassFrost(): int
    {
        $value = static::get(static::GLASS_FROST_KEY, (string) static::DEFAULT_GLASS_FROST);

        if (! is_string($value) || ! preg_match('/^-?\d+$/', $value)) {
            return static::DEFAULT_GLASS_FROST;
        }

        return max(0, min(100, (int) $value));
    }

    /** Blur panel kaca (px) dari glass frost: 0% = 0px, 100% = 18px. */
    public static function glassBlurPx(): int
    {
        return (int) round(static::GLASS_BLUR_MAX_PX * static::glassFrost() / 100);
    }

    /** Varian terang warna aksen (pengganti --lc-gold-bright): aksen dicampur 45% ke
     * arah putih, supaya gradasi aksen di dashboard tetap senada saat aksen diubah. */
    public static function accentColorBright(): string
    {
        $hex = static::accentColor();

        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        $mix = fn (int $c): int => (int) round($c + (255 - $c) * 0.45);

        return sprintf('#%02X%02X%02X', $mix($r), $mix($g), $mix($b));
    }

    /** Luminansi relatif WCAG (0–1) sebuah hex #RRGGBB. Dipakai untuk memutuskan
     * apakah aksen cukup gelap untuk teks putih. */
    public static function accentLuminance(string $hex): float
    {
        $lin = function (int $c): float {
            $s = $c / 255;

            return $s <= 0.03928 ? $s / 12.92 : pow(($s + 0.055) / 1.055, 2.4);
        };

        $r = $lin(hexdec(substr($hex, 1, 2)));
        $g = $lin(hexdec(substr($hex, 3, 2)));
        $b = $lin(hexdec(substr($hex, 5, 2)));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** Warna permukaan aksen: aksen apa adanya bila cukup gelap untuk teks putih
     * (luminansi ≤ 0,18); bila terlalu terang, digelapkan supaya teks putih tetap
     * terbaca. */
    public static function accentColorSurface(): string
    {
        $hex = static::accentColor();

        if (static::accentLuminance($hex) > 0.18) {
            $r = hexdec(substr($hex, 1, 2));
            $g = hexdec(substr($hex, 3, 2));
            $b = hexdec(substr($hex, 5, 2));

            $mix = fn (int $c): int => (int) round($c * 0.55);

            return sprintf('#%02X%02X%02X', $mix($r), $mix($g), $mix($b));
        }

        return $hex;
    }

    /** Varian gelap permukaan aksen (pengganti --lc-green-deep): permukaan dicampur
     * 35% ke arah hitam. Aksen bawaan #1B4332 mengembalikan persis #0F2E22 (palet
     * bawaan) supaya tampilan default tidak berubah. */
    public static function accentColorDeep(): string
    {
        if (strtoupper(static::accentColor()) === static::DEFAULT_ACCENT_COLOR) {
            return '#0F2E22';
        }

        $hex = static::accentColorSurface();

        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        $mix = fn (int $c): int => (int) round($c * 0.65);

        return sprintf('#%02X%02X%02X', $mix($r), $mix($g), $mix($b));
    }

    /** Varian terang permukaan aksen (pengganti --lc-green-bright): permukaan
     * dicampur 30% ke arah putih. Aksen bawaan #1B4332 mengembalikan persis #2D6A4F
     * (palet bawaan) supaya tampilan default tidak berubah. */
    public static function accentColorLight(): string
    {
        if (strtoupper(static::accentColor()) === static::DEFAULT_ACCENT_COLOR) {
            return '#2D6A4F';
        }

        $hex = static::accentColorSurface();

        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        $mix = fn (int $c): int => (int) round($c + (255 - $c) * 0.30);

        return sprintf('#%02X%02X%02X', $mix($r), $mix($g), $mix($b));
    }

    /** Warna teks di atas warna aksen (pengganti --lc-gold-on): putih bila aksen
     * gelap, hijau-tua bila aksen terang (luminansi > 0,18) — dipakai tombol utama
     * aksen supaya kontrasnya tetap terbaca. */
    public static function accentColorOn(): string
    {
        return static::accentLuminance(static::accentColor()) > 0.18 ? '#16281F' : '#FFFFFF';
    }

    /** Preset warna aksen yang ditawarkan di halaman Pengaturan (demo). */
    public static function accentPresets(): array
    {
        return [
            ['label' => 'Hijau gelap', 'value' => '#1B4332', 'kelas' => 'sw--hijau'],
            ['label' => 'Magenta', 'value' => '#C2185B', 'kelas' => 'sw--magenta'],
            ['label' => 'Oranye', 'value' => '#E67E22', 'kelas' => 'sw--oranye'],
            ['label' => 'Teal', 'value' => '#2E8B74', 'kelas' => 'sw--teal'],
            ['label' => 'Biru', 'value' => '#2563EB', 'kelas' => 'sw--biru'],
            ['label' => 'Emas', 'value' => '#C9A227', 'kelas' => 'sw--emas'],
            ['label' => 'Ungu', 'value' => '#7C3AED', 'kelas' => 'sw--ungu'],
        ];
    }
}
