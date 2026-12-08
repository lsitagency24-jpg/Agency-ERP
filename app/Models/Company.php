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

    public const ACTIVE = 'active';
    public const INACTIVE = 'inactive';
    public const ARCHIVED = 'archived';

    protected $fillable = [
        'organization_id', 'business_type_id', 'code', 'name', 'name_bn', 'description', 'email', 'phone', 'whatsapp',
        'website', 'address', 'established_on', 'logo_path', 'functional_currency', 'timezone', 'preferred_locale',
        'status', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['established_on' => 'date:Y-m-d'];
    }

    /** New operational records (branches, and in later phases transactions) are only accepted while active. */
    public function acceptsOperations(): bool
    {
        return $this->status === self::ACTIVE;
    }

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
