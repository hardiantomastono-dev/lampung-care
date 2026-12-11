<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportStatusHistory extends Model
{
    protected $fillable = [
        'report_id',
        'status',
        'note',
        // OWASP #14 (ZIP #34): siapa admin yang mengubah status + dari
        // IP mana. Nullable — entri sistem ("Laporan diterima") dan
        // entri lama tidak punya admin pelaku.
        'admin_id',
        // H19-M3: snapshot nama/email admin pelaku (lihat
        // AdminAuditLog) — riwayat status tetap bisa menjawab
        // "siapa" sesudah akun admin dihapus.
        'admin_name',
        'admin_email',
        'ip_address',
    ];

    protected static function booted(): void
    {
        // H19-M3: isi snapshot otomatis tiap entri ber-admin_id
        // dibuat, dari jalur mana pun (approve/tolak/return/edit/
        // analisis), tanpa mengubah tiap pemanggil.
        static::creating(function (ReportStatusHistory $history) {
            if ($history->admin_id !== null && $history->admin_name === null) {
                $pelaku = User::whereKey($history->admin_id)->first(['name', 'email']);
                $history->admin_name = $pelaku?->name;
                $history->admin_email = $pelaku?->email;
            }
        });
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /** Admin yang melakukan perubahan status ini (null bila sistem). */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** Catatan untuk tampilan PUBLIK (Lacak/Riwayat): baris lama bisa memuat alasan
     * return internal + bahasa surat pengantar di note; potong bagian itu supaya
     * alasan internal tidak tampil ke warga. */
    public function notePublik(): ?string
    {
        if ($this->note === null) {
            return null;
        }

        $pos = strpos($this->note, ' — surat pengantar mungkin sudah dicetak. Alasan:');

        $note = $pos === false ? $this->note : substr($this->note, 0, $pos).' untuk pemeriksaan ulang.';

        // H20-r21: baris lama (sebelum perbaikan) bisa memuat frasa
        // internal "pemeriksaan AI" / "pemeriksaan (Mode Aturan)" —
        // netralkan untuk tampilan publik; admin tetap note mentah.
        return str_replace(
            ['pemeriksaan AI', 'pemeriksaan (Mode Aturan)'],
            'pemeriksaan awal',
            $note
        );
    }

    /** Catatan timeline untuk staf ini — alasan return internal (baris lama) hanya
     * terbaca pemeriksa (Admin/Moderator); Pengamat/Petugas membaca versi generik
     * yang sama seperti publik. */
    public function noteUntuk(?User $staf): ?string
    {
        if ($staf !== null && $staf->bolehLihatAlasanInternal()) {
            return $this->note;
        }

        return $this->notePublik();
    }

    /** Nama pelaku untuk tampilan: akun hidup, else snapshot M3. */
    public function namaPelaku(): ?string
    {
        return $this->admin?->name ?? $this->admin_name;
    }
}
