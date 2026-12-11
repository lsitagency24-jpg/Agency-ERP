<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamResult extends Model
{
    use HasUuid;

    public $timestamps = true;

    protected $table = 'edu_exam_results';

    protected $fillable = ['reference','company_id','branch_id','exam_id','student_id','revision','is_current','outcome','attendance','obtained','maximum','percent','grade','grade_point','components','correction_id','published_at'];

    protected function casts(): array
    {
        return ['components'=>'array','is_current'=>'boolean','published_at'=>'datetime'];
    }
}
