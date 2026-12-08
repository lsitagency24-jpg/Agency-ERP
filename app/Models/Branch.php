<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use BelongsToCompany, HasUuid, SoftDeletes;

    protected $fillable = ['company_id', 'code', 'name', 'name_bn', 'is_primary_unit', 'address', 'phone', 'status'];

    protected function casts(): array
    {
        return ['is_primary_unit' => 'boolean'];
    }

    public function accessPermission(): string
    {
        return 'organization.branch.view';
    }

    /** Branch rows are also limited to the branches the user may see. */
    public function branchColumn(): string
    {
        return 'id';
    }
}
