<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentHistory extends Model
{
    protected $table = 'assignment_history';

    public $timestamps = false;

    protected $fillable = ['user_id', 'action', 'role_key', 'scope_type', 'company_id', 'branch_id', 'actor_user_id', 'meta', 'occurred_at'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'occurred_at' => 'datetime'];
    }
}
