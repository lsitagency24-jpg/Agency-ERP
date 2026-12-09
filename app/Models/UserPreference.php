<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserPreference extends Model
{
    protected $fillable = ['user_id', 'locale', 'theme', 'sidebar_collapsed', 'current_company_id', 'current_branch_id'];

    protected function casts(): array
    {
        return ['sidebar_collapsed' => 'boolean', 'dashboard_layout' => 'array'];
    }
}
