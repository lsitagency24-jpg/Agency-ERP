<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyModule extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'module_id', 'is_enabled', 'enabled_at', 'config', 'updated_by'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'enabled_at' => 'datetime', 'config' => 'array'];
    }

    public function accessPermission(): string
    {
        return 'system.modules.view';
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }
}
