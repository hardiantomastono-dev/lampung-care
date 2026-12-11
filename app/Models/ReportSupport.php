<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportSupport extends Model
{
    /** Satu baris = satu dukungan untuk satu laporan: dukungan diikat ke AKUN
     * (user_id, unik per laporan+akun) — akun sama di browser mana pun hanya
     * sekali. */
    protected $fillable = [
        'report_id',
        'token_hash',
        'ip_hash',
    ];

    protected $hidden = [
        'user_id',
        'token_hash',
        'ip_hash',
    ];

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /** Akun pendukung (null untuk dukungan lama era cookie). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
