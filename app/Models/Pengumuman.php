<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Pengumuman beranda; hanya yang aktif dan belum kedaluwarsa yang tampil ke publik. */
class Pengumuman extends Model
{
    // Pluralizer Laravel mengubah "pengumuman" menjadi "pengumumen"
    // (akhiran -man → -men) — tabelnya tetap "pengumuman".
    protected $table = 'pengumuman';

    protected $fillable = [
        'title',
        'body',
        'is_active',
        // Hunt 21 r10: tanggal kedaluwarsa (null = tanpa batas).
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    /** Hanya pengumuman yang aktif yang boleh tampil di halaman publik. */
    public function scopeActive(Builder $query): Builder
    {
        // Hunt 21 r10: aktif DAN belum kedaluwarsa yang tampil di
        // beranda / menghitung kuota 5 pengumuman aktif.
        return $query->where('is_active', true)
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /** Sudah lewat tanggal kedaluwarsanya (r10)? */
    public function sudahKedaluwarsa(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now());
    }
}
