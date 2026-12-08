<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\AssignmentHistory;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LoginEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Models\UserRoleAssignment;
use App\Services\AuditLogger;
use App\Services\SecurityEvents;
use App\Services\SessionService;
use App\Services\UserAccess;
use App\Services\UserService;
use App\Support\Access\AccessService;
use App\Support\PeoplePresenter;
use App\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    use GuardsScope;

    public function __construct(private UserAccess $guard, private UserService $users, private SessionService $sessions, private AccessService $access, private AuditLogger $audit) {}

    private function find(string $id): User
    {
        $u = AccessService::runAsSystem(fn () => User::query()->where('uuid', $id)->where('organization_id', $this->guard->actor()->organization_id)->first());
        if (! $u || ! $this->guard->covers($u, 'identity.user.view')) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }

        return $u;
    }

    public function index(Request $request): JsonResponse
    {
        $p = $this->paging($request);
        $actor = $this->guard->actor();
        $q = $this->guard->scopeQuery(User::query()->where('users.organization_id', $actor->organization_id), 'identity.user.view');

        if ($s = trim((string) $request->query('search', ''))) {
            $like = $this->like($s);
            $q->where(fn ($w) => $w->where('users.name', 'like', $like)->orWhere('users.username', 'like', $like)->orWhere('users.phone', 'like', $like)->orWhere('users.email', 'like', $like));
        }
        if (in_array($status = $request->query('status'), ['active', 'suspended', 'archived'], true)) {
            $q->where('users.status', $status);
        } elseif (! $request->boolean('include_archived')) {
            $q->where('users.status', '!=', 'archived');
        }
        if ($role = $request->query('role')) {
            $q->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', $role)));
        }
        if ($cid = $request->query('company')) {
            $cid = AccessService::runAsSystem(fn () => Company::query()->where('uuid', $cid)->value('id'));
            $q->where(fn ($w) => $w->where('users.home_company_id', $cid ?: 0)->orWhereHas('roleAssignments', fn ($a) => $a->where('company_id', $cid ?: 0)));
        }
        if ($bid = $request->query('branch')) {
            $bid = AccessService::runAsSystem(fn () => Branch::query()->where('uuid', $bid)->value('id'));
            $q->whereHas('roleAssignments', fn ($a) => $a->where('branch_id', $bid ?: 0));
        }
        $sort = in_array($request->query('sort'), ['name', 'created_at', 'last_login_at', 'status'], true) ? $request->query('sort') : 'name';
        $q->orderBy('users.'.$sort, $request->query('dir') === 'desc' ? 'desc' : 'asc')->orderBy('users.id');

        $page = $q->paginate($p['per'], ['users.*'], 'page', $p['page']);

        return response()->json(['data' => collect($page->items())->map(fn ($u) => PeoplePresenter::user($u))->all(), 'meta' => Presenter::meta($page)]);
    }

    /** Real counts for the summary cards, limited to what the actor may see. */
    public function summary(): JsonResponse
    {
        $actor = $this->guard->actor();
        $base = fn () => $this->guard->scopeQuery(User::query()->where('users.organization_id', $actor->organization_id), 'identity.user.view');
        $managerRoles = ['company_manager', 'branch_manager'];
        $recent = now()->subMinutes(15);

        return response()->json(['data' => [
            'total' => $base()->where('users.status', '!=', 'archived')->count(),
            'active' => $base()->where('users.status', 'active')->count(),
            'suspended' => $base()->where('users.status', 'suspended')->count(),
            'archived' => $base()->where('users.status', 'archived')->count(),
            'managers' => $base()->where('users.status', 'active')->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->whereIn('key', $managerRoles)))->count(),
            'employees' => $base()->where('users.status', 'active')->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', 'employee')))->count(),
            'recently_active' => $base()->where('users.last_activity_at', '>=', $recent)->count(),
        ]]);
    }

    public function show(string $id): JsonResponse
    {
        $u = $this->find($id);

        return response()->json(['data' => PeoplePresenter::user($u, true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email:rfc', 'max:190'], 'username' => ['nullable', 'regex:/^[A-Za-z0-9._-]{3,30}$/'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{6,30}$/'], 'address' => ['nullable', 'string', 'max:500'],
            'role_id' => ['required', 'integer'], 'scope' => ['required', 'in:group,company,branch'],
            'company_id' => ['nullable', 'string', 'size:26'], 'branch_id' => ['nullable', 'string', 'size:26'],
            'employee' => ['nullable', 'array'], 'employee.employment_type' => ['nullable', 'in:full_time,part_time,contractual,daily_basis,intern,other'],
            'employee.department_id' => ['nullable', 'string', 'size:26'], 'employee.designation_id' => ['nullable', 'string', 'size:26'],
            'employee.joining_date' => ['nullable', 'date'], 'employee.branch_ids' => ['nullable', 'array'],
        ]);
        $d['phone'] = UserService::normalizePhone($d['phone'] ?? null);
        if (! empty($d['username']) && AccessService::runAsSystem(fn () => User::withTrashed()->where('username', $d['username'])->exists())) {
            $this->invalid('duplicate_username', 'This username is already taken.');
        }
        if ($d['phone'] && AccessService::runAsSystem(fn () => User::query()->where('phone', $d['phone'])->exists())) {
            $this->invalid('duplicate_phone', 'This phone number is already used by another account.');
        }
        $company = ! empty($d['company_id']) ? AccessService::runAsSystem(fn () => Company::query()->where('uuid', $d['company_id'])->first()) : null;
        $branch = ! empty($d['branch_id']) ? AccessService::runAsSystem(fn () => Branch::query()->where('uuid', $d['branch_id'])->first()) : null;
        if (($d['scope'] === 'company' && ! $company) || ($d['scope'] === 'branch' && ! $branch)) {
            $this->invalid('scope_target_missing', 'Choose the company or branch for this access level.');
        }
        $d['company_id'] = $company?->id;
        $d['branch_id'] = $branch?->id;
        if (isset($d['employee'])) {
            foreach (['department_id' => \App\Models\Department::class, 'designation_id' => \App\Models\Designation::class] as $k => $m) {
                if (! empty($d['employee'][$k])) {
                    $d['employee'][$k] = AccessService::runAsSystem(fn () => $m::query()->where('uuid', $d['employee'][$k])->value('id'));
                }
            }
            $d['employee']['branch_ids'] = AccessService::runAsSystem(fn () => Branch::query()->whereIn('uuid', $d['employee']['branch_ids'] ?? [])->pluck('id')->all());
        }

        // Duplicate-submit guard: the same request key is accepted once.
        if ($key = $request->header('Idempotency-Key')) {
            if (! cache()->add('user-create:'.$this->guard->actor()->id.':'.hash('sha256', $key), 1, 120)) {
                $this->invalid('duplicate_request', 'This request was already submitted.', 409);
            }
        }
        $result = $this->users->create($d);

        return response()->json(['data' => PeoplePresenter::user($result['user'], true), 'initial_password' => $result['password'],
            'notice' => 'Shown once. The person must change it at first sign-in. Email delivery is not configured, so hand it over securely.'], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $d = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'], 'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{6,30}$/'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);
        if (! empty($d['phone'])) {
            $p = UserService::normalizePhone($d['phone']);
            if (AccessService::runAsSystem(fn () => User::query()->where('phone', $p)->where('id', '!=', $u->id)->exists())) {
                $this->invalid('duplicate_phone', 'This phone number is already used by another account.');
            }
        }

        return response()->json(['data' => PeoplePresenter::user($this->users->update($u, $d), true)]);
    }

    public function status(Request $request, string $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['suspend', 'activate', 'archive', 'restore'], true), 404);
        $d = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $u = $this->users->changeStatus($this->find($id), $action, $d['reason'] ?? null);

        return response()->json(['data' => PeoplePresenter::user($u, true)]);
    }

    public function destroy(string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.user.delete');
        $this->guard->assertNotSelf($u, 'delete your own account');
        foreach (AccessService::runAsSystem(fn () => $u->roleAssignments()->with('role')->get()) as $assignment) {
            $this->guard->assertCanTouchRole($assignment->role);   // protected roles: CEO only
        }
        $this->guard->assertNotLastAdministrator($u);
        app(\App\Services\SafeDelete::class)->user($u);

        return response()->json(['deleted' => true]);
    }

    public function resetPassword(string $id): JsonResponse
    {
        $u = $this->find($id);
        $password = $this->users->resetPassword($u);

        return response()->json(['initial_password' => $password,
            'notice' => 'Shown once. All sessions were signed out and the person must choose a new password at next sign-in.']);
    }

    public function grantRole(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.assignment.manage');
        $d = $request->validate(['role_id' => ['required', 'integer'], 'scope' => ['required', 'in:group,company,branch'], 'company_id' => ['nullable', 'string', 'size:26'], 'branch_id' => ['nullable', 'string', 'size:26']]);
        $role = AccessService::runAsSystem(fn () => Role::query()->where('organization_id', $u->organization_id)->find($d['role_id']));
        $company = ! empty($d['company_id']) ? AccessService::runAsSystem(fn () => Company::query()->where('uuid', $d['company_id'])->first()) : null;
        $branch = ! empty($d['branch_id']) ? AccessService::runAsSystem(fn () => Branch::query()->where('uuid', $d['branch_id'])->first()) : null;
        if (! $role || ($d['scope'] === 'company' && ! $company) || ($d['scope'] === 'branch' && ! $branch)) {
            $this->invalid('invalid_target', 'Choose a valid role and company or branch.');
        }
        $this->users->grantRole($u, $role, $d['scope'], $company, $branch);

        return response()->json(['data' => PeoplePresenter::user($u->refresh(), true)], 201);
    }

    public function revokeRole(string $id, string $assignment): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.assignment.manage');
        $a = AccessService::runAsSystem(fn () => UserRoleAssignment::query()->where('user_id', $u->id)->find($assignment));
        if (! $a) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }
        $this->users->revokeRole($u, $a);

        return response()->json(['data' => PeoplePresenter::user($u->refresh(), true)]);
    }

    // ---- permission overrides -------------------------------------------------------------------------------
    public function overrides(string $id): JsonResponse
    {
        $u = $this->find($id);
        $rows = AccessService::runAsSystem(fn () => UserPermissionOverride::query()->with('permission')->where('user_id', $u->id)->get());

        return response()->json(['data' => $rows->map(fn ($o) => [
            'id' => (string) $o->id, 'permission' => $o->permission->key, 'effect' => $o->effect, 'scope' => $o->scope_type,
            'company_id' => $o->company_id ? AccessService::runAsSystem(fn () => Company::query()->whereKey($o->company_id)->value('uuid')) : null,
            'branch_id' => $o->branch_id ? AccessService::runAsSystem(fn () => Branch::query()->whereKey($o->branch_id)->value('uuid')) : null,
        ])->values()->all()]);
    }

    public function setOverride(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'access.permission.manage');
        $this->guard->assertNotSelf($u);
        $d = $request->validate(['permission' => ['required', 'string'], 'effect' => ['required', 'in:allow,deny'], 'scope' => ['required', 'in:group,company,branch'],
            'company_id' => ['nullable', 'string', 'size:26'], 'branch_id' => ['nullable', 'string', 'size:26']]);
        $perm = AccessService::runAsSystem(fn () => Permission::query()->where('key', $d['permission'])->first());
        if (! $perm) {
            $this->invalid('unknown_permission', 'Unknown permission.');
        }
        if ($perm->status !== 'implemented') {
            $this->invalid('planned_permission', 'This permission belongs to a module that is not built yet and cannot be granted.');
        }
        $company = ! empty($d['company_id']) ? AccessService::runAsSystem(fn () => Company::query()->where('uuid', $d['company_id'])->first()) : null;
        $branch = ! empty($d['branch_id']) ? AccessService::runAsSystem(fn () => Branch::query()->where('uuid', $d['branch_id'])->first()) : null;
        if ($branch) {
            $company = AccessService::runAsSystem(fn () => Company::query()->find($branch->company_id));
        }
        if (($d['scope'] === 'company' && ! $company) || ($d['scope'] === 'branch' && ! $branch)) {
            $this->invalid('scope_target_missing', 'Choose the company or branch for this scope.');
        }
        // Anti-escalation: an administrator can only allow what they themselves hold at that scope.
        if ($d['effect'] === 'allow' && ! $this->access->can($d['permission'], $company?->id, $branch?->id)) {
            $this->invalid('privilege_escalation', 'You cannot grant a permission you do not hold yourself.', 403);
        }
        if (! $this->access->can('access.permission.manage', $company?->id, $branch?->id)) {
            $this->deny();
        }
        $key = $d['scope'] === 'group' ? 'g' : ($d['scope'] === 'company' ? 'c:'.$company->id : 'b:'.$branch->id);
        DB::transaction(function () use ($u, $perm, $d, $company, $branch, $key) {
            UserPermissionOverride::query()->updateOrCreate(['user_id' => $u->id, 'permission_id' => $perm->id, 'scope_key' => $key],
                ['effect' => $d['effect'], 'scope_type' => $d['scope'], 'company_id' => $d['scope'] === 'group' ? null : $company?->id, 'branch_id' => $d['scope'] === 'branch' ? $branch?->id : null, 'granted_by' => $this->guard->actor()->id]);
            $this->users->history($u, 'override_'.$d['effect'], null, $d['scope'], $company?->id, $branch?->id, ['permission' => $d['permission']]);
            $this->audit->record('user.permission_override', ['company_id' => $company?->id, 'branch_id' => $branch?->id, 'subject_type' => 'user', 'subject_id' => $u->uuid, 'new' => ['permission' => $d['permission'], 'effect' => $d['effect'], 'scope' => $d['scope']]]);
            $this->sessions->revokeAll($u);
            $this->access->forget();
        });

        return $this->overrides($id);
    }

    public function removeOverride(string $id, string $override): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'access.permission.manage');
        $this->guard->assertNotSelf($u);
        $o = AccessService::runAsSystem(fn () => UserPermissionOverride::query()->with('permission')->where('user_id', $u->id)->find($override));
        if (! $o) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }
        if (! $this->access->can('access.permission.manage', $o->company_id, $o->branch_id)) {
            $this->deny();
        }
        DB::transaction(function () use ($u, $o) {
            $o->delete();
            $this->users->history($u, 'override_removed', null, $o->scope_type, $o->company_id, $o->branch_id, ['permission' => $o->permission->key]);
            $this->audit->record('user.permission_override_removed', ['subject_type' => 'user', 'subject_id' => $u->uuid, 'old' => ['permission' => $o->permission->key, 'effect' => $o->effect]]);
            $this->sessions->revokeAll($u);
            $this->access->forget();
        });

        return $this->overrides($id);
    }

    // ---- security views -------------------------------------------------------------------------------------
    public function loginHistory(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.session.view');
        $p = $this->paging($request, 20);
        $page = LoginEvent::query()->where('user_id', $u->id)->orderByDesc('occurred_at')->orderByDesc('id')->paginate($p['per'], ['*'], 'page', $p['page']);

        return response()->json(['data' => collect($page->items())->map(fn ($e) => [
            'event' => $e->event, 'ip_address' => $e->ip_address, 'user_agent' => $e->user_agent,
            'session_ref' => $e->session_ref, 'at' => $e->occurred_at?->utc()->toIso8601String(),
        ])->all(), 'meta' => Presenter::meta($page)]);
    }

    public function sessionsFor(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.session.view');

        return response()->json(['data' => $this->sessions->listFor($u), 'supported' => $this->sessions->supported()]);
    }

    public function revokeSession(string $id, string $ref): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.session.revoke');
        $n = $this->sessions->revoke($u, $ref);
        if ($n) {
            app(SecurityEvents::class)->record('session_revoked', $u, null, ['by' => $this->guard->actor()->uuid]);
            $this->audit->record('user.session_revoked', ['subject_type' => 'user', 'subject_id' => $u->uuid]);
        }

        return response()->json(['revoked' => $n]);
    }

    public function revokeAllSessions(string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.session.revoke');
        $n = $this->sessions->revokeAll($u);
        app(SecurityEvents::class)->record('session_revoked', $u, null, ['by' => $this->guard->actor()->uuid, 'all' => true]);
        $this->audit->record('user.sessions_revoked', ['subject_type' => 'user', 'subject_id' => $u->uuid, 'new' => ['count' => $n]]);

        return response()->json(['revoked' => $n]);
    }

    public function activity(Request $request, string $id): JsonResponse
    {
        $u = $this->find($id);
        $this->guard->authorizeTarget($u, 'identity.session.view');
        $p = $this->paging($request, 20);
        $page = AuditLog::query()->where('subject_type', 'user')->where('subject_id', $u->uuid)->orderByDesc('id')->paginate($p['per'], ['*'], 'page', $p['page']);
        $hist = AssignmentHistory::query()->where('user_id', $u->id)->orderByDesc('occurred_at')->limit(50)->get();

        return response()->json([
            'data' => collect($page->items())->map(fn ($l) => ['action' => $l->action, 'at' => $l->occurred_at, 'old' => $l->old_values, 'new' => $l->new_values])->all(),
            'assignment_history' => $hist->map(fn ($h) => ['action' => $h->action, 'role' => $h->role_key, 'scope' => $h->scope_type, 'meta' => $h->meta, 'at' => $h->occurred_at?->utc()->toIso8601String()])->all(),
            'meta' => Presenter::meta($page),
        ]);
    }
}
