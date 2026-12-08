<?php

namespace App\Models\Accounting;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class FinancialPeriod extends Model
{
    use HasUuid;

    protected $fillable = ['accounting_book_id', 'fiscal_year_id', 'name', 'starts_on', 'ends_on', 'status', 'closed_by', 'closed_at', 'reopen_reason', 'reopened_by', 'reopened_at'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
    }
}
