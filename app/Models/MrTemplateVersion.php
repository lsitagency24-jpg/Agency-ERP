<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** Monthly report row (LSIT-010H-01). No global scope: MonthlyReportService applies company and branch rules to every query. */
class MrTemplateVersion extends Model
{
    use HasUuid;

    protected $table = 'mr_template_versions';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['structure'=>'array'];
    }
}
