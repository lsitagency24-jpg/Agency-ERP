<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Monthly report row (LSIT-010H-01). No global scope: MonthlyReportService applies company and branch rules to every query. */
class MrReport extends Model
{
    use HasUuid;

    protected $table = 'mr_reports';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data'=>'array','sources'=>'array','period_from'=>'date:Y-m-d','period_to'=>'date:Y-m-d','submitted_at'=>'datetime','approved_at'=>'datetime','refreshed_at'=>'datetime'];
    }
}
