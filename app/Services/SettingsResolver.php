<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Organization;
use App\Models\Setting;

/**
 * Global -> Company override -> Branch override. A missing row (or null value) means "inherit".
 * Money is always integer minor units.
 */
class SettingsResolver
{
    public const THRESHOLD = 'expenses.approval_threshold';
    public const MANAGER_LIMIT = 'expenses.manager_limit';

    /** @return array{amount_minor:int|null, currency:string, source:string} */
    public function threshold(Company $company, ?Branch $branch = null): array
    {
        $global = $this->globalThreshold();
        $companyValue = $this->own('company', $company->id);
        $branchValue = $branch ? $this->own('branch', $branch->id) : null;

        if ($branchValue !== null) {
            return ['amount_minor' => $branchValue, 'currency' => $company->functional_currency, 'source' => 'branch'];
        }
        if ($companyValue !== null) {
            return ['amount_minor' => $companyValue, 'currency' => $company->functional_currency, 'source' => 'company'];
        }

        return ['amount_minor' => $global, 'currency' => $company->functional_currency, 'source' => 'organization'];
    }

    /** Optional aggregate daily limit per manager (organization level, minor units) or null when not configured. */
    public function aggregateLimit(Company $company, ?Branch $branch = null): ?int
    {
        $org = Organization::query()->first();
        $row = $org ? Setting::query()->where(['scope_type' => 'organization', 'scope_id' => $org->id, 'key' => 'expenses.daily_aggregate_limit'])->first() : null;
        $v = $row?->value['amount_minor'] ?? null;

        return $v === null ? null : (int) $v;
    }

    /** The override stored exactly at this scope, or null when it inherits. */
    public function own(string $scope, int $scopeId): ?int
    {
        $row = Setting::query()->where(['scope_type' => $scope, 'scope_id' => $scopeId, 'key' => self::THRESHOLD])->first();
        $amount = $row?->value['amount_minor'] ?? null;

        return $amount === null ? null : (int) $amount;
    }

    public function globalThreshold(): int
    {
        $org = Organization::query()->first();
        $row = $org ? Setting::query()->where(['scope_type' => 'organization', 'scope_id' => $org->id, 'key' => self::THRESHOLD])->first() : null;

        return (int) ($row?->value['amount_minor'] ?? config('lsit.expense_default_threshold_minor'));
    }

    /** Set (int) or clear (null = inherit) the override at a scope. Returns [old, new]. */
    public function setOverride(string $scope, int $scopeId, ?int $amountMinor, ?int $actorId): array
    {
        $old = $this->own($scope, $scopeId);
        if ($amountMinor === null) {
            Setting::query()->where(['scope_type' => $scope, 'scope_id' => $scopeId, 'key' => self::THRESHOLD])->delete();
        } else {
            Setting::query()->updateOrCreate(
                ['scope_type' => $scope, 'scope_id' => $scopeId, 'key' => self::THRESHOLD],
                ['value' => ['amount_minor' => $amountMinor, 'applies_to' => 'manager'], 'updated_by' => $actorId]
            );
        }

        return [$old, $amountMinor];
    }

    /**
     * Manager spending limit (foundation only — no expense workflow uses it yet).
     * Order: Global -> Company -> Branch, then a per-manager override. A manager override may not exceed the
     * inherited level unless it was explicitly authorised (`allow_above` flag stored with it).
     *
     * @return array{amount_minor:int|null, currency:string, source:string, inherited_minor:int, inherited_source:string}
     */
    public function managerLimit(\App\Models\User $user, Company $company, ?Branch $branch = null): array
    {
        $base = $this->threshold($company, $branch);
        $row = Setting::query()->where(['scope_type' => 'user', 'scope_id' => $user->id, 'key' => self::MANAGER_LIMIT])->first();
        $own = $row?->value['amount_minor'] ?? null;
        $inherited = (int) $base['amount_minor'];
        $effective = $inherited;
        $source = $base['source'];
        if ($own !== null) {
            $effective = ($row->value['allow_above'] ?? false) ? (int) $own : min((int) $own, $inherited);
            $source = 'manager';
        }

        return ['amount_minor' => $effective, 'currency' => $company->functional_currency, 'source' => $source, 'inherited_minor' => $inherited, 'inherited_source' => $base['source'],
            'override_minor' => $own === null ? null : (int) $own, 'allow_above' => (bool) ($row?->value['allow_above'] ?? false)];
    }

    public function setManagerLimit(\App\Models\User $user, ?int $amountMinor, bool $allowAbove, ?int $actorId): array
    {
        $old = Setting::query()->where(['scope_type' => 'user', 'scope_id' => $user->id, 'key' => self::MANAGER_LIMIT])->first()?->value;
        if ($amountMinor === null) {
            Setting::query()->where(['scope_type' => 'user', 'scope_id' => $user->id, 'key' => self::MANAGER_LIMIT])->delete();
        } else {
            Setting::query()->updateOrCreate(['scope_type' => 'user', 'scope_id' => $user->id, 'key' => self::MANAGER_LIMIT],
                ['value' => ['amount_minor' => $amountMinor, 'allow_above' => $allowAbove], 'updated_by' => $actorId]);
        }

        return [$old, $amountMinor === null ? null : ['amount_minor' => $amountMinor, 'allow_above' => $allowAbove]];
    }
}
