<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamRoster extends Model
{
    public $timestamps = false;

    protected $table = 'edu_exam_roster';

    protected $fillable = ['exam_id','student_id','student_code','student_name','enrollment_status','eligible','attendance','remarks','removed_reason'];

    protected function casts(): array
    {
        return ['eligible'=>'boolean'];
    }
}
