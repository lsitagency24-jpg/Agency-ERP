<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use HasUuid;

    protected $fillable = ['name', 'legal_name', 'base_currency', 'timezone', 'default_locale', 'status'];

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }
}
