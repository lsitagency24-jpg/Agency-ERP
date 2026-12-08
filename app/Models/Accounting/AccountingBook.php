<?php

namespace App\Models\Accounting;

use App\Models\Company;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBook extends Model
{
    use HasUuid;

    public const KIND_COMPANY = 'company';
    public const KIND_GROUP = 'group_treasury';

    protected $fillable = ['company_id', 'code', 'name', 'name_bn', 'kind', 'base_currency', 'legal_entity_status', 'initialization_status', 'opening_date', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['opening_date' => 'date:Y-m-d'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withoutGlobalScopes()->withTrashed();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function isGroup(): bool
    {
        return $this->kind === self::KIND_GROUP;
    }
}
