<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamMark extends Model
{
    public $timestamps = true;

    protected $table = 'edu_exam_marks';

    protected $fillable = ['exam_id','student_id','component_id','attendance','marks'];

    protected function casts(): array
    {
        return [];
    }
}
