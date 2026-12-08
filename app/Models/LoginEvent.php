<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only record of sign-in/out and account-security events. Never holds secrets. */
class LoginEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'event', 'ip_address', 'user_agent', 'session_ref', 'meta', 'occurred_at'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'occurred_at' => 'datetime'];
    }
}
