<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $fillable = ['key', 'module_key', 'name', 'is_sensitive', 'status'];

    protected function casts(): array
    {
        return ['is_sensitive' => 'boolean'];
    }
}
