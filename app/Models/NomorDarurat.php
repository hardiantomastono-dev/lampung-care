<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Nomor darurat tambahan dari dashboard; tampil di halaman Nomor Darurat
 * sesudah nomor bawaan. */
class NomorDarurat extends Model
{
    protected $table = 'nomor_darurat';

    protected $fillable = ['nama', 'nomor', 'keterangan'];

    /** Nomor untuk href tel: hanya digit dan +. */
    public function nomorTel(): string
    {
        return preg_replace('/[^0-9+]/', '', $this->nomor);
    }
}
