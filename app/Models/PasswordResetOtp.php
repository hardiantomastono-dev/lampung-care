<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kode OTP reset kata sandi. OTP polos TIDAK PERNAH disimpan — hanya otp_hash
 * (bcrypt). */
class PasswordResetOtp extends Model
{
    protected $fillable = [
        'email',
        'otp_hash',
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

    /** OTP masih bisa dipakai: belum dipakai, belum kedaluwarsa, dan anggaran
     * tebakan per kode belum habis. */
    public function isUsable(): bool
    {
        return $this->used_at === null
            && $this->expires_at->isFuture()
            && $this->attempts < (int) config('otp.max_attempts', 5);
    }
}
