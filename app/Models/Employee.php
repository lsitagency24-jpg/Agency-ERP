<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use BelongsToCompany, HasUuid;

    public const TYPES = ['full_time', 'part_time', 'contractual', 'daily_basis', 'intern', 'other'];
    public const STATUSES = ['active', 'on_leave', 'suspended', 'resigned', 'terminated', 'archived'];
    /** Statuses after which the linked login account must not stay usable. */
    public const ENDED = ['resigned', 'terminated', 'archived'];

    protected $fillable = [
        'company_id', 'user_id', 'employee_code', 'name', 'name_bn', 'phone', 'email', 'department_id', 'designation_id',
        'reporting_employee_id', 'joining_date', 'employment_type', 'employment_status', 'notes', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['joining_date' => 'date:Y-m-d'];
    }

    public function accessPermission(): string
    {
        return 'workforce.employee.view';
    }

    public function branchColumn(): ?string
    {
        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function reportingTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reporting_employee_id');
    }

    public function compensation(): HasMany
    {
        return $this->hasMany(CompensationProfile::class)->orderByDesc('effective_from')->orderByDesc('id');
    }
}
