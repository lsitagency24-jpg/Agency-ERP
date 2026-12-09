<?php

namespace App\Services\SimpleAccounts;

use App\Models\Company;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;

/**
 * Editable starting categories and a "Cash in Hand" account per company. Seeds a company only when it has none of
 * that kind yet, so anything an administrator edited, archived or removed is never recreated. Configuration only,
 * never financial records.
 */
class FinanceDefaults
{
    /** @return array{categories:int,accounts:int} */
    public function seedCompany(Company $company): array
    {
        $cfg = config('lsit.finance_templates');
        $n = ['categories' => 0, 'accounts' => 0];

        foreach (['income' => $cfg['income'][$company->code] ?? [], 'expense' => $cfg['expense_common']] as $kind => $set) {
            if (! $set || SimpleCategory::withoutGlobalScopes()->where('company_id', $company->id)->where('kind', $kind)->exists()) {
                continue;
            }
            $order = 0;
            foreach ($set as $name => $bn) {
                SimpleCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'kind' => $kind, 'name' => $name, 'name_bn' => $bn, 'sort_order' => ++$order * 10]);
                $n['categories']++;
            }
        }
        if (! SimpleAccount::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            SimpleAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cash in Hand', 'name_bn' => 'হাতে নগদ', 'type' => 'cash', 'currency' => $company->functional_currency ?: 'BDT']);
            $n['accounts']++;
        }

        return $n;
    }

    public function seedAll(): array
    {
        $t = ['categories' => 0, 'accounts' => 0];
        foreach (Company::withoutGlobalScopes()->where('status', '!=', 'archived')->get() as $c) {
            foreach ($this->seedCompany($c) as $k => $v) {
                $t[$k] += $v;
            }
        }

        return $t;
    }
}
