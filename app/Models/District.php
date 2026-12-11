<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class District extends Model
{
    protected $fillable = [
        'name',
        'kemendagri_code',
        'postal_code',
    ];

    public function villages(): HasMany
    {
        return $this->hasMany(Village::class);
    }
}
