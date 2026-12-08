<?php

namespace App\Models\Accounting;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class JournalEntry extends Model
{
    use HasUuid;

    public const DRAFT = 'draft';
    public const POSTED = 'posted';
    public const REVERSED = 'reversed';
    public const CANCELLED = 'cancelled';
    /** Statuses whose lines count in balances: a reversed entry still stands; its reversal is a separate entry. */
    public const COUNTED = [self::POSTED, self::REVERSED];

    protected $fillable = [
        'accounting_book_id', 'company_id', 'financial_period_id', 'number', 'entry_date', 'posted_date', 'reference', 'source_module', 'source_id',
        'idempotency_key', 'description', 'status', 'is_opening', 'total_minor', 'created_by', 'posted_by', 'posted_at', 'reverses_entry_id',
        'reversed_by_entry_id', 'correction_reason',
    ];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'posted_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'is_opening' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Posted history is append-only: only the status flip to "reversed" (with its link) may change a posted entry.
        static::updating(function (self $e) {
            $was = $e->getOriginal('status');
            if (in_array($was, [self::POSTED, self::REVERSED], true)) {
                $allowed = ['status', 'reversed_by_entry_id', 'updated_at'];
                $illegal = array_diff(array_keys($e->getDirty()), $allowed);
                if ($illegal || ($e->status !== self::REVERSED && $e->isDirty('status'))) {
                    throw new LogicException('A posted journal entry cannot be changed.');
                }
            }
        });
        static::deleting(function (self $e) {
            if (in_array($e->status, [self::POSTED, self::REVERSED], true)) {
                throw new LogicException('A posted journal entry cannot be deleted.');
            }
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('position');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(AccountingBook::class, 'accounting_book_id');
    }

    public function isPosted(): bool
    {
        return in_array($this->status, self::COUNTED, true);
    }
}
