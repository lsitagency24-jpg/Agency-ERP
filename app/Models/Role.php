<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    protected $fillable = ['organization_id', 'key', 'name', 'name_bn', 'description', 'is_system', 'status', 'scope_limit', 'is_protected'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_protected' => 'boolean'];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }
}
