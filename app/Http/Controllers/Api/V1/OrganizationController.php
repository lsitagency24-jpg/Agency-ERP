<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\JsonResponse;

/** Read-only directory in Phase 01. Create/edit arrives in Phase 02. */
class OrganizationController extends Controller
{
    public function companies(): JsonResponse
    {
        $companies = Company::query()->with('businessType')->withCount('branches')->orderBy('name')->get();

        return response()->json(['data' => $companies->map(fn (Company $c) => $this->formatCompany($c))->values()]);
    }

    public function showCompany(Company $company): JsonResponse
    {
        $company->load('businessType')->loadCount('branches');

        return response()->json(['data' => $this->formatCompany($company)]);
    }

    public function branches(): JsonResponse
    {
        $branches = Branch::query()->with('company:id,uuid,name,name_bn,code')->orderBy('name')->get();

        return response()->json(['data' => $branches->map(fn (Branch $b) => $this->formatBranch($b))->values()]);
    }

    public function showBranch(Branch $branch): JsonResponse
    {
        $branch->load('company:id,uuid,name,name_bn,code');

        return response()->json(['data' => $this->formatBranch($branch)]);
    }

    private function formatCompany(Company $c): array
    {
        return [
            'id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn,
            'status' => $c->status, 'currency' => $c->functional_currency,
            'business_type' => $c->businessType?->only(['code', 'name', 'name_bn']),
            'branches_count' => $c->branches_count ?? null,
        ];
    }

    private function formatBranch(Branch $b): array
    {
        return [
            'id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn,
            'is_primary_unit' => $b->is_primary_unit, 'status' => $b->status,
            'company' => $b->company ? ['id' => $b->company->uuid, 'code' => $b->company->code, 'name' => $b->company->name, 'name_bn' => $b->company->name_bn] : null,
        ];
    }
}
