<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class GradingRange extends Model
{
    public $timestamps = false;

    protected $table = 'edu_grading_ranges';

    protected $fillable = ['policy_id','min_percent','max_percent','grade','grade_point','is_pass','sort_order'];

    protected function casts(): array
    {
        return ['is_pass'=>'boolean'];
    }
}
