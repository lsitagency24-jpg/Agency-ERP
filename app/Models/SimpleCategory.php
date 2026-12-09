<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SimpleCategory extends Model
{
    use BelongsToCompany, HasUuid;

    protected $fillable = ['company_id', 'branch_id', 'kind', 'parent_id', 'name', 'name_bn', 'description', 'reporting_group', 'source_module', 'sort_order', 'status', 'created_by'];

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
