<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** LSIT-010I-2. No global scope: OfficeService applies company and branch rules to every query. */
class EduOfficeRecord extends Model
{
    use HasUuid;

    protected $table = 'edu_office_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['on_date' => 'date:Y-m-d'];
    }
}
