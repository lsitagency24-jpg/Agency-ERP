<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class JournalLine extends Model
{
    protected $fillable = ['journal_entry_id', 'accounting_book_id', 'account_id', 'branch_id', 'debit_minor', 'credit_minor', 'currency', 'transaction_amount_minor', 'exchange_rate', 'description', 'position'];

    protected static function booted(): void
    {
        $locked = fn (self $l) => JournalEntry::query()->whereKey($l->journal_entry_id)->whereIn('status', JournalEntry::COUNTED)->exists();
        static::updating(function (self $l) use ($locked) {
            if ($locked($l)) {
                throw new LogicException('Lines of a posted journal entry cannot be changed.');
            }
        });
        static::deleting(function (self $l) use ($locked) {
            if ($locked($l)) {
                throw new LogicException('Lines of a posted journal entry cannot be deleted.');
            }
        });
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
