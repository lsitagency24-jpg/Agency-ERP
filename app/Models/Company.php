<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Models\Scopes\AccessScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use HasUuid, SoftDeletes;

    protected $fillable = ['organization_id', 'business_type_id', 'code', 'name', 'name_bn', 'functional_currency', 'status'];

    protected static function booted(): void
    {
        static::addGlobalScope(new AccessScope);
    }

    /** Companies are filtered on their own id. */
    public function companyColumn(): string
    {
        return 'id';
    }

    public function accessPermission(): string
    {
        return 'organization.company.view';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function businessType(): BelongsTo
    {
        return $this->belongsTo(BusinessType::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function companyModules(): HasMany
    {
        return $this->hasMany(CompanyModule::class);
    }
}
