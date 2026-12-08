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
}
