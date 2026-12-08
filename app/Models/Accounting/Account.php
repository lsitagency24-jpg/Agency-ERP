<?php

namespace App\Models\Accounting;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A ledger account of the chart of accounts (table: chart_of_accounts). */
class Account extends Model
{
    use HasUuid;

    protected $table = 'chart_of_accounts';

    protected $fillable = [
        'accounting_book_id', 'parent_id', 'code', 'name', 'name_bn', 'account_class', 'subtype', 'normal_balance',
        'allow_posting', 'is_control', 'is_system', 'description', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return ['allow_posting' => 'boolean', 'is_control' => 'boolean', 'is_system' => 'boolean', 'is_active' => 'boolean'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(AccountingBook::class, 'accounting_book_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function hasPostings(): bool
    {
        return JournalLine::query()->where('account_id', $this->id)->exists();
    }
}
