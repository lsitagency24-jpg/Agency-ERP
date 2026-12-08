<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Module extends Model
{
    protected $fillable = ['key', 'name', 'name_bn', 'description', 'is_core', 'status', 'phase'];

    protected function casts(): array
    {
        return ['is_core' => 'boolean'];
    }
}
