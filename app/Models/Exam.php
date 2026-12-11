<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class Exam extends Model
{
    use HasUuid;

    public $timestamps = true;

    protected $table = 'edu_exams';

    protected $fillable = ['company_id','branch_id','course_id','batch_id','category_id','grading_policy_id','code','name','exam_date','start_time','end_time','venue','examiner_employee_id','pass_percent','instructions','notes','status','result_status','snapshot','finalized_at','cancel_reason','retake_of_exam_id','attempt_type','attempt_no','submitted_by','submitted_at','approved_by','approved_at','published_by','published_at','version','created_by'];

    protected function casts(): array
    {
        return ['exam_date'=>'date:Y-m-d','snapshot'=>'array','finalized_at'=>'datetime','submitted_at'=>'datetime','approved_at'=>'datetime','published_at'=>'datetime'];
    }
}
