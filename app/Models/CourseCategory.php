<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class CourseCategory extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'course_categories';

    protected $fillable = ['company_id', 'code', 'name', 'name_bn', 'sort_order', 'status', 'created_by'];

    protected function casts(): array
    {
        return [];
    }

    public function accessPermission(): string
    {
        return 'education.course.view';
    }
}
