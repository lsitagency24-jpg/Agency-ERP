<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** LSIT-010I. No global scope: the Staff services apply company and branch rules to every query. */
class EduSalaryPayment extends Model
{
    use HasUuid;

    protected $table = 'edu_salary_payments';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'check_in_at' => 'datetime', 'check_out_at' => 'datetime', 'joined_on' => 'date:Y-m-d', 'paid_on' => 'date:Y-m-d', 'close_date' => 'date:Y-m-d', 'given_on' => 'date:Y-m-d'];
    }
}
