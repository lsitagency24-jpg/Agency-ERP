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

    protected $fillable = ['company_id', 'branch_id', 'kind', 'entry_date', 'category', 'party', 'description', 'amount_minor', 'status', 'void_reason', 'voided_by', 'voided_at', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount_minor' => 'integer', 'voided_at' => 'datetime'];
    }

    public function accessPermission(): string
    {
        return 'simple.entry.view';
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SimplePayment::class, 'simple_entry_id');
    }
}
