<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SettingsResolver;
use App\Services\UserAccess;
use App\Support\Access\AccessService;
use App\Support\PeoplePresenter;
use App\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Managers are ordinary accounts that hold a manager role; this view adds the manager-specific facts. */
class ManagerController extends Controller
{
    use GuardsScope;

    public const ROLES = ['company_manager', 'branch_manager'];

    public function __construct(private UserAccess $guard, private AccessService $access, private SettingsResolver $settings, private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $p = $this->paging($request);
        $q = $this->guard->scopeQuery(User::query()->where('users.organization_id', $this->guard->actor()->organization_id), 'workforce.manager.view')
            ->where('users.status', '!=', 'archived')
            ->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->whereIn('key', self::ROLES)));
        if ($s = trim((string) $request->query('search', ''))) {
            $like = $this->like($s);
            $q->where(fn ($w) => $w->where('users.name', 'like', $like)->orWhere('users.username', 'like', $like));
        }
        if ($cid = $request->query('company')) {
            $id = AccessService::runAsSystem(fn () => Company::query()->where('uuid', $cid)->value('id')) ?: 0;
            $q->whereHas('roleAssignments', fn ($a) => $a->where('company_id', $id));
        }
        if ($bid = $request->query('branch')) {
            $id = AccessService::runAsSystem(fn () => Branch::query()->where('uuid', $bid)->value('id')) ?: 0;
            $q->whereHas('roleAssignments', fn ($a) => $a->where('branch_id', $id));
        }
        $page = $q->orderBy('users.name')->paginate($p['per'], ['users.*'], 'page', $p['page']);

        return response()->json(['data' => collect($page->items())->map(fn ($u) => PeoplePresenter::user($u))->all(), 'meta' => Presenter::meta($page)]);
    }

    private function manager(string $id): User
    {
        $u = AccessService::runAsSystem(fn () => User::query()->where('uuid', $id)->where('organization_id', $this->guard->actor()->organization_id)->first());
        if (! $u || ! $this->guard->covers($u, 'workforce.manager.view')) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }

        return $u;
    }

    /** The manager's primary company/branch for limit resolution. */
    private function context(User $u): array
    {
        $a = AccessService::runAsSystem(fn () => \App\Models\UserRoleAssignment::query()->where('user_id', $u->id)->whereNotNull('company_id')->orderByRaw("scope_type = 'branch' desc")->first());
        $company = $a ? AccessService::runAsSystem(fn () => Company::query()->find($a->company_id)) : null;
        $branch = $a?->branch_id ? AccessService::runAsSystem(fn () => Branch::query()->find($a->branch_id)) : null;

        return [$company, $branch];
    }

    public function show(string $id): JsonResponse
    {
        $u = $this->manager($id);
        [$company, $branch] = $this->context($u);
        $emp = AccessService::runAsSystem(fn () => Employee::query()->with(['department', 'designation', 'company'])->where('user_id', $u->id)->first());
        $limit = $company && $this->access->can('organization.company_settings.view', $company->id) ? $this->settings->managerLimit($u, $company, $branch) : null;

        return response()->json(['data' => PeoplePresenter::user($u, true) + [
            'employment' => $emp && $this->access->can('workforce.employment.view', $emp->company_id) ? PeoplePresenter::employee($emp) : null,
            'expense_limit' => $limit,
        ]]);
    }

    public function setLimit(Request $request, string $id): JsonResponse
    {
        $u = $this->manager($id);
        $this->guard->assertNotSelf($u, 'change your own spending limit');
        [$company, $branch] = $this->context($u);
        if (! $company) {
            $this->invalid('no_company', 'This manager has no company yet.');
        }
        if (! $this->access->can('workforce.manager.manage', $company->id) || ! $this->access->can('organization.company_settings.manage', $company->id)) {
            $this->deny();
        }
        $d = $request->validate(['amount_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'], 'allow_above' => ['sometimes', 'boolean']]);
        $allowAbove = (bool) ($d['allow_above'] ?? false);
        $inherited = $this->settings->threshold($company, $branch)['amount_minor'];
        if (isset($d['amount_minor']) && $d['amount_minor'] > $inherited) {
            // Raising a manager above the company/branch limit needs group-level authority and the explicit flag.
            if (! $allowAbove) {
                $this->invalid('above_limit', 'This is higher than the company or branch limit. Confirm "allow above limit" to proceed.');
            }
            if (! $this->access->can('organization.company_settings.manage')) {
                $this->deny('Only a group-level administrator can set a manager limit above the company or branch limit.');
            }
        }
        [$old, $new] = $this->settings->setManagerLimit($u, $d['amount_minor'] ?? null, $allowAbove, $this->guard->actor()->id);
        $this->audit->record('manager.expense_limit_changed', ['company_id' => $company->id, 'subject_type' => 'user', 'subject_id' => $u->uuid, 'old' => $old, 'new' => $new]);

        return response()->json(['data' => $this->settings->managerLimit($u, $company, $branch)]);
    }
}
