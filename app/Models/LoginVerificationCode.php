<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kode verifikasi MASUK 6 digit. Tabel terpisah dari kode verifikasi registrasi dan
 * OTP reset — lihat migrasi. Kode polos tidak pernah disimpan, hanya code_hash
 * (bcrypt). */
class LoginVerificationCode extends Model
{
    protected $fillable = [
        'email',
        'code_hash',
        'expires_at',
        'attempts',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /** Kode masih bisa dipakai: belum dipakai, belum kedaluwarsa, dan anggaran
     * tebakan per kode belum habis. */
    public function isUsable(): bool
    {
        return $this->used_at === null
            && $this->expires_at->isFuture()
            && $this->attempts < (int) config('otp.max_attempts', 5);
    }
}
