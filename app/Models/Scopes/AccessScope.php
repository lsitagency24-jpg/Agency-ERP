<?php

namespace App\Models\Scopes;

use App\Support\Access\AccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts a tenant model to the companies/branches the current user may see.
 * The model declares `accessPermission()`, the column holding the company id
 * (`companyColumn()`, default `company_id`) and, optionally, a branch column.
 */
class AccessScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $access = app(AccessService::class);
        if (AccessService::isSystem()) {
            return;
        }

        $permission = $model->accessPermission();
        $table = $model->getTable();

        $companies = $access->companyIds($permission);
        if ($companies !== null) {
            $builder->whereIn($table.'.'.$model->companyColumn(), $companies ?: [0]);
        }

        $branchColumn = method_exists($model, 'branchColumn') ? $model->branchColumn() : null;
        if ($branchColumn) {
            $branches = $access->branchIds($permission);
            if ($branches !== null) {
                $builder->whereIn($table.'.'.$branchColumn, $branches ?: [0]);
            }
        }
    }
}
