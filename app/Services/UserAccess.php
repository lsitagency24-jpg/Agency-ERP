<?php

namespace App\Services;

use App\Exceptions\RuleViolation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Support\Access\AccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Who may see or change which user, and the anti-escalation ("delegation") rules.
 * Everything here runs on the server; the frontend can never widen it.
 */
class UserAccess
{
    public const SCOPE_RANK = ['branch' => 1, 'company' => 2, 'group' => 3];

    public function __construct(private AccessService $access) {}

    public function actor(): User
    {
        $u = Auth::user();
        if (! $u instanceof User) {
            throw new RuleViolation('unauthenticated', 'Please sign in.', 401);
        }

        return $u;
    }

    /** Active holder of the CEO role at group scope (the only one who may touch protected roles). */
    public function isCeo(User $user): bool
    {
        return AccessService::runAsSystem(fn () => UserRoleAssignment::query()->where('user_id', $user->id)->where('scope_type', 'group')
            ->whereHas('role', fn ($q) => $q->where('key', 'ceo')->where('status', 'active'))->exists());
    }

    /** @return array{group:bool, companies:list<int>, branches:list<int>} everything the target user touches */
    public function footprint(User $target): array
    {
        $rows = AccessService::runAsSystem(fn () => UserRoleAssignment::query()->where('user_id', $target->id)->get(['scope_type', 'company_id', 'branch_id']));
        $companies = $rows->pluck('company_id')->filter()->all();
        if ($target->home_company_id) {
            $companies[] = $target->home_company_id;
        }

        return [
            'group' => $rows->contains('scope_type', 'group'),
            'companies' => array_values(array_unique($companies)),
            'branches' => $rows->pluck('branch_id')->filter()->unique()->values()->all(),
        ];
    }

    /** Users the actor may see for a permission (group-wide actors see everyone). */
    public function scopeQuery(Builder $query, string $permission): Builder
    {
        $companies = $this->access->companyIds($permission);
        if ($companies === null) {
            return $query;
        }
        $branches = $this->access->branchIds($permission) ?? [];

        return $query->where(function (Builder $q) use ($companies, $branches) {
            $q->whereIn('users.home_company_id', $companies ?: [0])
                ->orWhereIn('users.id', UserRoleAssignment::query()->select('user_id')->where(function (Builder $a) use ($companies, $branches) {
                    $a->whereIn('company_id', $companies ?: [0])->orWhereIn('branch_id', $branches ?: [0]);
                }));
        });
    }

    /** Can the actor use $permission on this target? Every company/branch the target touches must be covered. */
    public function covers(User $target, string $permission): bool
    {
        $fp = $this->footprint($target);
        if ($fp['group']) {
            return $this->access->can($permission); // group-level accounts: group-level actors only
        }
        $companies = $fp['companies'];
        if (! $companies) {
            return $this->access->can($permission);
        }
        foreach ($companies as $companyId) {
            if (! $this->access->can($permission, $companyId)) {
                return false;
            }
        }

        return true;
    }

    /** 404 for a user outside the actor's view, 403 for a missing permission on a visible user. */
    public function authorizeTarget(User $target, string $permission): void
    {
        if (! $this->covers($target, 'identity.user.view')) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }
        if (! $this->covers($target, $permission)) {
            throw new RuleViolation('forbidden', 'You do not have permission to do this.', 403);
        }
    }

    public function assertNotSelf(User $target, string $what = 'change your own access'): void
    {
        if ($target->id === $this->actor()->id) {
            throw new RuleViolation('self_change_forbidden', "You cannot $what. Ask another administrator.", 403);
        }
    }

    /** Protected roles (CEO, Super Admin) can only be granted or revoked by the CEO. */
    public function assertCanTouchRole(Role $role): void
    {
        if ($role->is_protected && ! $this->isCeo($this->actor())) {
            throw new RuleViolation('protected_role', 'Only the CEO can grant or remove this role.', 403);
        }
    }

    /**
     * May the actor give $role at this scope? They must hold identity.assignment.manage there, the role must
     * allow that scope, and they must themselves hold every permission in the role at that scope.
     */
    public function assertCanGrantRole(Role $role, string $scope, ?int $companyId, ?int $branchId): void
    {
        if ($role->status !== 'active') {
            throw new RuleViolation('role_archived', 'This role is archived.');
        }
        $this->assertCanTouchRole($role);
        if (! $this->access->can('identity.assignment.manage', $companyId, $branchId)) {
            throw new RuleViolation('forbidden', 'You cannot assign access in this company or branch.', 403);
        }
        if ((self::SCOPE_RANK[$scope] ?? 0) > (self::SCOPE_RANK[$role->scope_limit] ?? 3)) {
            throw new RuleViolation('scope_not_allowed', 'This role cannot be given at that scope.');
        }
        $keys = $role->permissions()->where('permissions.status', 'implemented')->pluck('permissions.key');
        foreach ($keys as $key) {
            if (str_starts_with($key, 'dashboard.')) {
                continue;   // landing-page views carry no data access of their own
            }
            if (! $this->access->can($key, $companyId, $branchId)) {
                throw new RuleViolation('privilege_escalation', 'You cannot grant a role containing permissions you do not hold yourself.', 403);
            }
        }
    }

    /** At least one active CEO must always remain. */
    public function assertNotLastAdministrator(User $target): void
    {
        $isCeo = AccessService::runAsSystem(fn () => UserRoleAssignment::query()->where('user_id', $target->id)->where('scope_type', 'group')
            ->whereHas('role', fn ($q) => $q->where('key', 'ceo'))->exists());
        if (! $isCeo) {
            return;
        }
        $others = AccessService::runAsSystem(fn () => User::query()->where('id', '!=', $target->id)->where('status', 'active')->where('is_active', true)
            ->whereHas('roleAssignments', fn ($q) => $q->where('scope_type', 'group')->whereHas('role', fn ($r) => $r->where('key', 'ceo')->where('status', 'active')))->count());
        if ($others === 0) {
            throw new RuleViolation('last_administrator', 'This is the last active CEO account. Another CEO must exist first.', 422);
        }
    }
}
