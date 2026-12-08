<?php

namespace App\Support\Access;

use App\Models\Branch;
use App\Models\Company;
use App\Models\UserPermissionOverride;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Support\Facades\Auth;

/**
 * Server-side permission and scope resolver.
 *
 * Permissions come from roles; roles are granted at a scope (group, company or
 * branch). Every tenant query is filtered through this class, so the frontend
 * can never widen what a user sees. With no authenticated user the answer is
 * always "nothing" (fail closed), unless code explicitly runs as the system
 * (console setup commands only).
 */
class AccessService
{
    public const GROUP = 'group';
    public const COMPANY = 'company';
    public const BRANCH = 'branch';

    private static bool $system = false;

    /** @var array<int, array<int, array{scope:string, company:?int, branch:?int, perms:array<string,bool>}>> */
    private array $cache = [];

    /** @var array<int, array<int, array{perm:string, scope:string, company:?int, branch:?int}>> explicit denies */
    private array $denies = [];

    public static function runAsSystem(callable $callback): mixed
    {
        $previous = self::$system;
        self::$system = true;
        try {
            return $callback();
        } finally {
            self::$system = $previous;
        }
    }

    public static function isSystem(): bool
    {
        return self::$system;
    }

    public function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User && $user->is_active && ($user->status ?? 'active') === 'active' ? $user : null;
    }

    public function forget(): void
    {
        $this->cache = [];
        $this->denies = [];
    }

    /** @return array<int, array{scope:string, company:?int, branch:?int, perms:array<string,bool>}> */
    private function grants(User $user): array
    {
        if (! isset($this->cache[$user->id])) {
            $rows = UserRoleAssignment::query()
                ->where('user_id', $user->id)
                ->with('role.permissions:id,key')
                ->get();

            $grants = $rows
                // An archived role grants nothing; its assignments stay for history.
                ->filter(fn (UserRoleAssignment $a) => ($a->role->status ?? 'active') === 'active')
                ->map(fn (UserRoleAssignment $a) => [
                    'scope' => $a->scope_type,
                    'company' => $a->company_id,
                    'branch' => $a->branch_id,
                    'perms' => $a->role->permissions->pluck('key')->flip()->map(fn () => true)->all(),
                ])->values()->all();

            // Per-user overrides: "allow" behaves like one more grant, "deny" always wins (see denied()).
            $denies = [];
            foreach (UserPermissionOverride::query()->where('user_id', $user->id)->with('permission:id,key,status')->get() as $o) {
                if (! $o->permission || $o->permission->status !== 'implemented') {
                    continue;
                }
                if ($o->effect === 'allow') {
                    $grants[] = ['scope' => $o->scope_type, 'company' => $o->company_id, 'branch' => $o->branch_id, 'perms' => [$o->permission->key => true]];
                } else {
                    $denies[] = ['perm' => $o->permission->key, 'scope' => $o->scope_type, 'company' => $o->company_id, 'branch' => $o->branch_id];
                }
            }
            $this->cache[$user->id] = $grants;
            $this->denies[$user->id] = $denies;
        }

        return $this->cache[$user->id];
    }


    /** Explicit denies for this permission (deny always wins over any grant). */
    private function deniesFor(User $user, string $permission): array
    {
        $this->grants($user);

        return array_values(array_filter($this->denies[$user->id] ?? [], fn ($d) => $d['perm'] === $permission));
    }

    private function denied(User $user, string $permission, ?int $companyId, ?int $branchId): bool
    {
        foreach ($this->deniesFor($user, $permission) as $d) {
            if ($d['scope'] === self::GROUP
                || ($d['scope'] === self::COMPANY && $companyId !== null && $d['company'] === $companyId)
                || ($d['scope'] === self::BRANCH && $branchId !== null && $d['branch'] === $branchId)) {
                return true;
            }
        }

        return false;
    }

    /** True when the user is denied the permission everywhere (group-wide deny). */
    private function deniedEverywhere(User $user, string $permission): bool
    {
        foreach ($this->deniesFor($user, $permission) as $d) {
            if ($d['scope'] === self::GROUP) {
                return true;
            }
        }

        return false;
    }

    /** True if the user holds the permission at any scope. */
    public function hasAnywhere(string $permission): bool
    {
        if (self::$system) {
            return true;
        }
        $user = $this->user();
        if (! $user) {
            return false;
        }
        if ($this->deniedEverywhere($user, $permission)) {
            return false;
        }
        foreach ($this->grants($user) as $grant) {
            if (isset($grant['perms'][$permission])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Company ids the user may see for this permission.
     * null  = every company (group-wide grant, or system mode).
     * []    = none.
     *
     * @return array<int>|null
     */
    public function companyIds(string $permission): ?array
    {
        if (self::$system) {
            return null;
        }
        $user = $this->user();
        if (! $user) {
            return [];
        }
        if ($this->deniedEverywhere($user, $permission)) {
            return [];
        }
        $ids = [];
        $all = false;
        foreach ($this->grants($user) as $grant) {
            if (! isset($grant['perms'][$permission])) {
                continue;
            }
            if ($grant['scope'] === self::GROUP) {
                $all = true;

                continue;
            }
            if ($grant['company'] !== null) {
                $ids[$grant['company']] = $grant['company'];
            }
        }
        $denyCompanies = collect($this->deniesFor($user, $permission))->where('scope', self::COMPANY)->pluck('company')->all();
        if ($all) {
            if (! $denyCompanies) {
                return null;
            }

            return Company::withoutGlobalScopes()->whereNotIn('id', $denyCompanies)->pluck('id')->all();
        }

        return array_values(array_diff($ids, $denyCompanies));
    }

    /**
     * Branch ids the user may see for this permission.
     * Company-scoped grants cover every branch of that company; branch-scoped
     * grants cover only that branch.
     *
     * @return array<int>|null null = every branch
     */
    public function branchIds(string $permission): ?array
    {
        if (self::$system) {
            return null;
        }
        $user = $this->user();
        if (! $user) {
            return [];
        }
        if ($this->deniedEverywhere($user, $permission)) {
            return [];
        }
        $branchIds = [];
        $companyWide = [];
        $all = false;
        foreach ($this->grants($user) as $grant) {
            if (! isset($grant['perms'][$permission])) {
                continue;
            }
            if ($grant['scope'] === self::GROUP) {
                $all = true;

                continue;
            }
            if ($grant['scope'] === self::COMPANY && $grant['company'] !== null) {
                $companyWide[$grant['company']] = $grant['company'];
            }
            if ($grant['scope'] === self::BRANCH && $grant['branch'] !== null) {
                $branchIds[$grant['branch']] = $grant['branch'];
            }
        }
        $denies = $this->deniesFor($user, $permission);
        $denyBranches = collect($denies)->where('scope', self::BRANCH)->pluck('branch')->all();
        $denyCompanies = collect($denies)->where('scope', self::COMPANY)->pluck('company')->all();
        if ($all) {
            if (! $denies) {
                return null;
            }

            return Branch::withoutGlobalScopes()->whereNotIn('company_id', $denyCompanies ?: [0])->whereNotIn('id', $denyBranches ?: [0])->pluck('id')->all();
        }
        if ($companyWide) {
            foreach (Branch::withoutGlobalScopes()->whereIn('company_id', array_values($companyWide))->pluck('id')->all() as $id) {
                $branchIds[$id] = $id;
            }
        }
        if ($denyCompanies) {
            foreach (Branch::withoutGlobalScopes()->whereIn('company_id', $denyCompanies)->pluck('id')->all() as $id) {
                unset($branchIds[$id]);
            }
        }

        return array_values(array_diff($branchIds, $denyBranches));
    }

    /** Does a grant cover this exact company/branch for the permission? */
    public function can(string $permission, ?int $companyId = null, ?int $branchId = null): bool
    {
        if (self::$system) {
            return true;
        }
        $user = $this->user();
        if (! $user) {
            return false;
        }
        if ($this->denied($user, $permission, $companyId, $branchId)) {
            return false;
        }
        foreach ($this->grants($user) as $grant) {
            if (! isset($grant['perms'][$permission])) {
                continue;
            }
            if ($grant['scope'] === self::GROUP) {
                return true;
            }
            if ($grant['scope'] === self::COMPANY && $companyId !== null && $grant['company'] === $companyId) {
                return true;
            }
            if ($grant['scope'] === self::BRANCH && $branchId !== null && $grant['branch'] === $branchId) {
                return true;
            }
        }

        return false;
    }

    /** Home dashboard path for the user, or null when they hold no dashboard permission. */
    public function homePath(): ?string
    {
        foreach (config('lsit.home_routes') as $permission => $path) {
            if ($this->hasAnywhere($permission)) {
                return $path;
            }
        }

        return null;
    }
}
