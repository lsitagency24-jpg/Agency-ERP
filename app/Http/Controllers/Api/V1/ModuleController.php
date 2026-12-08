<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Services\AuditLogger;
use App\Services\CompanyModuleService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModuleController extends Controller
{
    use GuardsScope;

    public function __construct(private AuditLogger $audit, private CompanyModuleService $service) {}

    /** The registry: what exists, and how many of the visible companies have each module switched on. */
    public function registry(): JsonResponse
    {
        $visible = Company::query()->where('status', '!=', 'archived')->pluck('id');
        $enabled = CompanyModule::withoutGlobalScopes()->where('is_enabled', true)->whereIn('company_id', $visible)
            ->selectRaw('module_id, COUNT(*) as c')->groupBy('module_id')->pluck('c', 'module_id');

        return response()->json([
            'data' => Module::query()->orderBy('phase')->orderBy('id')->get()->map(fn (Module $m) => [
                'key' => $m->key, 'name' => $m->name, 'name_bn' => $m->name_bn, 'family' => $m->family,
                'status' => $m->status, 'is_core' => $m->is_core, 'phase' => $m->phase,
                'enabled_companies_count' => (int) ($enabled[$m->id] ?? 0),
            ])->values(),
            'meta' => ['companies_count' => $visible->count()],
        ]);
    }

    public function forCompany(Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company_module.view', $company);

        return response()->json(['data' => $this->service->states($company)]);
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company_module.manage', $company);
        $this->requireOpen($company);
        $data = $request->validate([
            'modules' => ['required', 'array', 'min:1'],
            'modules.*' => ['boolean'],
        ]);

        $changes = $this->service->apply($company, array_map('boolval', $data['modules']), $request->user()->id);
        if ($changes['enabled'] || $changes['disabled']) {
            $this->audit->record('company.modules_updated', [
                'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid,
                'old' => ['disabled_or_missing' => $changes['enabled']], 'new' => ['enabled' => $changes['enabled'], 'disabled' => $changes['disabled']],
            ]);
        }

        return response()->json(['data' => $this->service->states($company), 'changes' => $changes]);
    }

    public function applyTemplate(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company_module.manage', $company);
        $this->requireOpen($company);
        $data = $request->validate(['business_type' => ['nullable', 'string', 'exists:business_types,code']]);
        $type = isset($data['business_type']) ? BusinessType::query()->where('code', $data['business_type'])->first() : null;

        $added = $this->service->applyTemplate($company, $type, $request->user()->id);
        if ($added) {
            $this->audit->record('company.module_template_applied', [
                'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid,
                'new' => ['template' => ($type ?? $company->businessType)?->code, 'added' => $added],
            ]);
        }

        return response()->json(['data' => $this->service->states($company), 'changes' => ['added' => $added]]);
    }

    private function requireOpen(Company $company): void
    {
        if ($company->status === Company::ARCHIVED) {
            $this->invalid('company_archived', 'Restore the company before changing its modules.');
        }
    }
}
