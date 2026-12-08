<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessType extends Model
{
    protected $fillable = ['code', 'name', 'name_bn', 'default_modules'];

    protected function casts(): array
    {
        return ['default_modules' => 'array'];
    }
}
