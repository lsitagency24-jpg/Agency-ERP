<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\UserPreference;
use App\Services\AuditLogger;
use App\Services\Overview\CeoOverviewService;
use App\Services\Overview\OverviewFilters;
use App\Services\UserAccess;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CEO / Super Admin business overview. Read-only aggregation; the only write is the user's own display preferences. */
class CeoOverviewController extends Controller
{
    public function __construct(private CeoOverviewService $overview, private AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        $request->validate([
            'range' => ['nullable', 'string', 'max:20'], 'from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10'],
            'company' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'business_type' => ['nullable', 'string', 'max:60'],
            'manager' => ['nullable', 'string', 'size:26'], 'category' => ['nullable', 'string', 'max:60'], 'source' => ['nullable', 'string', 'max:60'],
            'sections' => ['nullable', 'string', 'max:200'], 'refresh' => ['nullable', 'boolean'],
        ]);
        $filters = OverviewFilters::fromArray($request->query());
        $sections = array_values(array_intersect(array_filter(explode(',', (string) $request->query('sections', ''))) ?: config('overview.sections'), config('overview.sections')));

        return response()->json($this->overview->overview($request->user(), $filters, $sections, $request->boolean('refresh')));
    }

    /** Options for the filter bar, limited to what the user may see. */
    public function filters(Request $request): JsonResponse
    {
        $companies = Company::query()->where('status', '!=', 'archived')->with('businessType')->orderBy('name')->get();
        $branches = Branch::query()->where('status', '!=', 'archived')->orderBy('name')->get();
        $ids = $companies->pluck('id');
        $types = BusinessType::query()->whereIn('id', $companies->pluck('business_type_id')->unique())->orderBy('name')->get(['code', 'name', 'name_bn']);
        $byId = $companies->keyBy('id');
        $managers = app(\App\Support\Access\AccessService::class)->hasAnywhere('workforce.manager.view')
            ? app(UserAccess::class)->scopeQuery(User::query(), 'identity.user.view')->where('users.status', '!=', 'archived')
                ->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->whereIn('key', ['company_manager', 'branch_manager'])))
                ->orderBy('users.name')->limit(200)->get(['users.uuid', 'users.name', 'users.name_bn'])->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name, 'name_bn' => $u->name_bn])->all()
            : [];

        return response()->json(['data' => [
            'ranges' => config('overview.ranges'),
            'companies' => $companies->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn, 'business_type' => $c->businessType?->code])->values(),
            'branches' => $branches->filter(fn ($b) => $ids->contains($b->company_id))->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn, 'company' => $byId[$b->company_id]->uuid])->values(),
            'business_types' => $types,
            'managers' => $managers,
            'categories' => [], 'lead_sources' => [],
            'category_note' => 'Categories and lead sources appear here when their modules exist.',
        ]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->prefs($request)]);
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sections' => ['sometimes', 'array', 'max:20'], 'sections.*' => ['string', Rule::in(config('overview.sections'))],
            'hidden' => ['sometimes', 'array', 'max:20'], 'hidden.*' => ['string', Rule::in(config('overview.sections'))],
            'range' => ['sometimes', 'string', Rule::in(array_diff(config('overview.ranges'), ['custom']))],
            'company' => ['sometimes', 'nullable', 'string', 'size:26'],
            'density' => ['sometimes', Rule::in(['compact', 'detailed'])],
            'collapsed' => ['sometimes', 'array', 'max:20'], 'collapsed.*' => ['string', Rule::in(config('overview.sections'))],
        ]);
        if (! empty($d['company']) && ! Company::query()->where('uuid', $d['company'])->where('status', '!=', 'archived')->exists()) {
            throw new RuleViolation('invalid_company', 'Company not found.', 422);
        }
        $pref = UserPreference::query()->firstOrCreate(['user_id' => $request->user()->id]);
        $pref->forceFill(['dashboard_layout' => array_merge($pref->dashboard_layout ?? [], $d)])->save();
        $this->audit->record('user.preferences_updated', ['subject_type' => 'user', 'subject_id' => $request->user()->uuid, 'new' => ['dashboard_layout' => array_keys($d)]]);

        return response()->json(['data' => $this->prefs($request)]);
    }

    public function resetPreferences(Request $request): JsonResponse
    {
        UserPreference::query()->where('user_id', $request->user()->id)->update(['dashboard_layout' => null]);

        return response()->json(['data' => $this->prefs($request)]);
    }

    private function prefs(Request $request): array
    {
        $saved = UserPreference::query()->where('user_id', $request->user()->id)->value('dashboard_layout');
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;

        return array_merge(['sections' => config('overview.sections'), 'hidden' => [], 'range' => 'this_month', 'company' => null, 'density' => 'compact', 'collapsed' => []], is_array($saved) ? $saved : []);
    }
}
