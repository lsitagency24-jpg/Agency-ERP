<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class GradingPolicy extends Model
{
    use HasUuid;

    public $timestamps = true;

    protected $table = 'edu_grading_policies';

    protected $fillable = ['company_id','name','status','effective_from','is_default','course_ids'];

    protected function casts(): array
    {
        return ['course_ids'=>'array','is_default'=>'boolean','effective_from'=>'date:Y-m-d'];
    }
}
