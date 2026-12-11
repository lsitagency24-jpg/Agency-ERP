<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamComponent extends Model
{
    public $timestamps = false;

    protected $table = 'edu_exam_components';

    protected $fillable = ['exam_id','name','kind','max_marks','pass_marks','required','sort_order','examiner_employee_id'];

    protected function casts(): array
    {
        return ['required'=>'boolean'];
    }
}
