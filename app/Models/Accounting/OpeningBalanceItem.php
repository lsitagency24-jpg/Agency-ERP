<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpeningBalanceItem extends Model
{
    protected $fillable = ['opening_balance_batch_id', 'account_id', 'branch_id', 'debit_minor', 'credit_minor', 'memo'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
