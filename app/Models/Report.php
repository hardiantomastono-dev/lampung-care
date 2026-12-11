<?php

namespace App\Models;

use App\Services\PhotoStorage;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Report extends Model
{
    public const STATUS_BARU = 'baru_masuk';

    public const STATUS_AI = 'diperiksa_ai';

    public const STATUS_ADMIN = 'menunggu_admin';

    public const STATUS_TERUSKAN = 'diteruskan';

    public const STATUS_TOLAK = 'ditolak';

    public const STATUS_SELESAI = 'selesai';

    public const URGENSI_RENDAH = 'rendah';

    public const URGENSI_SEDANG = 'sedang';

    public const URGENSI_TINGGI = 'tinggi';

    // Mass assignment: is_demo, ai_*, institution_id, status, tracking_code,
    // public_id, photo_path, urgency SENGAJA tidak di $fillable — hanya jalur
    // tepercaya yang menulisnya, jangan dari form.
    protected $fillable = [
        'title',
        'description',
        'category_id',
        'district_id',
        'village_id',
        'address_detail',
        'latitude',
        'longitude',
        'reporter_name',
        'reporter_wa',
        'is_darurat',
        'kronologi',
        'dampak',
        'aspirasi',
    ];

    /** Kolom pelapor TIDAK BOLEH ikut terserialisasi (toArray/toJson) —
     * reporter_name / reporter_wa terdekripsi oleh accessor dan reporter_wa_hash
     * adalah pengenal pencari. */
    protected $hidden = [
        'reporter_name',
        'reporter_wa',
        'reporter_wa_hash',
        // Hunt 21 M7: id akun pengirim internal — tidak ikut
        // terserialisasi (id berurutan membocorkan urutan akun).
        'user_id',
        // ZIP #121: jejak analisis hanya untuk admin — tidak ikut
        // terserialisasi ke permukaan publik/API mana pun.
        'ai_trace',
    ];

    protected function casts(): array
    {
        return [
            'is_demo' => 'boolean',
            'is_darurat' => 'boolean',
            'is_hidden' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            // Agen AI Tahap 2 (Langkah 1): hasil analisis disimpan
            // sebagai JSON (checklist kelengkapan) dan timestamp
            // (kapan analisis terakhir jalan).
            'ai_completeness' => 'array',
            // ZIP #121: jejak langkah agen (tool + hasil + alasan)
            // untuk panel admin; null untuk analisis lama.
            'ai_trace' => 'array',
            'ai_analyzed_at' => 'datetime',
            // H14-M1: penghitung versi analisis (naik tiap tulis
            // hasil analisis) — optimistic concurrency yang tahan
            // terhadap perubahan sedetik yang sama.
            'ai_version' => 'integer',
            // Enkripsi nama + WA pelapor, tidak boleh polos di DB. Accessor
            // mengenkripsi saat tulis; dekripsi gagal = null + Log::warning, bukan
            // throw. Cari per WA pakai reporter_wa_hash (HMAC).
        ];
    }

    /** Rekomendasi analisis tersimpan (Hunt 27 B-r9): kalimat
     * penutupnya ditulis pada tahap pemeriksaan ("masih menunggu
     * peninjauan admin; … belum diteruskan"), tetapi kotak analisis
     * tetap tampil sesudah laporan diteruskan/selesai/ditolak.
     * Untuk status akhir itu, kalimat penutup lama maupun baru
     * diganti bentuk historis saat DIBACA — data tersimpan tidak
     * diubah, dan status tahap pemeriksaan tampil apa adanya. */
    protected function aiRecommendation(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                if (! is_string($value) || $value === '') {
                    return $value;
                }

                $status = $this->attributes['status'] ?? null;

                if (! in_array($status, [self::STATUS_TERUSKAN, self::STATUS_SELESAI, self::STATUS_TOLAK], true)) {
                    return $value;
                }

                $historis = 'Rekomendasi ini dibuat pada tahap pemeriksaan awal; pada saat analisis ini dibuat, laporan belum diteruskan dan belum ditangani — status laporan sesudahnya dapat berubah.';

                return str_replace([
                    'Rekomendasi ini masih menunggu peninjauan admin; laporan belum diteruskan dan belum ditangani.',
                    'Rekomendasi ini masih menunggu peninjauan admin; pada saat analisis ini dibuat, laporan belum diteruskan dan belum ditangani.',
                ], $historis, $value);
            },
            set: fn ($value) => $value,
        );
    }

    /** Enkripsi tahan-rusak untuk reporter_name: sama seperti cast 'encrypted'
     * bawaan (Crypt::encryptString saat tulis, Crypt::decryptString saat baca),
     * tapi dekripsi yang gagal mengembalikan null + Log::warning — bukan throw. */
    protected function reporterName(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::dekripsiAtauNull($value, 'reporter_name', $this->getKey()),
            set: fn ($value) => $value === null ? null : Crypt::encryptString((string) $value),
        );
    }

    /** Sama seperti reporterName(), untuk reporter_wa (H10-07). */
    protected function reporterWa(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::dekripsiAtauNull($value, 'reporter_wa', $this->getKey()),
            set: fn ($value) => $value === null ? null : Crypt::encryptString((string) $value),
        );
    }

    /** Dekripsi satu nilai kolom reporter; null/kosong tetap null, ciphertext rusak
     * / kunci berubah → null + Log::warning. Dipakai accessor reporterName() /
     * reporterWa(). */
    private static function dekripsiAtauNull(mixed $value, string $kolom, mixed $id): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException) {
            Log::warning('Gagal mendekripsi kolom reporter laporan (H10-07) — ditampilkan sebagai kosong.', [
                'kolom' => $kolom,
                'report_id' => $id,
            ]);

            return null;
        }
    }

    /** boot(): public_id (16 karakter acak unik) dan tracking_code (LC-XXXXXXXX)
     * dibuat otomatis saat creating bila kosong — keduanya NOT NULL dan tidak di
     * $fillable; assignment eksplisit sesudah create() tetap menimpanya. */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Report $report) {
            if (! $report->publicIdTerisi()) {
                do {
                    $publicId = Str::random(16);
                } while (static::where('public_id', $publicId)->exists());

                $report->public_id = $publicId;
            }

            if (empty($report->tracking_code)) {
                do {
                    $code = 'LC-'.Str::upper(Str::random(8));
                } while (static::where('tracking_code', $code)->exists());

                $report->tracking_code = $code;
            }

            // photo_path juga NOT NULL: isi placeholder bila kosong saat creating,
            // supaya create() tanpa foto tidak gagal; foto asli menimpanya
            // sesudahnya.
            if (empty($report->photo_path)) {
                $report->photo_path = 'placeholder.jpg';
            }
        });

        // reporter_wa_hash diisi otomatis tiap simpan: HMAC-SHA256 WA
        // ternormalisasi berkunci APP_KEY, jadi 08.../62.../+62... yang sama
        // menghasilkan hash sama untuk pencarian + batas harian.
        static::saving(function (Report $report) {
            $wa = $report->reporter_wa;

            if ($wa === null || $wa === '') {
                $mentah = $report->getAttributes()['reporter_wa'] ?? null;

                if ($mentah !== null && $mentah !== '' && $report->exists) {
                    $report->reporter_wa_hash = $report->getOriginal('reporter_wa_hash');
                } else {
                    $report->reporter_wa_hash = null;
                }

                return;
            }

            $report->reporter_wa_hash = static::hashWa($wa);
        });
    }

    /** Normalisasi nomor WhatsApp ke format 08... — SATU helper bersama untuk form
     * lapor, daftar, dan verifikasi riwayat: buang semua non-digit ('+' ikut
     * terbuang, jadi +62... diterima), lalu awalan 62 diganti 0. */
    public static function normalisasiWa(?string $wa): string
    {
        $digits = preg_replace('/\D+/', '', $wa ?? '') ?? '';

        if (str_starts_with($digits, '62')) {
            $sisa = substr($digits, 2);

            // Bentuk '62' + '00...' (DUA nol atau lebih, mis. 620081234567890) —
            // buang SEMUA '0' di depan sisa supaya kanonisnya '0812...', bukan
            // '00812...'.
            $sisa = ltrim($sisa, '0');

            // Nomor degeneratif '62' + nol semua (mis. 6200000000000) — sesudah
            // ltrim sisanya KOSONG, dan bentuk lama mengembalikan '0' (hash dari
            // '0', mengotori ruang hash + batas harian).
            if ($sisa === '' || strlen($sisa) < 8) {
                return '';
            }

            $digits = '0'.$sisa;
        }

        return $digits;
    }

    /** Hash pencari nomor WA: HMAC-SHA256 dari WA TERNORMALISASI (08...) dengan
     * kunci APP_KEY — disimpan di kolom reporter_wa_hash. */
    public static function hashWa(string $wa): string
    {
        return hash_hmac('sha256', self::normalisasiWa($wa), (string) config('app.key'));
    }

    /** Tulis kolom internal (ai_*, ai_recommendation, institution_id, is_demo) dari
     * jalur tepercaya saja — kolom ini sengaja tidak di $fillable supaya tidak bisa
     * diisi dari form. */
    public function tulisKolomInternal(array $data): void
    {
        $this->forceFill($data)->save();
    }

    /** SATU definisi laporan demo (Hunt 24 A-S1/B-S1): bertanda is_demo ATAU
     * laporan lama milik akun demo juri yang belum bertanda is_demo (sebelum
     * Hunt 22 M9). Semua permukaan — approve/complete/surat/dukungan/edit/
     * latch/foto/publik/statistik — wajib memakai definisi ini (method ini
     * untuk satu baris, scope di bawah untuk query), bukan cek is_demo saja.
     * Migrasi backfill menandai baris lama, tetapi definisi luas ini tetap
     * jadi pengaman bila ada baris lama yang lolos (mis. akun ditandai demo
     * sesudah laporannya dibuat). */
    public function isDemoEfektif(): bool
    {
        if ($this->is_demo) {
            return true;
        }

        if ($this->user_id === null) {
            return false;
        }

        if ($this->relationLoaded('user')) {
            return (bool) ($this->user?->is_demo ?? false);
        }

        return User::whereKey($this->user_id)->where('is_demo', true)->exists();
    }

    /** Scope query: hanya laporan demo efektif (definisi isDemoEfektif). */
    public function scopeDemoEfektif($query)
    {
        return $query->where(function ($q) {
            $q->where('reports.is_demo', true)
                ->orWhereHas('user', fn ($u) => $u->where('users.is_demo', true));
        });
    }

    /** Scope query: hanya laporan BUKAN demo efektif — lawan persis
     * scopeDemoEfektif (termasuk laporan tanpa akun pengirim). */
    public function scopeBukanDemoEfektif($query)
    {
        return $query->where('reports.is_demo', false)
            ->where(function ($q) {
                $q->whereNull('reports.user_id')
                    ->orWhereDoesntHave('user', fn ($u) => $u->where('users.is_demo', true));
            });
    }

    /** Nomor WhatsApp TERSAMAR ala Nia Cake untuk DITAMPILKAN (admin, riwayat,
     * detail): 5 digit awal + **** + 5 digit akhir, mis. 0857123451324 →
     * 08571****31324. */
    public function waTersamar(): string
    {
        // Dekripsi gagal (ciphertext rusak / APP_KEY berubah) → tampilkan '—',
        // jangan throw — satu baris korup tidak boleh menggagalkan seluruh daftar
        // admin.
        try {
            $wa = $this->reporter_wa;
        } catch (DecryptException) {
            Log::warning('waTersamar gagal mendekripsi WA laporan (H10-07).', ['report_id' => $this->getKey()]);

            return '—';
        }

        if ($wa === null || $wa === '') {
            return '—';
        }

        $digits = self::normalisasiWa($wa);

        if (strlen($digits) < 11) {
            return '****';
        }

        return substr($digits, 0, 5).'****'.substr($digits, -5);
    }

    /** Tautan wa.me untuk menghubungi pelapor dari dasbor admin. Nomor lengkap HANYA
     * dipakai di halaman admin yang sudah login — tidak pernah tampil di halaman
     * publik. */
    public function waMeUrl(): string
    {
        // H10-07: seperti waTersamar() — dekripsi gagal → string
        // kosong (tidak ada tautan), bukan throw.
        try {
            $wa = $this->reporter_wa;
        } catch (DecryptException) {
            Log::warning('waMeUrl gagal mendekripsi WA laporan (H10-07).', ['report_id' => $this->getKey()]);

            return '';
        }

        if ($wa === null || $wa === '') {
            return '';
        }

        $digits = self::normalisasiWa($wa);

        if (strlen($digits) < 10) {
            return '';
        }

        // wa.me memakai format internasional tanpa '+': 08... → 62...
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return 'https://wa.me/'.$digits;
    }

    /** Nama pelapor untuk staf ini — peran tanpa hak data pelapor (Pengamat; Petugas
     * di luar cakupan) tidak melihat nama sama sekali. SATU sumber untuk
     * daftar/detail/dasbor/ hari-ini/aspirasi. */
    public function namaPelaporUntuk(?User $staf): string
    {
        if ($staf === null || ! $staf->bolehLihatDataPelapor($this)) {
            return 'Nama pelapor disembunyikan';
        }

        return $this->reporter_name ?? 'Anonim';
    }

    /** WA tersamar untuk staf ini — yang berhak data pelapor melihat 5+5
     * (waTersamar), yang tidak hanya 2+2 (masking lebih dalam; 5+5 menyisakan 2-3
     * digit tak dikenal saja). */
    public function waTersamarUntuk(?User $staf): string
    {
        if ($staf !== null && $staf->bolehLihatDataPelapor($this)) {
            return $this->waTersamar();
        }

        try {
            $wa = $this->reporter_wa;
        } catch (DecryptException) {
            return '—';
        }

        if ($wa === null || $wa === '') {
            return '—';
        }

        $digits = self::normalisasiWa($wa);

        if (strlen($digits) < 11) {
            return '****';
        }

        return substr($digits, 0, 2).'****'.substr($digits, -2);
    }

    /** Tautan Hubungi WA hanya untuk staf berhak data pelapor — server tidak
     * merender href wa.me nomor penuh untuk Pengamat / Petugas di luar cakupan. */
    public function waMeUrlUntuk(?User $staf): string
    {
        if ($staf === null || ! $staf->bolehLihatDataPelapor($this)) {
            return '';
        }

        return $this->waMeUrl();
    }

    /** H20-M3: alamat detail hanya untuk staf berhak data pelapor. */
    public function alamatDetailUntuk(?User $staf): ?string
    {
        if ($staf === null || ! $staf->bolehLihatDataPelapor($this)) {
            return null;
        }

        return $this->address_detail;
    }

    /** Satu definisi public_id kosong (Hunt 32 B32-r12): kosong =
     * null/kosong/hanya spasi sesudah trim. '0' BUKAN kosong —
     * route detail/foto mencarinya apa adanya dan menemukannya,
     * jadi gerbang tautan tidak boleh menyembunyikannya; ' '
     * (spasi) kosong — tautannya pasti 404. Semua permukaan
     * (kartu, peta, daftar terkait, fotoUrl, boot) memakai ini,
     * bukan empty() yang memperlakukan '0' kosong dan ' ' terisi. */
    public function publicIdTerisi(): bool
    {
        return trim((string) $this->public_id) !== '';
    }

    /** Apakah photo_path tercatat nyata (bukan kosong/spasi/sentinel
     * placeholder.jpg)? Hunt 29 B-r02/C-r5: hint "foto hilang/rusak" di
     * form edit hanya boleh menyala bila path tercatat nyata tetapi
     * berkasnya tidak ditemukan — laporan tanpa foto/demo memakai
     * sentinel placeholder.jpg dan bukan foto hilang. */
    public function photoPathTercatat(): bool
    {
        // Hunt 31 B-r09/A-r01: dinilai sesudah normalisasi yang sama
        // dengan migrasi — ' reports/placeholder.jpg ' adalah
        // sentinel kanonis, 'reports/sub/placeholder.jpg' foto biasa.
        $path = PhotoStorage::normalisasiPathFoto((string) $this->photo_path);

        return $path !== '' && ! PhotoStorage::pathPlaceholderSentinel($path);
    }

    /** Keadaan foto laporan, TIGA keadaan sejajar cerita (Hunt 32
     * C-r03 — sebelumnya laporan fail-open: storage gangguan =
     * img rusak ber-alt + klaim "berkasnya ada"/✓ "Foto ada"):
     * 'ada' terbukti ada, 'hilang' tidak tercatat/sentinel/di
     * luar reports/ (gerbang prefix A-r01)/tidak ditemukan,
     * 'tidak_diketahui' gangguan storage tanpa bukti ada.
     * Permukaan render memakai ini; boolean lama di bawah tetap
     * untuk pemanggil non-render. */
    public function keadaanFoto(): string
    {
        return PhotoStorage::keadaanFotoTercatat(
            is_string($this->photo_path) ? $this->photo_path : null,
            'reports'
        );
    }

    /** Apakah laporan punya foto asli (bukan placeholder/kosong)?
     * Boolean lama: storage tak terbaca tetap fail-open true
     * (jangan tuduh hilang karena gangguan) — permukaan yang
     * merender img/klaim kelengkapan memakai keadaanFoto()
     * supaya 'tidak_diketahui' tidak jadi gambar rusak/klaim
     * palsu (Hunt 32 C-r03, sejajar Story::hasRealPhoto). */
    public function hasRealPhoto(): bool
    {
        return $this->keadaanFoto() !== 'hilang';
    }

    /** URL foto laporan selalu route bergerbang status /foto-laporan/{public_id},
     * tidak pernah URL file langsung — file di disk privat, route memeriksa
     * status/otorisasi tiap permintaan. */
    public function fotoUrl(): ?string
    {
        // Hunt 32 A-r01/B32-r12: path di luar reports/ tidak
        // pernah dibuatkan URL (route-nya pun menolak), dan
        // public_id dinilai dengan satu definisi kosong.
        if (! PhotoStorage::pathFotoAmanUntuk(
            is_string($this->photo_path) ? $this->photo_path : null,
            'reports'
        ) || ! $this->publicIdTerisi()) {
            return null;
        }

        // URL relatif, bukan absolut dari APP_URL — APP_URL yang salah host membuat
        // semua foto hilang di halaman.
        return route('foto-laporan', ['public_id' => $this->public_id], false);
    }

    /** Apakah foto laporan ini boleh dilihat PUBLIK tanpa login: hanya sesudah
     * disetujui admin — diteruskan/selesai. */
    public function fotoBolehDilihatPublik(): bool
    {
        return in_array($this->status, [self::STATUS_TERUSKAN, self::STATUS_SELESAI], true);
    }

    /** Teks pengganti konten laporan yang BELUM disetujui admin: foto + deskripsi
     * disembunyikan dari publik sampai laporan disetujui (diteruskan) — tampilnya
     * hanya teks ini. */
    public const TEKS_KONTEN_MENUNGGU_VERIFIKASI = 'Menunggu verifikasi.';

    /** Apakah foto + deskripsi laporan ini DISEMBUNYIKAN dari publik: konten penuh
     * tampil di publik HANYA sesudah admin menyetujui (status diteruskan ke atas). */
    public function kontenPublikDisembunyikan(): bool
    {
        return in_array($this->status, [self::STATUS_BARU, self::STATUS_AI, self::STATUS_ADMIN], true);
    }

    /** Label Bahasa Indonesia untuk tiap status laporan (dipakai di area ADMIN —
     * admin perlu tahu tahap internalnya, termasuk tahap pemeriksaan). */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_BARU => 'Baru Masuk',
            self::STATUS_AI => 'Diperiksa (Analisis)',
            self::STATUS_ADMIN => 'Menunggu Admin',
            self::STATUS_TERUSKAN => 'Diteruskan',
            self::STATUS_TOLAK => 'Ditolak',
            self::STATUS_SELESAI => 'Selesai',
        ];
    }

    /** Label Bahasa Indonesia untuk TAMPILAN PUBLIK (beranda, daftar permasalahan,
     * detail, peta, lacak, pantau). */
    public static function publicStatusLabels(): array
    {
        $labels = self::statusLabels();
        $labels[self::STATUS_AI] = 'Menunggu Verifikasi';

        return $labels;
    }

    /** Helper filter ID bersama: valid hanya bila integer positif dan benar-benar
     * ada di tabel master dimaksud. */
    public static function filterId(mixed $value, string $model): ?int
    {
        if (! ((is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value) && (int) $value > 0))) {
            return null;
        }

        $id = (int) $value;

        return $model::where('id', $id)->exists() ? $id : null;
    }

    /** Label Bahasa Indonesia untuk tiap tingkat urgensi. */
    public static function urgencyLabels(): array
    {
        return [
            self::URGENSI_RENDAH => 'Rendah',
            self::URGENSI_SEDANG => 'Sedang',
            self::URGENSI_TINGGI => 'Tinggi',
        ];
    }

    /** Urgensi ternormalisasi: kolom di database nullable (laporan lama tidak punya
     * urgensi) — tampilkan sebagai 'sedang' bila kosong. */
    public function urgencyOrDefault(): string
    {
        return in_array($this->urgency, [self::URGENSI_RENDAH, self::URGENSI_SEDANG, self::URGENSI_TINGGI], true)
            ? $this->urgency
            : self::URGENSI_SEDANG;
    }

    public function urgencyLabel(): string
    {
        return self::urgencyLabels()[$this->urgencyOrDefault()];
    }

    /** Status-status yang masih "menunggu" tindak lanjut admin — SATU sumber daftar
     * status menunggu untuk logika menumpuk (SLA). Laporan diteruskan / selesai /
     * ditolak TIDAK PERNAH menumpuk, berapa pun umurnya. */
    public const STATUS_MENUNGGU = [self::STATUS_BARU, self::STATUS_AI, self::STATUS_ADMIN];

    /** Ambang menumpuk (hari) untuk laporan ini. Angka dibaca dari SATU tempat:
     * config/sla.php (bukan angka tersebar). */
    public function ambangMenumpukHari(): int
    {
        $darurat = $this->is_darurat || $this->urgencyOrDefault() === self::URGENSI_TINGGI;

        return (int) config($darurat ? 'sla.hari_darurat' : 'sla.hari_normal', $darurat ? 3 : 7);
    }

    /** Umur laporan dalam hari penuh sejak dibuat (created_at). */
    public function umurHari($sekarang = null): int
    {
        if ($this->created_at === null) {
            return 0;
        }

        return (int) $this->created_at->diffInDays($sekarang ?? now());
    }

    /** Apakah laporan menumpuk (SLA): masih menunggu tindak lanjut dan umurnya
     * melewati ambang urgensi di config/sla.php. Demo/tersembunyi tidak dihitung. */
    public function isMenumpuk($sekarang = null): bool
    {
        // Hunt 23 r03: SATU definisi dengan scopeMenumpuk() — demo tidak
        // menumpuk; tersembunyi TETAP dihitung SLA (M5 Hunt 19) agar
        // laporan lama yang disembunyikan tidak terlupakan.
        if ($this->isDemoEfektif()) {
            return false;
        }

        if (! in_array($this->status, self::STATUS_MENUNGGU, true)) {
            return false;
        }

        if ($this->created_at === null) {
            return false;
        }

        $sekarang = $sekarang ?? now();

        return $this->created_at <= $sekarang->copy()->subDays($this->ambangMenumpukHari());
    }

    /** Hitungan badge ANTREAN menu Laporan admin — SATU sumber definisi: laporan
     * yang menunggu tindakan admin (baru_masuk + diperiksa_ai + menunggu_admin =
     * STATUS_MENUNGGU), BUKAN demo, TIDAK tersembunyi. */
    public static function hitungBadgeAntrean(): int
    {
        // Badge TIDAK menghitung laporan tersembunyi — angka badge harus cocok
        // dengan daftar yang dilihat admin (tersembunyi tidak ada di daftar utama).
        return static::whereIn('status', self::STATUS_MENUNGGU)
            ->bukanDemoEfektif()
            ->where('is_hidden', false)
            ->count();
    }

    /** Scope hanya laporan menumpuk (SLA), definisi sama dengan isMenumpuk(). */
    public function scopeMenumpuk($query, $sekarang = null)
    {
        $sekarang = $sekarang ?? now();
        $hariNormal = (int) config('sla.hari_normal', 7);
        $hariDarurat = (int) config('sla.hari_darurat', 3);

        return $query->whereIn('status', self::STATUS_MENUNGGU)
            // Laporan demo bukan antrean nyata: kecualikan dari daftar prioritas
            // SLA + badge admin. Tersembunyi tetap dihitung (M5 Hunt 19),
            // sama seperti isMenumpuk() — satu definisi (Hunt 23 r03).
            ->bukanDemoEfektif()
            ->where(function ($q) use ($sekarang, $hariNormal, $hariDarurat) {
                $q->where(function ($q) use ($sekarang, $hariDarurat) {
                    $q->where(function ($q) {
                        $q->where('is_darurat', true)
                            ->orWhere('urgency', self::URGENSI_TINGGI);
                    })->where('created_at', '<=', $sekarang->copy()->subDays($hariDarurat));
                })->orWhere(function ($q) use ($sekarang, $hariNormal) {
                    $q->where('is_darurat', false)
                        ->where(function ($q) {
                            $q->whereNull('urgency')
                                ->orWhere('urgency', '!=', self::URGENSI_TINGGI);
                        })->where('created_at', '<=', $sekarang->copy()->subDays($hariNormal));
                });
            });
    }

    /** Jumlah tahap tampilan publik: 6, kanonis untuk lacak/detail/riwayat. */
    public const JUMLAH_TAHAP = 6;

    /** Label ENAM tahap tampilan — SATU sumber label tahap untuk displayStages()
     * (halaman Lacak / detail / riwayat) dan stageInfoForStatus() (kartu "Tahap X
     * dari 6"). */
    public static function stageLabels(): array
    {
        return [
            'Laporan diterima',
            'Menunggu verifikasi',
            'Menunggu verifikasi admin',
            'Disetujui admin untuk diteruskan',
            // Label tidak mengklaim instansi sedang menindaklanjuti: status
            // diteruskan hanya berarti disetujui admin, surat belum tentu
            // disampaikan.
            'Menunggu diteruskan ke instansi',
            'Selesai',
        ];
    }

    /** Tahap berjalan SATU laporan berdasarkan status internalnya — SATU sumber
     * pemetaan status → tahap untuk kartu laporan ("Tahap X dari 6" + label tahap). */
    public static function stageInfoForStatus(string $status): ?array
    {
        $tahap = match ($status) {
            self::STATUS_BARU => 1,
            self::STATUS_AI => 2,
            self::STATUS_ADMIN => 3,
            self::STATUS_TERUSKAN => 5,
            self::STATUS_SELESAI => 6,
            default => null,
        };

        if ($tahap === null) {
            return null;
        }

        return [
            'tahap' => $tahap,
            'total' => self::JUMLAH_TAHAP,
            'label' => self::stageLabels()[$tahap - 1],
        ];
    }

    /** Tahap berjalan laporan ini (lihat stageInfoForStatus()). */
    public function stageInfo(): ?array
    {
        return self::stageInfoForStatus($this->status);
    }

    /** ENAM tahap tampilan untuk halaman lacak. Tahap-tahap ini adalah BAHASA
     * TAMPILAN — tanpa kata "AI" — dan tidak mengklaim laporan otomatis ditangani
     * pemerintah. */
    public function displayStages(): array
    {
        $labels = self::stageLabels();

        $doneCount = $this->jumlahTahapSelesai();
        $activeIndex = $this->indeksTahapAktif();

        $stages = [];

        foreach ($labels as $i => $label) {
            $state = 'pending';

            if ($i < $doneCount) {
                $state = 'done';
            } elseif ($i === $activeIndex) {
                $state = 'active';
            } elseif ($this->status === self::STATUS_TOLAK) {
                // Laporan ditolak: tahap-tahap sesudah tahap 1 TIDAK
                // berlanjut — ditandai 'rejected' (bukan 'pending')
                // supaya bar tahap tidak terkesan masih berproses (R3).
                $state = 'rejected';
            }

            $stages[] = ['label' => $label, 'state' => $state];
        }

        return $stages;
    }

    /** Jumlah tahap yang selesai untuk status internal saat ini. Tahap yang sedang
     * berjalan TIDAK dihitung selesai — supaya displayStages() menandainya 'active'
     * (berkedip). */
    private function jumlahTahapSelesai(): int
    {
        return match ($this->status) {
            self::STATUS_BARU => 0,
            self::STATUS_AI => 1,
            self::STATUS_ADMIN => 2,
            self::STATUS_TERUSKAN => 4,
            self::STATUS_SELESAI => 6,
            self::STATUS_TOLAK => 1,
            default => 0,
        };
    }

    /** Indeks tahap yang sedang berjalan (null bila tidak ada): baru_masuk = tahap
     * 1, diperiksa_ai = tahap 2, menunggu_admin = tahap 3, diteruskan = tahap 5. */
    private function indeksTahapAktif(): ?int
    {
        return match ($this->status) {
            self::STATUS_BARU => 0,
            self::STATUS_AI => 1,
            self::STATUS_ADMIN => 2,
            self::STATUS_TERUSKAN => 4,
            default => null,
        };
    }

    /** Palet warna pin peta — KANONIS. Method mapMarkerColor() di bawah adalah
     * SATU-SATUNYA penentu warna pin; AdminController, JS peta, dan Blade (legenda)
     * wajib menyamakan palet mereka ke palet ini. */
    public static function markerPalette(): array
    {
        return [
            'selesai' => '#16a34a', // Hijau — laporan selesai (status).
            'pendidikan' => '#2563eb', // Biru — kategori Pendidikan.
            'proses' => '#eab308', // Kuning — status diteruskan (Dalam Proses).
            'menunggu' => '#dc2626', // Merah — status baru/diperiksa/menunggu (Menunggu Verifikasi).
        ];
    }

    /** Warna marker peta untuk laporan ini — KANONIS (lihat markerPalette() untuk
     * palet + artinya). Laporan ditolak tidak masuk peta publik (MapController
     * mengecualikannya), jadi tidak butuh warna sendiri. */
    public function mapMarkerColor(): string
    {
        $palet = self::markerPalette();

        if ($this->status === self::STATUS_SELESAI) {
            return $palet['selesai']; // Hijau
        }

        // Cocokkan slug kategori, bukan nama — nama bisa diubah di master data
        // tanpa mengubah arti pin.
        if ($this->category?->slug === 'pendidikan') {
            return $palet['pendidikan']; // Biru
        }

        if ($this->status === self::STATUS_TERUSKAN) {
            return $palet['proses']; // Kuning
        }

        return $palet['menunggu']; // Merah
    }

    /** Akun pengirim laporan — null untuk laporan lama era tamu. Ditulis server saat
     * kirim dari sesi masuk; SENGAJA tidak ada di $fillable (tidak boleh diisi
     * form). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Kategori SARAN dari Agen AI (ReportClassifier) — BUKAN kategori pilihan warga
     * (category()). Nilainya hanya saran; category_id tidak pernah ditimpa oleh
     * analisis AI. */
    public function aiCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'ai_category_id');
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function village(): BelongsTo
    {
        return $this->belongsTo(Village::class);
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** Dinas tujuan EFEKTIF, SATU definisi untuk surat pengantar, kotak dinas
     * detail, preselect dropdown Teruskan, CSV, dan fallback penerusan. */
    public function dinasEfektif(): ?Institution
    {
        return $this->institution
            ?? $this->dinasSaranOtomatis();
    }

    /** Dinas saran otomatis TANPA pilihan manual (institution_id) — saran analisis >
     * instansi kategori. */
    public function dinasSaranOtomatis(): ?Institution
    {
        return $this->aiCategory?->institution
            ?? $this->category?->institution;
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(ReportStatusHistory::class)->orderBy('created_at');
    }

    /** Tanda laporan mirip dari analisis laporan ini (ZIP #122). */
    public function duplicateMarks(): HasMany
    {
        return $this->hasMany(ReportDuplicateMark::class)->orderByDesc('skor');
    }

    /** Tanda dari analisis laporan lain yang menunjuk laporan ini
     * sebagai miripnya (ZIP #122) — supaya panel tetap tampil di
     * laporan lama yang dianalisis sebelum pasangan miripnya ada. */
    public function duplicateMarksDari(): HasMany
    {
        return $this->hasMany(ReportDuplicateMark::class, 'duplicate_report_id')->orderByDesc('skor');
    }

    /** Dukungan aspirasi untuk laporan ini (brief fitur Bab 3). */
    public function supports(): HasMany
    {
        return $this->hasMany(ReportSupport::class);
    }
}
