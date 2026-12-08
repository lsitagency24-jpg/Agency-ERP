<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Models\Scopes\AccessScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Marks a model as company-owned: every query is filtered through AccessScope
 * and the owning company can never be changed after creation.
 */
trait BelongsToCompany
{
    protected static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new AccessScope);

        static::updating(function ($model) {
            if ($model->isDirty($model->companyColumn())) {
                throw new LogicException('A record cannot be moved to a different company.');
            }
        });
    }

    public function companyColumn(): string
    {
        return 'company_id';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, $this->companyColumn());
    }
}
