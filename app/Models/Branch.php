<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use BelongsToCompany, HasUuid, SoftDeletes;

    public const TYPES = ['head_office', 'branch_office', 'training_center', 'operational_unit', 'other'];

    protected $fillable = [
        'company_id', 'code', 'name', 'name_bn', 'branch_type', 'is_primary_unit', 'address', 'phone', 'email',
        'opened_on', 'status', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['is_primary_unit' => 'boolean', 'opened_on' => 'date:Y-m-d'];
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
