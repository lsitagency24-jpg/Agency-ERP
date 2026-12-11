<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamCorrection extends Model
{
    use HasUuid;

    public $timestamps = true;

    protected $table = 'edu_exam_corrections';

    protected $fillable = ['company_id','branch_id','exam_id','student_id','result_id','reason','changes','status','requested_by','decided_by','decided_at','decision_note','new_result_id'];

    protected function casts(): array
    {
        return ['changes'=>'array','decided_at'=>'datetime'];
    }
}
