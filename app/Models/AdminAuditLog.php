<?php

namespace App\Models;

use App\Support\ImmediateTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/** Jejak audit aksi admin sensitif: ganti kata sandi admin, ubah pengaturan
 * aksen/glass, aksi cerita (buat/ubah/hapus/terbit/tarik), dan aksi laporan:
 * setujui, tolak, tandai selesai, kembalikan, dan ubah laporan. */
class AdminAuditLog extends Model
{
    /** Tidak ada kolom updated_at — lihat migrasi. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_id',
        // H19-M3: snapshot nama/email pelaku saat audit ditulis —
        // menghapus akun admin (FK nullOnDelete) tidak lagi
        // menganonimkan jejak auditnya.
        'admin_name',
        'admin_email',
        'aksi',
        'detail',
        'ip_address',
    ];

    /** Label manusia untuk kunci aksi snake_case: kunci mentah seperti 'masuk_admin'
     * JANGAN PERNAH tampil di layar — halaman Riwayat Audit memakai label ini di
     * dropdown filter dan di badge tiap entri. */
    public const LABEL_AKSI = [
        'masuk_admin' => 'Masuk Admin',
        // Hunt 22 M8: login akun demo juri (tanpa kode) ikut teraudit.
        'masuk_demo' => 'Masuk Demo Juri',
        // Hunt 22 r07: lockout login admin tercapai (bukan tiap kegagalan).
        'lockout_login_admin' => 'Lockout Login Admin',
        // Hunt 21 r04 + Hunt 22 r16: admin tidak punya kode masuk —
        // label jujurnya tebakan kode ke email admin.
        'kode_masuk_admin_hangus' => 'Tebakan Kode ke Email Admin',
        'keluar_admin' => 'Keluar Admin',
        'bersihkan_riwayat_audit' => 'Bersihkan Riwayat Audit',
        'ganti_email' => 'Ganti Email',
        'ganti_kata_sandi' => 'Ganti Kata Sandi',
        'ubah_nama_admin' => 'Ubah Nama Admin',
        'ubah_foto_profil_admin' => 'Ubah Foto Profil Admin',
        'setujui_laporan' => 'Setujui Laporan',
        'tolak_laporan' => 'Tolak Laporan',
        'selesai_laporan' => 'Selesaikan Laporan',
        'kembalikan_laporan' => 'Kembalikan Laporan',
        'sembunyikan_laporan' => 'Sembunyikan Laporan',
        'tampilkan_laporan' => 'Tampilkan Laporan',
        'ubah_laporan' => 'Ubah Laporan',
        'ganti_foto_laporan' => 'Ganti Foto Laporan',
        'ubah_warna_aksen' => 'Ubah Warna Aksen',
        'ubah_glass_frost' => 'Ubah Glass Frost',
        // ZIP #123: ambang peringatan pola dashboard.
        'ubah_peringatan_pola' => 'Ubah Peringatan Pola',
        'buat_cerita' => 'Buat Cerita',
        'ubah_cerita' => 'Ubah Cerita',
        'hapus_cerita' => 'Hapus Cerita',
        'terbit_cerita' => 'Terbitkan Cerita',
        'tarik_cerita' => 'Tarik Cerita',
        // H13 (fitur hapus laporan, ZIP #69): hapus permanen laporan
        // + foto + relasinya oleh admin.
        'hapus_laporan' => 'Hapus Laporan',
        // Pengumuman beranda (ZIP #76; hapus permanen ZIP #87).
        'buat_pengumuman' => 'Buat Pengumuman',
        'ubah_pengumuman' => 'Ubah Pengumuman',
        'aktifkan_pengumuman' => 'Aktifkan Pengumuman',
        'nonaktifkan_pengumuman' => 'Nonaktifkan Pengumuman',
        'hapus_pengumuman' => 'Hapus Pengumuman',
        // Kelola Admin khusus Admin Utama (ZIP #89); ubah peran
        // staf ditambah ZIP #94.
        'buat_admin' => 'Buat Admin',
        'hapus_admin' => 'Hapus Admin',
        'ubah_peran_admin' => 'Ubah Peran Admin',
        // Hunt 21 M6: Admin Utama mengoreksi email staf.
        'koreksi_email_admin' => 'Koreksi Email Admin',
        // H19-r03: konfirmasi kata sandi gagal beruntun (lockout).
        'konfirmasi_sandi_gagal_beruntun' => 'Konfirmasi Kata Sandi Gagal Beruntun',
        // H20-M1/M2: cetak surat pengantar + ekspor CSV teraudit.
        'buka_surat_pengantar' => 'Buka Surat Pengantar',
        // Hunt 27 C-r11: halaman surat mencatat sesudah dialog
        // cetak + konfirmasi admin; detail audit membedakan
        // POST terkonfirmasi vs tanpa konfirmasi dialog.
        'cetak_surat_pengantar' => 'Cetak Surat Pengantar Tercatat',
        'minta_ganti_email' => 'Minta Ganti Email',
        'ekspor_laporan' => 'Ekspor Laporan (CSV)',
        'analisis_ulang_laporan' => 'Analisis Ulang Laporan',
        // ZIP #122: keputusan admin atas tanda laporan mirip.
        'abaikan_laporan_mirip' => 'Abaikan Laporan Mirip',
        'gabungkan_laporan_mirip' => 'Gabungkan Laporan Mirip',
    ];

    /** Label tampil untuk satu kunci aksi. Kunci yang belum dikenal (mis. aksi baru
     * yang belum dipetakan) diubah jadi kata-kata berhuruf kapital — kunci mentah
     * tidak pernah bocor ke layar. */
    public static function labelAksi(string $aksi): string
    {
        if (isset(self::LABEL_AKSI[$aksi])) {
            return self::LABEL_AKSI[$aksi];
        }

        return implode(' ', array_map(
            static fn (string $kata): string => mb_strtoupper(mb_substr($kata, 0, 1)).mb_substr($kata, 1),
            explode('_', $aksi)
        ));
    }

    /** Catat satu aksi admin sensitif. Detail bebas (judul/nilai baru) tapi tidak
     * boleh berisi data rahasia; kegagalan catat di dalam transaksi dilempar ulang
     * supaya tidak ada aksi tanpa jejak. */
    public static function catat(int $adminId, string $aksi, ?string $detail = null): ?static
    {
        try {
            // H19-M3: snapshot nama/email pelaku SEKARANG, selagi
            // akunnya masih ada.
            $pelaku = User::whereKey($adminId)->first(['name', 'email']);

            return static::create([
                'admin_id' => $adminId,
                'admin_name' => $pelaku?->name,
                'admin_email' => $pelaku?->email,
                'aksi' => $aksi,
                'detail' => $detail,
                'ip_address' => request()->ip(),
            ]);
        } catch (\Throwable $e) {
            // Di dalam ImmediateTransaction::run(), lempar ulang — pemanggil harus
            // me-retry bila transien atau me-rollback aksinya, supaya tidak ada
            // aksi tanpa jejak.
            if (ImmediateTransaction::sedangBerjalan()) {
                throw $e;
            }

            try {
                Log::critical('Gagal menulis jejak audit admin (H12-M11) — aksi sudah terjadi tanpa jejak di tabel.', [
                    'admin_id' => $adminId,
                    'aksi' => $aksi,
                    'detail' => $detail !== null ? mb_substr($detail, 0, 200) : null,
                    'jenis' => class_basename($e),
                ]);
            } catch (\Throwable) {
                // Log sendiri gagal (mis. disk penuh): tidak ada lagi
                // yang bisa dilakukan dari sini; jangan ubah kegagalan
                // tulis audit menjadi 500 baru.
            }

            return null;
        }
    }

    /** Detail audit untuk staf ini — alasan return internal di detail
     * 'kembalikan_laporan' tidak terbaca Pengamat (audit.lihat): bagian "Alasan:
     * ..." dipotong. Hunt 31 C-r02: penanda idempotensi cetak
     * "[percobaan-cetak:<hash>]" juga disembunyikan dari tampilan
     * untuk SEMUA peran (tetap utuh di kolom detail database).
     * Hunt 32 A-r07: penghapusan penanda HANYA untuk aksi
     * 'cetak_surat_pengantar' dan HANYA penanda di AKHIR detail
     * (posisi yang ditulis cetakSuratPengantar) — pola serupa di
     * teks bebas staf (alasan tolak/kembalikan, judul, nama) pada
     * aksi lain tampil utuh, bukan disunting dari bukti audit. */
    public function detailUntuk(?User $staf): ?string
    {
        if ($this->detail === null) {
            return null;
        }

        $detail = $this->detail;

        if ($this->aksi === 'cetak_surat_pengantar') {
            $detail = trim((string) preg_replace(
                '/\s*\[percobaan-cetak:[0-9a-f]{64}\]\s*$/',
                '',
                $detail
            ));
        }

        if ($staf !== null && $staf->bolehLihatAlasanInternal()) {
            return $detail === '' ? null : $detail;
        }

        $pos = strpos($detail, 'Alasan:');

        if ($pos === false) {
            return $detail === '' ? null : $detail;
        }

        return rtrim(substr($detail, 0, $pos)).' (alasan internal disembunyikan untuk peran Anda)';
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** Nama pelaku untuk tampilan: akun hidup, else snapshot M3. */
    public function namaPelaku(): string
    {
        return $this->admin?->name ?? $this->admin_name ?? 'Admin terhapus';
    }

    /** Email pelaku untuk tampilan: akun hidup, else snapshot M3. */
    public function emailPelaku(): ?string
    {
        return $this->admin?->email ?? $this->admin_email;
    }
}
