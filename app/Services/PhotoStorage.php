<?php

namespace App\Services;

use App\Models\Report;
use App\Models\Story;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Foto bersih untuk form laporan + ganti foto admin: encode ulang GD (EXIF/GPS +
 * byte tempelan polyglot hilang), rotasi EXIF ke piksel, nama hash acak + ekstensi
 * dari isi gambar. */
class PhotoStorage
{
    /** Penanda migrasi foto lama (disk public → privat) sudah jalan.
     * Hunt 29 A-r01/B-r01: v2 — migrasi kini ikut memindah foto CERITA
     * lama (v1 hanya laporan), jadi instalasi yang sudah berpenanda v1
     * menjalankan migrasi sekali lagi; instalasi segar langsung v2. */
    public const PENANDA_MIGRASI_PRIVAT = '.migrasi-foto-privat-v2';

    /** Hunt 31 SEDANG1 (A-S1/B-S1): cap percobaan migrasi otomatis
     * terakhir yang GAGAL (JSON {ts, ttl, ...} di disk privat).
     * Selama cap belum lewat TTL-nya, migrasi otomatis TIDAK
     * memindai ulang — satu path tak-aman yang butuh tangan manusia
     * dulu membuat pindai penuh + log peringatan jalan di SETIAP
     * request web selamanya. Penanda v2 tetap TIDAK ditulis selama
     * ada kegagalan (URL lama tidak dinyatakan mati); perintah
     * manual foto:pindah-privat tidak kena throttle dan tetap
     * melaporkan kegagalan apa adanya. */
    public const CAP_PERCOBAAN_MIGRASI = '.migrasi-foto-privat-percobaan-terakhir';

    /** TTL throttle migrasi otomatis bila kegagalannya hanya path
     * tak-aman (butuh manusia): coba lagi paling cepat 1 jam. */
    private const TTL_CAP_TAK_AMAN_DETIK = 3600;

    /** TTL throttle bila ada kegagalan yang bisa sembuh sendiri
     * (salin/hapus publik gagal, DB/storage belum siap): jauh lebih
     * pendek supaya pemulihan tidak menunggu 1 jam, tetapi tetap
     * bukan pindai+log di setiap request. */
    private const TTL_CAP_SEMENTARA_DETIK = 300;

    /** Sentinel placeholder HANYA di path kanonisnya (Hunt 31
     * A-r01/B-r05): 'placeholder.jpg' di akar dan
     * 'reports|stories/placeholder.jpg'. File bernama sama di
     * subfolder (reports/sub/placeholder.jpg) adalah file BIASA —
     * ikut dimigrasi/dibersihkan, bukan dilewati selamanya sampai
     * URL publiknya hidup permanen tanpa sinyal. $path harus sudah
     * ternormalisasi (normalisasiPathFoto). */
    public static function pathPlaceholderSentinel(string $path): bool
    {
        return in_array($path, ['placeholder.jpg', 'reports/placeholder.jpg', 'stories/placeholder.jpg'], true);
    }

    /** Gerbang prefix path foto (Hunt 32 A-r01/B32-r12): path
     * tercatat hanya boleh menjangkau folder jenisnya sendiri —
     * laporan 'reports/', cerita 'stories/', hapus() juga
     * 'avatars/' (foto profil staf yang sah dihapus pemiliknya).
     * Path anomali warisan/impor di luar itu (avatar staf tercatat
     * di laporan, foto laporan tercatat di cerita, penanda/cap
     * migrasi di akar disk, varian backslash/pemisah ganda yang
     * ternormalisasi ke sana) TIDAK boleh tersaji lewat route foto
     * maupun terhapus lewat hapus(). Satu definisi dengan
     * pathFotoLaporanAman() migrasi (reports|stories, tanpa
     * traversal, tanpa karakter kontrol), diperumum per folder. */
    public static function pathFotoAmanUntuk(?string $path, string|array $folder): bool
    {
        if (! is_string($path)) {
            return false;
        }

        $path = self::normalisasiPathFoto($path);

        if ($path === '' || self::pathPlaceholderSentinel($path)
            || in_array($path, [self::PENANDA_MIGRASI_PRIVAT, self::CAP_PERCOBAAN_MIGRASI, '.migrasi-foto-privat.lock'], true)
            || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return false;
        }

        $segmen = explode('/', $path);

        if (count($segmen) < 2 || ! in_array($segmen[0], (array) $folder, true)) {
            return false;
        }

        foreach ($segmen as $s) {
            if ($s === '' || $s === '.' || $s === '..') {
                return false;
            }
        }

        return true;
    }

    /** Keadaan berkas foto tercatat, TIGA keadaan — satu definisi
     * untuk laporan + cerita (Hunt 31 C-r06, Hunt 32 B32-r10 +
     * C-r03):
     * - 'ada': terbukti ada di disk privat 'foto' ATAU 'public'
     *   lama — kedua disk diperiksa TERPISAH, jadi gangguan satu
     *   disk tidak menyembunyikan salinan disk lain yang masih
     *   terbaca (route foto pun menyajikan dari disk mana pun);
     * - 'hilang': path tidak tercatat/sentinel/di luar folder
     *   jenisnya (gerbang prefix A-r01), atau tidak ditemukan di
     *   kedua disk tanpa gangguan;
     * - 'tidak_diketahui': tidak ada yang terbukti ada dan
     *   minimal satu disk melempar (gangguan storage) — permukaan
     *   render tidak boleh mengklaim ada maupun hilang.
     * Log gangguan di-ratelimit per disk+jenis (bukan per
     * laporan/cerita per render). */
    public static function keadaanFotoTercatat(?string $path, string $folder): string
    {
        if (! self::pathFotoAmanUntuk($path, $folder)) {
            return 'hilang';
        }

        $path = self::normalisasiPathFoto((string) $path);
        $gangguan = false;

        foreach (['foto', 'public'] as $namaDisk) {
            try {
                if (Storage::disk($namaDisk)->exists($path)) {
                    return 'ada';
                }
            } catch (\Throwable $e) {
                $gangguan = true;
                self::catatGangguanStorageFoto($namaDisk, $e);
            }
        }

        return $gangguan ? 'tidak_diketahui' : 'hilang';
    }

    /** Log gangguan storage foto maks. sekali per 5 menit per
     * disk+jenis kegagalan (Hunt 32 B32-r10) — daftar berisi
     * banyak cerita/laporan tidak menulis satu baris per baris
     * data per render. Cache::add atomik antar-request; bila
     * cache ikut gangguan, dedup statis per proses jadi cadangan
     * dan log tetap tidak meledak dalam satu render. */
    private static array $logGangguanFotoTerakhir = [];

    private static function catatGangguanStorageFoto(string $namaDisk, \Throwable $e): void
    {
        $kunci = 'foto-storage-gangguan-log:'.$namaDisk.':'.class_basename($e);

        try {
            if (! Cache::add($kunci, true, 300)) {
                return;
            }
        } catch (\Throwable) {
            $sekarang = time();
            if (($sekarang - (self::$logGangguanFotoTerakhir[$kunci] ?? 0)) < 300) {
                return;
            }
            self::$logGangguanFotoTerakhir[$kunci] = $sekarang;
        }

        Log::warning('PhotoStorage: storage tidak terbaca saat memeriksa foto (keadaan foto tidak diketahui).', [
            'disk' => $namaDisk,
            'jenis' => class_basename($e),
        ]);
    }

    /** Validasi isi lalu simpan gambar bersih; return path relatif atau null. Foto
     * laporan + cerita ke disk privat 'foto' (keluar hanya lewat route
     * bergerbang status/terbit). */
    public function storeCleanPhoto(UploadedFile $photo, bool $untukLaporan = true): ?string
    {
        $info = $this->periksaGambar($photo);

        if ($info === null) {
            return null;
        }

        [$width, $height, $ekstensi] = $info;

        $gambar = $this->muatGambar($photo, $ekstensi);

        if ($gambar === false) {
            return null;
        }

        $isi = $this->encodeUlang($gambar, $ekstensi);

        if ($isi === null) {
            return null;
        }

        $path = ($untukLaporan ? 'reports/' : 'stories/').Str::random(40).'.'.$ekstensi;

        return Storage::disk('foto')->put($path, $isi) ? $path : null;
    }

    /** Foto profil admin: validasi isi + encode ulang GD yang SAMA dengan foto
     * laporan (periksaGambar/muatGambar/ encodeUlang — EXIF hilang, polyglot
     * hilang, batas dimensi sama), disimpan di disk privat 'foto' folder avatars/. */
    public function storeCleanProfilePhoto(UploadedFile $photo): ?string
    {
        $info = $this->periksaGambar($photo);

        if ($info === null) {
            return null;
        }

        [, , $ekstensi] = $info;

        $gambar = $this->muatGambar($photo, $ekstensi);

        if ($gambar === false) {
            return null;
        }

        $isi = $this->encodeUlang($gambar, $ekstensi);

        if ($isi === null) {
            return null;
        }

        $path = 'avatars/'.Str::random(40).'.'.$ekstensi;

        return Storage::disk('foto')->put($path, $isi) ? $path : null;
    }

    /** Apakah file foto laporan ada — di disk privat 'foto', atau (masa transisi)
     * masih di disk 'public' lama sebelum migrasi otomatis memindahkannya. */
    public function adaFotoLaporan(?string $path): bool
    {
        // Hunt 31 B-r09: satu normalisasi yang sama dengan migrasi +
        // pembaca path lain (spasi tepi/backslash/pemisah ganda).
        // Hunt 32 A-r01: gerbang prefix juga — helper ini hanya
        // menjawab foto LAPORAN (reports/), bukan file folder lain.
        if (! self::pathFotoAmanUntuk($path, 'reports')) {
            return false;
        }

        $path = self::normalisasiPathFoto((string) $path);

        return Storage::disk('foto')->exists($path)
            || Storage::disk('public')->exists($path);
    }

    /** Hapus satu file foto dari KEDUA disk (privat 'foto' + public lama/cerita).
     * Sentinel/kosong diabaikan. File yang ADA tapi gagal dihapus dicatat warning —
     * bukan gagal diam-diam. */
    public function hapus(?string $path): void
    {
        // Hunt 31 B-r09: normalisasi yang sama dengan migrasi —
        // path tercatat tak rapi (' reports//x.jpg ', backslash)
        // dulu tidak terhapus dan jadi yatim sampai sweeper jalan.
        // Sentinel kanonis tidak pernah dihapus; placeholder.jpg di
        // subfolder adalah file biasa dan ikut dihapus (A-r01).
        $path = is_string($path) ? self::normalisasiPathFoto($path) : '';

        if ($path === '' || self::pathPlaceholderSentinel($path)) {
            return;
        }

        // Hunt 32 A-r01: hapus() hanya menjangkau folder foto yang
        // sah (reports|stories|avatars) — path anomali warisan di
        // luar itu, termasuk penanda/cap migrasi di akar disk dan
        // traversal '..', tidak pernah terhapus lewat jalur ini
        // (menghapus cap akan membatalkan throttle migrasi).
        if (! self::pathFotoAmanUntuk($path, ['reports', 'stories', 'avatars'])) {
            Log::warning('PhotoStorage: hapus foto ditolak — path tercatat di luar folder foto yang sah.', [
                'path' => $path,
            ]);

            return;
        }

        foreach (['foto', 'public'] as $namaDisk) {
            $disk = Storage::disk($namaDisk);

            if ($disk->exists($path) && ! $disk->delete($path)) {
                Log::warning('PhotoStorage: gagal menghapus file foto — file mungkin yatim di storage.', [
                    'path' => $path,
                    'disk' => $namaDisk,
                ]);
            }
        }
    }

    /** Pindahkan SATU foto lama (laporan/cerita) dari disk 'public' ke disk
     * privat 'foto', supaya URL lama /storage/... mati. Bila salinan privat
     * sudah ada, salinan publik dihapus (yang privat kanonis). Salinan
     * publik TIDAK PERNAH dihapus sebelum salinan privat terbukti ada —
     * path bersama yang masih dirujuk laporan/cerita yang belum pindah
     * (salin gagal) tetap utuh di publik dan migrasi dicoba lagi.
     * $janganHapusPublik: salin saja, biarkan publik (pemanggil khusus). */
    public function pindahkanKePrivat(?string $path, bool $janganHapusPublik = false): bool
    {
        // Hunt 30 A-r06/B-r08 + B-r07: samakan normalisasi dengan
        // pembaca path (trim spasi tepi, backslash, pemisah ganda,
        // awalan '/' dan segmen './') supaya path rujukan lama yang
        // penulisannya tak rapi tetap terjangkau migrasi.
        $path = is_string($path) ? self::normalisasiPathFoto($path) : '';

        if ($path === '' || self::pathPlaceholderSentinel($path)
            || ! $this->pathFotoLaporanAman($path)) {
            return false;
        }

        $privat = Storage::disk('foto');
        $publik = Storage::disk('public');

        if (! $publik->exists($path)) {
            return $privat->exists($path);
        }

        if (! $privat->exists($path)) {
            $isi = $publik->get($path);

            if (! is_string($isi) || ! $privat->put($path, $isi)) {
                Log::warning('PhotoStorage: gagal memindahkan foto lama ke disk privat (H20-r06).', [
                    'path' => $path,
                ]);

                return false;
            }
        }

        if (! $janganHapusPublik && ! $publik->delete($path)) {
            Log::warning('PhotoStorage: foto lama sudah di disk privat tapi salinan publik gagal dihapus — URL lama masih hidup (H20-r06).', [
                'path' => $path,
            ]);

            return false;
        }

        return true;
    }

    /** Pindahkan SEMUA foto lama dari disk 'public' ke privat (Hunt 29
     * A-r01/B-r01): file yang dirujuk reports.photo_path DAN
     * stories.photo_path, plus file yatim di public/reports/ +
     * public/stories/ (URL lama laporan/cerita terhapus pun harus mati).
     * Idempoten: path yang sudah hanya di privat dilewati. Path yang
     * dirujuk laporan sekaligus cerita dipindah sekali — salinan publik
     * hanya dihapus sesudah salinan privat ada, jadi rujukan yang belum
     * pindah tidak pernah kehilangan file.
     *
     * Hunt 30 B-S2: path tercatat yang berkasnya hilang di KEDUA disk
     * BUKAN kegagalan migrasi (tidak ada URL publik yang perlu
     * dimatikan) — dihitung 'hilang' + log peringatan sekali per path
     * pada jalan ini, dan tidak menahan penanda v2 (sebelumnya satu
     * berkas hilang membuat pindai penuh jalan di setiap request web
     * selamanya). Yang menahan penanda hanya kegagalan sungguhan:
     * gagal menyalin/menghapus publik, atau path rujukan tak-aman
     * (Hunt 30 A-r06/B-r08 — di luar reports|stories atau traversal;
     * dulu dilewati diam-diam dan penanda tetap tertulis sehingga URL
     * lama bisa hidup permanen tanpa sinyal).
     *
     * Hunt 31 SEDANG1: kegagalan dipisah dua kelas untuk throttle
     * migrasi otomatis — 'gagal_tak_aman' (path tak-aman, butuh
     * tangan manusia) vs 'gagal_sementara' (salin/hapus publik
     * gagal, bisa sembuh sendiri). Rincian kelas itu diisi ke
     * $rincian bila pemanggil memintanya; bentuk return utama
     * {dipindah, gagal, hilang} tidak berubah (perintah manual +
     * tes lama). Log per path tak-aman didedup dalam satu jalan:
     * path sama yang dirujuk banyak baris hanya satu baris log.
     * Hunt 32 B32-r07: hitungan gagal/gagal_tak_aman juga per path
     * UNIK — path tak-aman yang sama dirujuk banyak baris dan/atau
     * muncul lagi sebagai yatim publik dihitung sekali, supaya
     * angka gagal di cap/log perintah manual tidak melebih-lebihkan
     * jumlah path bermasalah. */
    public function pindahkanSemuaFotoKePrivat(?array &$rincian = null): array
    {
        $kandidat = [];
        $gagal = 0;
        $gagalTakAman = 0;
        $gagalSementara = 0;
        $logTakAmanTercatat = [];

        $dirujuk = collect()
            ->merge(Report::query()->pluck('photo_path'))
            ->merge(Story::query()->pluck('photo_path'))
            ->all();

        foreach ($dirujuk as $pathMentah) {
            if (! is_string($pathMentah)) {
                continue;
            }

            $path = self::normalisasiPathFoto($pathMentah);

            if ($path === '' || self::pathPlaceholderSentinel($path)) {
                continue;
            }

            if (! $this->pathFotoLaporanAman($path)) {
                // Hunt 31 SEDANG1 + Hunt 32 B32-r07: dedup log DAN
                // hitungan gagal per path dalam satu jalan — path
                // tak-aman yang sama dirujuk banyak baris tidak
                // menulis log berulang dan tidak dihitung berkali-kali.
                if (! isset($logTakAmanTercatat[$path])) {
                    $logTakAmanTercatat[$path] = true;
                    $gagal++;
                    $gagalTakAman++;
                    Log::warning('PhotoStorage: path foto tercatat tak-aman untuk migrasi privat (di luar reports/stories atau traversal) — penanda migrasi ditahan sampai path ini ditangani manual (Hunt 30 A-r06/B-r08).', [
                        'path' => $pathMentah,
                    ]);
                }

                continue;
            }

            $kandidat[] = $path;
        }

        // File yatim di folder reports + stories publik (laporan/cerita
        // sudah terhapus / rollback lama): ikut dipindah supaya URL
        // lamanya mati; sweeper foto:bersihkan-yatim yang
        // membersihkannya nanti. placeholder.jpg sentinel bersama,
        // tidak pernah dipindah/dihapus. Hunt 30 A-r06/B-r08: pindai
        // REKURSIF (allFiles) — yatim di subfolder dulu tidak pernah
        // terjangkau dan URL lamanya hidup permanen. Hunt 31
        // A-r01/B-r05: sentinel hanya path kanonis
        // reports|stories/placeholder.jpg — placeholder.jpg di
        // subfolder adalah file biasa dan ikut dipindah.
        foreach (['reports', 'stories'] as $folder) {
            foreach (Storage::disk('public')->allFiles($folder) as $path) {
                if (self::pathPlaceholderSentinel($path)) {
                    continue;
                }

                if (! $this->pathFotoLaporanAman($path)) {
                    // Hunt 32 B32-r07: yatim yang path-nya sudah
                    // terhitung dari rujukan baris tidak dihitung lagi.
                    if (! isset($logTakAmanTercatat[$path])) {
                        $logTakAmanTercatat[$path] = true;
                        $gagal++;
                        $gagalTakAman++;
                        Log::warning('PhotoStorage: file yatim publik tak-aman untuk migrasi privat — penanda migrasi ditahan sampai file ini ditangani manual (Hunt 30 A-r06/B-r08).', [
                            'path' => $path,
                        ]);
                    }

                    continue;
                }

                $kandidat[] = $path;
            }
        }

        $dipindah = 0;
        $hilang = 0;

        foreach (array_unique($kandidat) as $path) {
            $adaDiPublik = Storage::disk('public')->exists($path);
            $adaDiPrivat = Storage::disk('foto')->exists($path);

            if (! $adaDiPublik && ! $adaDiPrivat) {
                // Hunt 30 B-S2: berkas tercatat hilang di kedua disk —
                // bukan kegagalan, tidak menahan penanda. Log sekali
                // per path pada jalan ini; sesudah penanda tertulis
                // migrasi otomatis tidak mengulang pindai/log ini.
                $hilang++;
                Log::warning('PhotoStorage: foto tercatat tetapi berkas tidak ditemukan di disk privat maupun publik — dilewati, bukan kegagalan migrasi (Hunt 30 B-S2).', [
                    'path' => $path,
                ]);

                continue;
            }

            if ($this->pindahkanKePrivat($path)) {
                if ($adaDiPublik) {
                    $dipindah++;
                }
            } else {
                // Path kandidat sudah lolos pemeriksaan keamanan,
                // jadi kegagalan di sini = salin/hapus publik gagal
                // — kelas bisa-sembuh-sendiri (Hunt 31 SEDANG1).
                $gagal++;
                $gagalSementara++;
            }
        }

        $rincian = [
            'gagal_tak_aman' => $gagalTakAman,
            'gagal_sementara' => $gagalSementara,
        ];

        return ['dipindah' => $dipindah, 'gagal' => $gagal, 'hilang' => $hilang];
    }

    /** Nama lama (sebelum Hunt 29 migrasi ikut cerita) — alias supaya
     * pemanggil lama tidak pecah. */
    public function pindahkanSemuaFotoLaporanKePrivat(): array
    {
        return $this->pindahkanSemuaFotoKePrivat();
    }

    /** Migrasi otomatis sekali jalan: dipanggil dari boot pada request web pertama
     * sesudah ZIP dipasang — tanpa langkah manual, URL foto lama /storage/... mati
     * begitu situs dibuka sekali.
     *
     * Hunt 31 SEDANG1 (A-S1/B-S1): kegagalan TIDAK lagi memicu
     * pindai penuh + log di setiap request. Percobaan gagal
     * meninggalkan cap bertimestamp (CAP_PERCOBAAN_MIGRASI);
     * selama cap belum lewat TTL-nya migrasi otomatis dilewati
     * diam-diam. TTL mengikuti kelas kegagalan: hanya path
     * tak-aman (butuh manusia) = 1 jam; ada kegagalan
     * bisa-sembuh-sendiri (salin/hapus gagal) = 5 menit supaya
     * pemulihan cepat. Penanda v2 tetap hanya ditulis bila
     * gagal === 0 — URL lama tidak pernah dinyatakan mati selama
     * masih ada yang gagal. Perintah manual foto:pindah-privat
     * tidak kena cap dan tetap melaporkan kegagalan. */
    public function migrasiOtomatisKePrivat(): void
    {
        try {
            $privat = Storage::disk('foto');

            if ($privat->exists(self::PENANDA_MIGRASI_PRIVAT)) {
                return;
            }

            if ($this->capPercobaanMasihBerlaku($privat)) {
                return; // percobaan gagal terakhir masih dalam TTL
            }

            // Folder disk privat mungkin belum ada (instalasi segar).
            @mkdir(dirname($privat->path('.migrasi-foto-privat.lock')), 0775, true);
            $kunci = @fopen($privat->path('.migrasi-foto-privat.lock'), 'c');

            if ($kunci === false) {
                return;
            }

            try {
                if (! flock($kunci, LOCK_EX | LOCK_NB)) {
                    return; // request lain sedang memigrasi
                }

                if ($privat->exists(self::PENANDA_MIGRASI_PRIVAT)
                    || $this->capPercobaanMasihBerlaku($privat)) {
                    return;
                }

                $rincian = null;
                $hasil = $this->pindahkanSemuaFotoKePrivat($rincian);

                if ($hasil['gagal'] === 0) {
                    $privat->put(self::PENANDA_MIGRASI_PRIVAT, now()->toIso8601String());
                    $privat->delete(self::CAP_PERCOBAAN_MIGRASI);
                } else {
                    $this->tulisCapPercobaan($privat, [
                        'gagal' => $hasil['gagal'],
                        'gagal_tak_aman' => $rincian['gagal_tak_aman'] ?? 0,
                        'gagal_sementara' => $rincian['gagal_sementara'] ?? 0,
                    ], ($rincian['gagal_sementara'] ?? 0) > 0
                        ? self::TTL_CAP_SEMENTARA_DETIK
                        : self::TTL_CAP_TAK_AMAN_DETIK);
                }
            } finally {
                flock($kunci, LOCK_UN);
                fclose($kunci);
            }
        } catch (\Throwable $e) {
            // DB belum termigrasi / storage belum siap: jangan jatuhkan
            // request. Hunt 31 SEDANG1: cap TTL pendek supaya log +
            // pindai gagal ini tidak berulang di setiap request,
            // tetapi migrasi tetap dicoba lagi beberapa menit
            // kemudian sesudah DB/storage siap.
            try {
                $this->tulisCapPercobaan(Storage::disk('foto'), [
                    'jenis' => class_basename($e),
                ], self::TTL_CAP_SEMENTARA_DETIK);
            } catch (\Throwable) {
                // Storage memang belum bisa ditulis — cap tidak
                // terpasang, perilaku lama (coba lagi request
                // berikutnya) yang berlaku.
            }
            Log::warning('PhotoStorage: migrasi otomatis foto ke privat belum jalan (H20-r06).', [
                'jenis' => class_basename($e),
            ]);
        }
    }

    /** Apakah cap percobaan gagal terakhir masih dalam TTL-nya?
     * Cap rusak/tak terbaca = dianggap lewat (migrasi dicoba lagi
     * dan cap ditimpa) — cap tidak boleh mengunci migrasi
     * selamanya. Cap bertimestamp masa depan (jam server mundur)
     * juga dianggap lewat.
     * Hunt 32 B32-r07: TTL dari file dijepit ke TTL sah maksimum
     * (TTL_CAP_TAK_AMAN_DETIK) — TTL numerik raksasa hasil
     * suntingan/korupsi file cap tidak menahan migrasi otomatis
     * bertahun-tahun. Penjepitan diberi sinyal log peringatan dan
     * file cap dinormalkan ke TTL terjepit (sekali, supaya log
     * tidak berulang tiap request); bila normalisasi gagal
     * ditulis, penjepitan di memori tetap berlaku. Perbandingan
     * memakai float supaya nilai raksasa tidak overflow (int). */
    private function capPercobaanMasihBerlaku($privat): bool
    {
        try {
            if (! $privat->exists(self::CAP_PERCOBAAN_MIGRASI)) {
                return false;
            }

            $isi = json_decode((string) $privat->get(self::CAP_PERCOBAAN_MIGRASI), true);
            $ts = is_array($isi) ? ($isi['ts'] ?? null) : null;
            $ttl = is_array($isi) ? ($isi['ttl'] ?? null) : null;

            if (! is_numeric($ts) || ! is_numeric($ttl) || (float) $ttl < 1) {
                return false;
            }

            $ttlEfektif = (float) $ttl;

            if ($ttlEfektif > self::TTL_CAP_TAK_AMAN_DETIK) {
                Log::warning('PhotoStorage: TTL cap percobaan migrasi foto melebihi batas sah maksimum — dijepit supaya migrasi otomatis tidak tertahan bertahun-tahun (Hunt 32 B32-r07).', [
                    'ttl_file' => $ttl,
                    'ttl_dijepit' => self::TTL_CAP_TAK_AMAN_DETIK,
                ]);
                $ttlEfektif = (float) self::TTL_CAP_TAK_AMAN_DETIK;

                try {
                    $isi['ttl'] = self::TTL_CAP_TAK_AMAN_DETIK;
                    $privat->put(self::CAP_PERCOBAAN_MIGRASI, (string) json_encode($isi));
                } catch (\Throwable) {
                    // Normalisasi gagal: penjepitan di memori di
                    // atas tetap yang menentukan keputusan ini.
                }
            }

            $umur = now()->timestamp - (float) $ts;

            return $umur >= 0 && $umur < $ttlEfektif;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Tulis cap percobaan gagal terakhir (timestamp + TTL + rincian
     * kelas kegagalan untuk operator yang membuka file-nya). */
    private function tulisCapPercobaan($privat, array $rincian, int $ttlDetik): void
    {
        $privat->put(self::CAP_PERCOBAAN_MIGRASI, (string) json_encode(array_merge($rincian, [
            'ts' => now()->timestamp,
            'ttl' => $ttlDetik,
            'dicoba_pada' => now()->toIso8601String(),
        ])));
    }

    /** Normalisasi penulisan path foto tercatat (Hunt 30 B-r07/A-r06):
     * trim spasi tepi (sama seperti pembaca photo_path di model),
     * backslash jadi pemisah, pemisah ganda diruntuhkan, awalan '/'
     * dan segmen './' dibuang. Segmen '..' SENGAJA dipertahankan
     * supaya pemeriksaan keamanan menolaknya, bukan diam-diam
     * mengubah tujuannya. Dipakai bersama migrasi + sweeper yatim
     * supaya satu definisi. */
    public static function normalisasiPathFoto(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $segmen = array_filter(
            explode('/', $path),
            fn (string $s) => $s !== '' && $s !== '.'
        );

        return implode('/', $segmen);
    }

    /** Path foto yang aman dipindah: di bawah reports|stories/ (boleh
     * subfolder, nama berspasi/Unicode/awalan '_'/'-' — file lama
     * hasil impor manual, Hunt 30 A-r06/B-r08) tanpa traversal,
     * tanpa segmen kosong/'.'/'..', tanpa karakter kontrol. Yang
     * ditolak hanya yang benar-benar keluar folder foto atau
     * traversal — itu dihitung gagal + log oleh pemanggil massal,
     * bukan dilewati diam-diam. */
    private function pathFotoLaporanAman(string $path): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return false;
        }

        $segmen = explode('/', $path);

        if (count($segmen) < 2 || ! in_array($segmen[0], ['reports', 'stories'], true)) {
            return false;
        }

        foreach ($segmen as $s) {
            if ($s === '' || $s === '.' || $s === '..') {
                return false;
            }
        }

        return true;
    }

    /** Periksa isi file benar-benar gambar (JPEG/PNG/WebP) dan dimensinya wajar.
     * Mengembalikan [lebar, tinggi, ekstensi] atau null bila bukan gambar / dimensi
     * raksasa (decompression bomb). */
    private function periksaGambar(UploadedFile $photo): ?array
    {
        $imageInfo = @getimagesize($photo->getRealPath());

        if ($imageInfo === false || ! in_array($imageInfo[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }

        [$width, $height] = $imageInfo;

        // Tolak dimensi raksasa: foto bukti tidak butuh resolusi sebesar itu.
        // Batas 24 megapiksel (dinaikkan dari 16 MP: foto HP modern
        // 20+ MP ditolak). HEIC TIDAK didukung (butuh konversi server).
        if ($width > 8000 || $height > 8000 || $width * $height > 24000000) {
            return null;
        }

        // Penjaga memori, jangan dihapus: tolak foto yang decode GD-nya
        // (lebar×tinggi×4, ×2 bila rotasi) melewati memori tersedia — penolakan
        // rapi, bukan OOM. Kalibrasi kasar, tetap berguna.
        $salinan = $this->butuhRotasi($photo) ? 2 : 1;
        $butuhByte = $width * $height * 4 * $salinan;
        $tersedia = $this->memoriTersedia();

        if ($tersedia !== null && $butuhByte > $tersedia) {
            return null;
        }

        $ekstensi = match ($imageInfo[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };

        return $ekstensi === null ? null : [$width, $height, $ekstensi];
    }

    /** Apakah foto butuh rotasi EXIF (orientasi 3/5/6/7/8)? Menentukan pengali
     * salinan GD di penjaga memori. */
    private function butuhRotasi(UploadedFile $photo): bool
    {
        if (! function_exists('exif_read_data')) {
            return false;
        }

        $orientasi = (int) (@exif_read_data($photo->getRealPath())['Orientation'] ?? 1);

        return in_array($orientasi, [3, 5, 6, 7, 8], true);
    }

    /** Cadangan overhead framework + request untuk penjaga memori: 32 MB. */
    private const CADANGAN_MEMORI_BYTE = 32 * 1024 * 1024;

    /** Memori yang masih tersedia untuk decode gambar: memory_limit (ini_get)
     * dikurangi cadangan overhead di atas. */
    private function memoriTersedia(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));

        if ($limit === '' || $limit === '-1') {
            return null;
        }

        $angka = (int) $limit;

        $byte = match (strtolower(substr($limit, -1))) {
            'g' => $angka * 1024 * 1024 * 1024,
            'm' => $angka * 1024 * 1024,
            'k' => $angka * 1024,
            default => $angka,
        };

        return max(0, $byte - self::CADANGAN_MEMORI_BYTE);
    }

    /** Muat gambar dari file + terapkan rotasi EXIF Orientation ke pikselnya (karena
     * EXIF ikut dihapus, tanpa ini foto HP yang tegak bisa tampil miring). */
    private function muatGambar(UploadedFile $photo, string $ekstensi): \GdImage|false
    {
        $mentah = @file_get_contents($photo->getRealPath());
        $gambar = $mentah !== false ? @imagecreatefromstring($mentah) : false;

        if ($gambar === false) {
            return false;
        }

        // Orientasi EXIF: exif_read_data() HANYA dipanggil bila ekstensi exif
        // terpasang. Tanpa ext-exif, pemanggilan fungsi yang tak dikenal melempar
        // Error.
        $orientasi = 1;

        if (function_exists('exif_read_data')) {
            $orientasi = (int) (@exif_read_data($photo->getRealPath())['Orientation'] ?? 1);
        }

        $gambar = $this->terapkanOrientasi($gambar, $orientasi);

        // Hunt 23 B-r6: WebP transparan sama seperti PNG — tanpa
        // alphablending mati + savealpha, latar transparan hasil
        // encode ulang bisa jadi hitam.
        if ($ekstensi === 'png' || $ekstensi === 'webp') {
            imagealphablending($gambar, false);
            imagesavealpha($gambar, true);
        }

        return $gambar;
    }

    /** Encode ulang gambar ke byte bersih (metadata EXIF, komentar, dan byte
     * tempelan di luar data gambar ikut hilang). Mengembalikan isi file atau null
     * bila encode gagal. */
    private function encodeUlang(\GdImage $gambar, string $ekstensi): ?string
    {
        // Pengaman kedua B-r6 (muatGambar sudah memasangnya): pastikan
        // alpha PNG/WebP ikut ter-encode, bukan diratakan ke hitam.
        if ($ekstensi === 'png' || $ekstensi === 'webp') {
            imagealphablending($gambar, false);
            imagesavealpha($gambar, true);
        }

        ob_start();
        $berhasil = match ($ekstensi) {
            'jpg' => imagejpeg($gambar, null, 85),
            'png' => imagepng($gambar, null, 6),
            'webp' => function_exists('imagewebp') ? imagewebp($gambar, null, 85) : false,
        };
        $isi = ob_get_clean();
        imagedestroy($gambar);

        return $berhasil && is_string($isi) && $isi !== '' ? $isi : null;
    }

    /** Putar/balik gambar mengikuti tag EXIF Orientation (1 = normal). Sudut
     * imagerotate mengikuti konvensi GD: positif = berlawanan arah jarum jam. */
    private function terapkanOrientasi(\GdImage $gambar, int $orientasi): \GdImage
    {
        [$balik, $sudut] = match ($orientasi) {
            2 => [IMG_FLIP_HORIZONTAL, 0],
            3 => [null, 180],
            4 => [IMG_FLIP_VERTICAL, 0],
            5 => [IMG_FLIP_HORIZONTAL, 90],
            6 => [null, -90],
            7 => [IMG_FLIP_HORIZONTAL, 270],
            8 => [null, 90],
            default => [null, 0],
        };

        if ($balik !== null) {
            imageflip($gambar, $balik);
        }

        if ($sudut !== 0) {
            $hasil = imagerotate($gambar, $sudut, 0);

            if ($hasil !== false) {
                imagedestroy($gambar);
                $gambar = $hasil;
            }
        }

        return $gambar;
    }
}
