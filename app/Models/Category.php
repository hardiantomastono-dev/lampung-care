<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Category extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'sort_order',
    ];

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function institution(): HasOne
    {
        return $this->hasOne(Institution::class);
    }
}
