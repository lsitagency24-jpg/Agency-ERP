<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Course extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'courses';

    protected $fillable = ['company_id', 'category_id', 'code', 'name', 'name_bn', 'description', 'duration_value', 'duration_unit', 'total_classes', 'fee_minor', 'currency', 'all_branches', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['all_branches' => 'boolean'];
    }

    public function accessPermission(): string
    {
        return 'education.course.view';
    }
}
