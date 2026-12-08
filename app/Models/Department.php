<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use BelongsToCompany, HasUuid;

    protected $fillable = ['company_id', 'branch_id', 'name', 'name_bn', 'description', 'status'];

    public function accessPermission(): string
    {
        return 'workforce.employee.view';
    }

    public function branchColumn(): ?string
    {
        return null;
    }
}
