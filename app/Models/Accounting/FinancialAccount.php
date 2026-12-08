<?php

namespace App\Models\Accounting;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash / bank / mobile-money account. It has NO balance column: the balance is always derived from the ledger. */
class FinancialAccount extends Model
{
    use HasUuid;

    public const TYPES = ['cash_in_hand', 'office_cash_counter', 'petty_cash', 'bank', 'bkash', 'nagad', 'rocket', 'other_mfs', 'other'];

    protected $fillable = ['accounting_book_id', 'company_id', 'branch_id', 'account_id', 'type', 'display_name', 'provider', 'masked_identifier', 'responsible_user_id', 'currency', 'status', 'description', 'created_by'];

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(AccountingBook::class, 'accounting_book_id');
    }
}
