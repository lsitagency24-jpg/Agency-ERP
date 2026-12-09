<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ClassBatch extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'class_batches';

    protected $fillable = ['company_id', 'branch_id', 'course_id', 'code', 'name', 'instructor_employee_id', 'start_date', 'expected_end_date', 'class_days', 'class_time_start', 'class_time_end', 'capacity', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'expected_end_date' => 'date'];
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }

    public function accessPermission(): string
    {
        return 'education.batch.view';
    }
}
