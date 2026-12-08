<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CompensationProfile extends Model
{
    use BelongsToCompany, HasUuid;

    public const TYPES = ['fixed_monthly', 'daily_wage', 'commission', 'combined'];

    protected $fillable = [
        'employee_id', 'company_id', 'salary_type', 'monthly_amount_minor', 'daily_rate_minor', 'commission', 'currency',
        'effective_from', 'effective_to', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['commission' => 'array', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d'];
    }

    public function accessPermission(): string
    {
        return 'workforce.compensation.view';
    }

    public function branchColumn(): ?string
    {
        return null;
    }
}
