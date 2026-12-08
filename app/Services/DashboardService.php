<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Module;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\UserAccess;
use App\Support\Access\AccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Every figure comes from the database, scoped to what the user may see. */
class DashboardService
{
    public function __construct(private AccessService $access) {}

    public function summary(?Company $company, ?Branch $branch): array
    {
        $companies = Company::query()->where('status', '!=', 'archived')->when($company, fn ($q) => $q->whereKey($company->id));
        $branches = Branch::query()->where('status', '!=', 'archived')->when($company, fn ($q) => $q->where('company_id', $company->id))
            ->when($branch, fn ($q) => $q->whereKey($branch->id));

        $counts = [
            'companies' => (clone $companies)->count(),
            'branches' => (clone $branches)->count(),
            'users' => $this->access->hasAnywhere('identity.user.view') ? $this->userCount($company) : null,
        ];

        $directory = Company::query()->where('status', '!=', 'archived')->with('businessType')
            ->when($company, fn ($q) => $q->whereKey($company->id))
            ->withCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')])->orderBy('name')->get()
            ->map(fn (Company $c) => [
                'id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn,
                'business_type' => $c->businessType?->only(['code', 'name', 'name_bn']),
                'status' => $c->status, 'branches_count' => $c->branches_count,
            ])->all();

        return [
            'counts' => $counts,
            'people' => $this->access->hasAnywhere('identity.user.view') ? $this->people($company) : null,
            'directory' => $directory,
            'recent_activity' => $this->recentActivity($company),
            'setup' => $this->access->hasAnywhere('system.settings.view') ? $this->setupStatus() : null,
            'unavailable_modules' => Module::query()->where('status', 'planned')->whereIn('key', config('lsit.headline_modules'))->orderBy('phase')
                ->get(['key', 'phase'])->map(fn ($m) => ['key' => $m->key, 'phase' => $m->phase])->all(),
        ];
    }

    private function userCount(?Company $company): int
    {
        $ids = $company ? [$company->id] : $this->access->companyIds('identity.user.view');
        $query = User::query()->where('status', 'active');
        if ($ids !== null) {
            $query->where(function (Builder $q) use ($ids) {
                $ids = $ids ?: [0];
                $q->whereIn('home_company_id', $ids)
                    ->orWhereIn('id', DB::table('user_company_assignments')->whereIn('company_id', $ids)->select('user_id'))
                    ->orWhereIn('id', DB::table('user_branch_assignments')->whereIn('company_id', $ids)->select('user_id'));
            });
        }

        return $query->count();
    }

    private function recentActivity(?Company $company): ?array
    {
        if (! $this->access->hasAnywhere('system.audit.view')) {
            return null;
        }
        $ids = $this->access->companyIds('system.audit.view');
        $logs = AuditLog::query()
            ->when($company, fn ($q) => $q->where('company_id', $company->id))
            ->when($ids !== null, fn ($q) => $q->whereIn('company_id', $ids ?: [0]))
            ->orderByDesc('id')->limit(8)->get();
        $actors = User::query()->whereIn('id', $logs->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return $logs->map(fn (AuditLog $l) => [
            'id' => $l->id,
            'action' => $l->action,
            'actor' => $l->actor_user_id ? ($actors[$l->actor_user_id] ?? null) : null,
            'occurred_at' => $l->occurred_at->utc()->toIso8601String(),
        ])->all();
    }

    /** Real checks against the live database; nothing here is assumed. */
    private function setupStatus(): array
    {
        $checks = [];
        $add = function (string $key, string $state, ?string $detail = null) use (&$checks) {
            $checks[] = ['key' => $key, 'state' => $state, 'detail' => $detail];
        };

        $add('organization', Organization::query()->exists() ? 'ok' : 'attention');
        $expected = count(config('lsit.companies'));
        $actual = AccessService::runAsSystem(fn () => Company::query()->count());
        $add('companies_seeded', $actual >= $expected ? 'ok' : 'attention', $actual.'/'.$expected);
        $add('roles_seeded', Role::query()->count() >= count(config('lsit.roles')) ? 'ok' : 'attention', (string) Role::query()->count());
        $add('permissions_seeded', Permission::query()->count() >= count(config('lsit.permissions')) ? 'ok' : 'attention', (string) Permission::query()->count());
        $add('administrator', DB::table('user_role_assignments')->where('scope_type', 'group')->exists() ? 'ok' : 'attention');
        $add('mail', config('lsit.mail_configured') ? 'ok' : 'not_configured');
        $add('two_factor', 'not_configured', 'planned');
        $add('backups', 'not_configured', 'planned');
        $add('debug_off', config('app.debug') ? 'attention' : 'ok');
        $add('https', request()->isSecure() ? 'ok' : 'attention');

        return $checks;
    }

    /** Real people cards and the manager overview table, limited to what the viewer may see. */
    private function people(?Company $company): array
    {
        $guard = app(UserAccess::class);
        $base = function () use ($guard, $company) {
            $q = $guard->scopeQuery(User::query(), 'identity.user.view');
            if ($company) {
                $q->where(fn ($w) => $w->where('users.home_company_id', $company->id)
                    ->orWhereIn('users.id', \App\Models\UserRoleAssignment::query()->select('user_id')->where('company_id', $company->id)));
            }

            return $q;
        };
        $managerRole = fn ($a) => $a->whereHas('role', fn ($r) => $r->whereIn('key', ['company_manager', 'branch_manager']));
        $cards = [
            'total' => $base()->where('users.status', '!=', 'archived')->count(),
            'managers' => $base()->where('users.status', 'active')->whereHas('roleAssignments', $managerRole)->count(),
            'employees' => $base()->where('users.status', 'active')->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->where('key', 'employee')))->count(),
            'active' => $base()->where('users.status', 'active')->count(),
            'suspended' => $base()->where('users.status', 'suspended')->count(),
            'recently_active' => $base()->where('users.last_activity_at', '>=', now()->subMinutes(15))->count(),
        ];
        $managers = $this->access->hasAnywhere('workforce.manager.view')
            ? $base()->where('users.status', '!=', 'archived')->whereHas('roleAssignments', $managerRole)->orderBy('users.name')->limit(8)->get()
                ->map(fn ($u) => \App\Support\PeoplePresenter::user($u))->all()
            : null;

        return ['cards' => $cards, 'managers' => $managers];
    }
}
