<?php

namespace App\Services\Education;

use App\Models\Company;
use App\Models\CourseCategory;

/** Editable starting course categories. Seeds a listed company only when it has no category at all, so edits and archives are never undone. */
class EducationDefaults
{
    public function seedAll(): int
    {
        $n = 0;
        foreach ((array) config('lsit.education_templates.categories', []) as $code => $set) {
            $company = Company::withoutGlobalScopes()->where('code', $code)->first();
            if (! $company || CourseCategory::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
                continue;
            }
            $order = 0;
            foreach ($set as $name => $bn) {
                CourseCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'code' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name)), 'name' => $name, 'name_bn' => $bn, 'sort_order' => ++$order * 10]);
                $n++;
            }
        }

        return $n;
    }
}
