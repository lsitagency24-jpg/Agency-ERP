<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    use BelongsToCompany, HasUuid;

    protected $table = 'edu_students';

    protected $fillable = ['company_id', 'branch_id', 'student_code', 'lead_id', 'source_id', 'course_id', 'batch_id', 'st_batch', 'admission_date', 'name', 'name_bn', 'father_name', 'mother_name', 'address', 'date_of_birth',
        'gender', 'religion', 'mobile', 'guardian_mobile', 'email', 'education', 'photo_path', 'party_id', 'invoice_id', 'fee_minor', 'next_payment_date', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['admission_date' => 'date:Y-m-d', 'date_of_birth' => 'date:Y-m-d', 'next_payment_date' => 'date:Y-m-d', 'fee_minor' => 'integer'];
    }

    public function accessPermission(): string
    {
        return 'education.student.view';
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }
}
