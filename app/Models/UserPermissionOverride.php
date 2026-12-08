<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserPermissionOverride extends Model
{
    protected $fillable = ['user_id', 'permission_id', 'effect', 'scope_type', 'company_id', 'branch_id', 'scope_key', 'granted_by'];

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }
}
