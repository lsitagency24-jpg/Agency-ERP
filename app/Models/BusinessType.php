<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessType extends Model
{
    protected $fillable = ['code', 'name', 'name_bn', 'description', 'description_bn', 'default_modules', 'status'];

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function companies(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Company::class);
    }

    protected function casts(): array
    {
        return ['default_modules' => 'array'];
    }
}
