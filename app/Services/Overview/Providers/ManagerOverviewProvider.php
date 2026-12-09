<?php

namespace App\Services\Overview\Providers;

use App\Models\Company;
use App\Models\User;
use App\Services\Overview\OverviewFilters;
use App\Services\Overview\OverviewProvider;
use App\Services\UserAccess;
use App\Support\Access\AccessService;
use App\Support\PeoplePresenter;

/** Real manager facts from user records only. App activity is NOT attendance or productivity. */
class ManagerOverviewProvider implements OverviewProvider
{
    public function __construct(private AccessService $access) {}

    public function key(): string
    {
        return 'managers';
    }

    public function requiredModule(): ?string
    {
        return null;
    }

    public function definitions(): array
    {
        return [
            'account_status' => ['balance', 'Account status (active, suspended, archived). An enabled account is not proof of being online.'],
            'last_activity' => ['balance', 'Last time the account used the application. Not attendance, not productivity.'],
            'checkin' => ['balance', 'Needs the attendance module.'], 'collections' => ['period', 'Needs the income module.'], 'expenses' => ['period', 'Needs the expense module.'],
            'tasks' => ['backlog', 'Needs the tasks module.'], 'daily_report' => ['period', 'Needs daily closing.'], 'cash_discrepancy' => ['period', 'Needs daily closing.'],
        ];
    }

    public function availability(Company $company): string
    {
        return $this->access->hasAnywhere('workforce.manager.view') ? 'available' : 'restricted';
    }

    private function base(OverviewFilters $f)
    {
        $q = app(UserAccess::class)->scopeQuery(User::query(), 'identity.user.view')->where('users.status', '!=', 'archived')
            ->whereHas('roleAssignments', fn ($a) => $a->whereHas('role', fn ($r) => $r->whereIn('key', ['company_manager', 'branch_manager'])));
        if ($f->company) {
            $q->whereHas('roleAssignments', fn ($a) => $a->where('company_id', $f->company->id));
        }
        if ($f->branch) {
            $q->whereHas('roleAssignments', fn ($a) => $a->where('branch_id', $f->branch->id));
        }
        if ($f->manager) {
            $q->where('users.id', $f->manager->id);
        }

        return $q;
    }

    public function list(OverviewFilters $f, int $limit = 100): array
    {
        $users = $this->base($f)->orderBy('users.name')->limit($limit)->get();

        return $users->map(function (User $u) {
            $p = PeoplePresenter::user($u);

            return [
                'id' => $p['id'], 'name' => $p['name'], 'name_bn' => $p['name_bn'], 'status' => $p['status'], 'roles' => $p['roles'],
                'last_activity_at' => $p['last_activity_at'], 'to' => '/managers/'.$p['id'],
            ];
        })->all();
    }

    /** company_id => active manager count (one query). */
    public function countsByCompany(OverviewFilters $f): array
    {
        $ids = $this->base($f)->where('users.status', 'active')->pluck('users.id');

        return AccessService::runAsSystem(fn () => \App\Models\UserRoleAssignment::query()->whereIn('user_id', $ids)->whereNotNull('company_id')
            ->selectRaw('company_id, COUNT(DISTINCT user_id) as n')->groupBy('company_id')->pluck('n', 'company_id')->map(fn ($n) => (int) $n)->all());
    }

    /** branch_id => [names]. */
    public function namesByBranch(OverviewFilters $f): array
    {
        $users = $this->base($f)->where('users.status', 'active')->get(['users.id', 'users.name', 'users.name_bn']);
        $rows = AccessService::runAsSystem(fn () => \App\Models\UserRoleAssignment::query()->whereIn('user_id', $users->pluck('id'))->whereNotNull('branch_id')->get(['user_id', 'branch_id']));
        $out = [];
        foreach ($rows as $r) {
            $u = $users->firstWhere('id', $r->user_id);
            $out[$r->branch_id][] = ['name' => $u->name, 'name_bn' => $u->name_bn];
        }

        return $out;
    }
}
