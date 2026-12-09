<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SimpleEntry extends Model
{
    use BelongsToCompany, HasUuid;

    public const INCOME = 'income';
    public const EXPENSE = 'expense';

    protected $fillable = ['company_id', 'branch_id', 'kind', 'entry_date', 'category', 'party', 'description', 'amount_minor', 'status', 'void_reason', 'voided_by', 'voided_at', 'created_by',
        'txn_no', 'category_id', 'subcategory_id', 'nature', 'account_id', 'payment_method', 'reference', 'idempotency_key', 'corrects_id', 'approval', 'approval_note', 'policy_snapshot', 'split_flag', 'recurring_id', 'recurring_due', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount_minor' => 'integer', 'voided_at' => 'datetime', 'policy_snapshot' => 'array', 'split_flag' => 'boolean', 'decided_at' => 'datetime'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function categoryRef(): BelongsTo
    {
        return $this->belongsTo(SimpleCategory::class, 'category_id');
    }

    public function subcategoryRef(): BelongsTo
    {
        return $this->belongsTo(SimpleCategory::class, 'subcategory_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SimpleAccount::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SimplePayment::class, 'simple_entry_id');
    }
}
