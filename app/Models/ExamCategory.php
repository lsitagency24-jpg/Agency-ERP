<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Exams module row. No global access scope: ExamService applies company, branch and examiner rules to every query. */
class ExamCategory extends Model
{
    use HasUuid;

    public $timestamps = true;

    protected $table = 'edu_exam_categories';

    protected $fillable = ['company_id','code','name','name_bn','status','sort_order','course_ids','defaults'];

    protected function casts(): array
    {
        return ['course_ids'=>'array','defaults'=>'array'];
    }
}
