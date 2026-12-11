<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'whatsapp', 'is_demo'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Penanda tahan-rotasi pencabutan sesi admin (pilihan C bagian (b)): setiap
     * kali kata sandi berubah — jalur mana pun (ganti kata sandi admin, reset OTP
     * warga, daftar, seeder) — catat waktunya di `password_changed_at`. */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
            }
        });
    }

    /** Normalisasi email: SETIAP penulisan email disimpan huruf kecil tanpa spasi di
     * ujung — SQLite '=' case-sensitive, jadi tanpa ini 'Admin@Contoh.id' dan
     * 'admin@contoh.id' jadi dua akun berbeda dan login lintas-kapitalisasi gagal. */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => $value === null ? null : Str::lower(trim((string) $value)),
        );
    }

    /** Peran admin: 'role' SENGAJA tidak ada di $fillable (#[Fillable] di atas) —
     * peran hanya ditulis dari seeder / jalur tepercaya lewat assignment langsung,
     * tidak pernah dari input form. */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Admin Utama / super admin: satu-satunya yang boleh membuka Kelola Admin
     * (membuat/menghapus akun admin lain). */
    public function isSuperAdmin(): bool
    {
        return $this->isAdmin() && (bool) $this->is_super_admin;
    }

    /** Foto profil admin: path relatif di disk privat 'foto' folder avatars/, atau
     * null bila belum unggah. */
    public function punyaFotoProfil(): bool
    {
        $path = $this->photo_path;

        return is_string($path)
            && (bool) preg_match('#^avatars/[A-Za-z0-9][A-Za-z0-9._-]*$#', $path)
            && ! str_contains($path, '..')
            && Storage::disk('foto')->exists($path);
    }

    /** Peran staf dasbor: kolom `peran` membedakan staf yang sama-sama role='admin'
     * — 'admin' operasional penuh, 'moderator' memeriksa laporan/cerita,
     * 'petugas_lapangan' menindaklanjuti laporan diteruskan, 'pengamat' read-only. */
    public const PERAN_ADMIN = 'admin';

    public const PERAN_MODERATOR = 'moderator';

    public const PERAN_PETUGAS = 'petugas_lapangan';

    public const PERAN_PENGAMAT = 'pengamat';

    /** Label tampil tiap peran (tabel Kelola Admin, sidebar, profil). */
    public const LABEL_PERAN = [
        self::PERAN_ADMIN => 'Admin',
        self::PERAN_MODERATOR => 'Moderator',
        self::PERAN_PETUGAS => 'Petugas Lapangan',
        self::PERAN_PENGAMAT => 'Pengamat',
    ];

    /** Peta kemampuan → peran yang boleh: SATU sumber kebenaran untuk middleware
     * 'peran:<kemampuan>' di route (penegakan server-side, 403 di luar peran) DAN
     * pemeriksaan boleh() di view (menu/tombol menyesuaikan peran). */
    public const KEMAMPUAN_PERAN = [
        // Setujui/tolak/teruskan/kembalikan/analisis ulang/ubah/
        // foto/sembunyikan/tampilkan laporan.
        'laporan.kelola' => [self::PERAN_ADMIN, self::PERAN_MODERATOR],
        // Tandai selesai (diteruskan → selesai): tindak lanjut
        // petugas lapangan; moderator memeriksa, bukan menyelesaikan.
        'laporan.selesai' => [self::PERAN_ADMIN, self::PERAN_PETUGAS],
        // Hapus laporan permanen: admin saja.
        'laporan.hapus' => [self::PERAN_ADMIN],
        // Ekspor CSV (berisi WA tersamar + deskripsi): bukan untuk
        // pengamat/petugas.
        'laporan.ekspor' => [self::PERAN_ADMIN, self::PERAN_MODERATOR],
        // Aspirasi + peta laporan: petugas fokus laporan diteruskan.
        'pemantauan.lihat' => [self::PERAN_ADMIN, self::PERAN_MODERATOR, self::PERAN_PENGAMAT],
        'cerita.lihat' => [self::PERAN_ADMIN, self::PERAN_MODERATOR, self::PERAN_PENGAMAT],
        // Terbitkan/tarik cerita = setujui/sembunyikan versi cerita.
        'cerita.terbit' => [self::PERAN_ADMIN, self::PERAN_MODERATOR],
        'cerita.kelola' => [self::PERAN_ADMIN],
        'cerita.hapus' => [self::PERAN_ADMIN],
        'pengumuman.lihat' => [self::PERAN_ADMIN, self::PERAN_MODERATOR, self::PERAN_PENGAMAT],
        'pengumuman.kelola' => [self::PERAN_ADMIN],
        'darurat.lihat' => [self::PERAN_ADMIN, self::PERAN_MODERATOR, self::PERAN_PENGAMAT],
        'darurat.kelola' => [self::PERAN_ADMIN],
        // Warna aksen + glass frost = pengaturan situs global,
        // bukan profil sendiri.
        'pengaturan.situs' => [self::PERAN_ADMIN],
        // Riwayat Audit: admin + pengamat (read-only termasuk audit).
        'audit.lihat' => [self::PERAN_ADMIN, self::PERAN_PENGAMAT],
        // Tanda antrean pemeriksaan (badge menu Laporan, toast/bunyi notifikasi,
        // chip dasbor) — peran yang boleh melihat daftar laporan untuk diperiksa.
        'laporan.antrean' => [self::PERAN_ADMIN, self::PERAN_MODERATOR, self::PERAN_PENGAMAT],
        // H20-M1 (keputusan user): surat pengantar resmi hanya
        // boleh dicetak/ditandatangani Admin (+ Admin Utama selalu
        // boleh) — Moderator/Petugas/Pengamat 403 di route.
        'laporan.surat' => [self::PERAN_ADMIN],
    ];

    /** Peran efektif staf, null untuk warga. Fail-closed: peran kosong/tidak dikenal
     * pada staf diperlakukan sebagai Pengamat, peran paling terbatas. */
    public function peranEfektif(): ?string
    {
        if (! $this->isAdmin()) {
            return null;
        }

        return isset(self::LABEL_PERAN[$this->peran]) ? $this->peran : self::PERAN_PENGAMAT;
    }

    /** Label peran untuk ditampilkan; Admin Utama selalu "Admin Utama". */
    public function labelPeran(): string
    {
        if ($this->isSuperAdmin()) {
            return 'Admin Utama';
        }

        return self::LABEL_PERAN[$this->peranEfektif()] ?? 'Pengamat';
    }

    /** Apakah staf ini boleh melakukan kemampuan itu (peta KEMAMPUAN_PERAN)? Admin
     * Utama selalu boleh; warga tidak pernah boleh kemampuan staf apa pun. */
    public function boleh(string $kemampuan): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $peran = $this->peranEfektif();

        return $peran !== null
            && in_array($peran, self::KEMAMPUAN_PERAN[$kemampuan] ?? [], true);
    }

    /** Boleh lihat data pelapor? Admin Utama/Admin/Moderator semua laporan; Petugas
     * hanya diteruskan/selesai; Pengamat dan warga tidak pernah. */
    public function bolehLihatDataPelapor(Report $report): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return match ($this->peranEfektif()) {
            self::PERAN_ADMIN, self::PERAN_MODERATOR => true,
            self::PERAN_PETUGAS => in_array($report->status, [Report::STATUS_TERUSKAN, Report::STATUS_SELESAI], true),
            default => false,
        };
    }

    /** Alasan return internal hanya untuk pemeriksa (Admin Utama/Admin/Moderator) —
     * Pengamat (dan Petugas) membaca versi generik di timeline/audit. */
    public function bolehLihatAlasanInternal(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($this->peranEfektif(), [self::PERAN_ADMIN, self::PERAN_MODERATOR], true);
    }

    /** Enkripsi WA warga: accessor ini menggantikan cast 'encrypted' — enkripsi saat
     * tulis, dekripsi gagal = null + Log::warning (bukan throw) supaya satu baris
     * korup tidak meng-500-kan daftar. */
    protected function whatsapp(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value === null || $value === '' ? null : self::dekripsiWhatsappAtauNull($value, $this->getKey()),
            set: fn ($value) => $value === null ? null : Crypt::encryptString((string) $value),
        );
    }

    /** Dekripsi satu nilai WA; rusak / kunci berubah → null + Log::warning (H11-03). */
    private static function dekripsiWhatsappAtauNull(mixed $value, mixed $id): ?string
    {
        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException) {
            Log::warning('Gagal mendekripsi kolom whatsapp user (H11-03) — dianggap kosong.', [
                'user_id' => $id,
            ]);

            return null;
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_super_admin' => 'boolean',
            // Akun demo juri — melewati kode masuk email. SENGAJA tidak ada di
            // $fillable: hanya DemoUserSeeder (assignment langsung) yang boleh
            // menyetelnya.
            'is_demo' => 'boolean',
            // H19-M2 (ZIP #92): wajib ganti kata sandi per user
            // (admin baru dari Kelola Admin). Tidak di $fillable.
            'must_change_password' => 'boolean',
            'password' => 'hashed',
            // H12-M6 (b): penanda terakhir ganti kata sandi (diisi
            // hook saving di atas; null = belum ada penanda).
            'password_changed_at' => 'datetime',
            // Enkripsi: nomor WA warga tidak boleh tersimpan polos di database;
            // accessor whatsapp() yang menangani enkripsi/dekripsinya.
        ];
    }
}
