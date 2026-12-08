<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'branch_id', 'name', 'name_bn'];

    public function accessPermission(): string
    {
        return 'organization.branch.view';
    }

    public function branchColumn(): ?string
    {
        return null;
    }
}
