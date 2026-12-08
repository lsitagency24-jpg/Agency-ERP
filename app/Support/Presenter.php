<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;

/** Stable API shapes. Public ids are ULIDs; storage paths and internal ids never leave the server. */
class Presenter
{
    public static function company(Company $c, bool $detail = false): array
    {
        $row = [
            'id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn,
            'status' => $c->status,
            'business_type' => $c->relationLoaded('businessType') && $c->businessType ? self::typeRef($c->businessType) : null,
            'currency' => $c->functional_currency, 'timezone' => $c->timezone, 'preferred_locale' => $c->preferred_locale,
            'email' => $c->email, 'phone' => $c->phone, 'whatsapp' => $c->whatsapp, 'website' => $c->website,
            'has_logo' => (bool) $c->logo_path,
            'logo_version' => $c->logo_path ? $c->updated_at?->timestamp : null,
            'branches_count' => $c->branches_count ?? null,
            'created_at' => $c->created_at?->utc()->toIso8601String(),
            'updated_at' => $c->updated_at?->utc()->toIso8601String(),
        ];
        if ($detail) {
            $row += [
                'description' => $c->description, 'address' => $c->address,
                'established_on' => $c->established_on?->format('Y-m-d'),
            ];
        }

        return $row;
    }

    public static function branch(Branch $b): array
    {
        return [
            'id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn,
            'branch_type' => $b->branch_type, 'is_primary_unit' => $b->is_primary_unit, 'status' => $b->status,
            'address' => $b->address, 'phone' => $b->phone, 'email' => $b->email,
            'opened_on' => $b->opened_on?->format('Y-m-d'),
            'company' => $b->relationLoaded('company') && $b->company ? [
                'id' => $b->company->uuid, 'code' => $b->company->code, 'name' => $b->company->name,
                'name_bn' => $b->company->name_bn, 'status' => $b->company->status,
            ] : null,
            'created_at' => $b->created_at?->utc()->toIso8601String(),
            'updated_at' => $b->updated_at?->utc()->toIso8601String(),
        ];
    }

    public static function typeRef(BusinessType $t): array
    {
        return ['code' => $t->code, 'name' => $t->name, 'name_bn' => $t->name_bn, 'status' => $t->status];
    }

    public static function meta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(), 'total' => $paginator->total(),
        ];
    }
}
