<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Services\AuditLogger;
use App\Services\SettingsResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Global -> company -> branch settings. null means "inherit from the level above". */
class CompanySettingsController extends Controller
{
    use GuardsScope;

    public function __construct(private AuditLogger $audit, private SettingsResolver $settings) {}

    public function show(Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company_settings.view', $company);

        return response()->json(['data' => $this->payload($company)]);
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company_settings.manage', $company);
        if ($company->status === Company::ARCHIVED) {
            $this->invalid('company_archived', 'Restore the company before changing its settings.');
        }
        $data = $request->validate([
            'currency' => ['sometimes', 'required', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['sometimes', 'required', 'timezone:all'],
            'preferred_locale' => ['sometimes', 'nullable', Rule::in(config('lsit.locales'))],
            'expense_threshold_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
        ]);

        DB::transaction(function () use ($data, $company, $request) {
            $actor = $request->user()->id;
            $attrs = [];
            if (isset($data['currency'])) {
                $attrs['functional_currency'] = $data['currency'];
            }
            foreach (['timezone', 'preferred_locale'] as $k) {
                if (array_key_exists($k, $data)) {
                    $attrs[$k] = $data[$k];
                }
            }
            $before = $company->only(array_keys($attrs));
            $company->fill($attrs + ['updated_by' => $actor]);
            if ($company->isDirty(array_keys($attrs))) {
                $company->save();
                [$old, $new] = $this->diff($before, $company->only(array_keys($attrs)));
                $this->audit->record('company.settings_updated', [
                    'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid, 'old' => $old, 'new' => $new,
                ]);
            }
            if (array_key_exists('expense_threshold_minor', $data)) {
                [$oldT, $newT] = $this->settings->setOverride('company', $company->id, $data['expense_threshold_minor'], $actor);
                if ($oldT !== $newT) {
                    $this->audit->record('company.expense_threshold_changed', [
                        'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid,
                        'old' => ['amount_minor' => $oldT], 'new' => ['amount_minor' => $newT],
                    ]);
                }
            }
        });

        return response()->json(['data' => $this->payload($company->refresh())]);
    }

    private function payload(Company $company): array
    {
        $own = $this->settings->own('company', $company->id);
        $effective = $this->settings->threshold($company);

        $branches = Branch::query()->where('company_id', $company->id)->where('status', '!=', 'archived')->orderBy('name')->get()
            ->map(function (Branch $b) use ($company) {
                $t = $this->settings->threshold($company, $b);

                return [
                    'id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn,
                    'override_amount_minor' => $this->settings->own('branch', $b->id),
                    'effective_amount_minor' => $t['amount_minor'], 'source' => $t['source'],
                ];
            })->values();

        return [
            'currency' => $company->functional_currency, 'timezone' => $company->timezone,
            'preferred_locale' => $company->preferred_locale, 'status' => $company->status,
            'expense_approval_threshold' => [
                'global_amount_minor' => $this->settings->globalThreshold(),
                'override_amount_minor' => $own,
                'effective_amount_minor' => $effective['amount_minor'],
                'source' => $effective['source'], 'inherited' => $own === null,
            ],
            'branches' => $branches,
        ];
    }
}
