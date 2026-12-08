<?php

namespace App\Support\Access;

use App\Models\Branch;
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

        return $user instanceof User && $user->is_active ? $user : null;
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    /** @return array<int, array{scope:string, company:?int, branch:?int, perms:array<string,bool>}> */
    private function grants(User $user): array
    {
        if (! isset($this->cache[$user->id])) {
            $rows = UserRoleAssignment::query()
                ->where('user_id', $user->id)
                ->with('role.permissions:id,key')
                ->get();

            $this->cache[$user->id] = $rows->map(fn (UserRoleAssignment $a) => [
                'scope' => $a->scope_type,
                'company' => $a->company_id,
                'branch' => $a->branch_id,
                'perms' => $a->role->permissions->pluck('key')->flip()->map(fn () => true)->all(),
            ])->all();
        }

        return $this->cache[$user->id];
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
        $ids = [];
        foreach ($this->grants($user) as $grant) {
            if (! isset($grant['perms'][$permission])) {
                continue;
            }
            if ($grant['scope'] === self::GROUP) {
                return null;
            }
            if ($grant['company'] !== null) {
                $ids[$grant['company']] = $grant['company'];
            }
        }

        return array_values($ids);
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
        $branchIds = [];
        $companyWide = [];
        foreach ($this->grants($user) as $grant) {
            if (! isset($grant['perms'][$permission])) {
                continue;
            }
            if ($grant['scope'] === self::GROUP) {
                return null;
            }
            if ($grant['scope'] === self::COMPANY && $grant['company'] !== null) {
                $companyWide[$grant['company']] = $grant['company'];
            }
            if ($grant['scope'] === self::BRANCH && $grant['branch'] !== null) {
                $branchIds[$grant['branch']] = $grant['branch'];
            }
        }
        if ($companyWide) {
            $viaCompany = Branch::withoutGlobalScopes()
                ->whereIn('company_id', array_values($companyWide))
                ->pluck('id')->all();
            foreach ($viaCompany as $id) {
                $branchIds[$id] = $id;
            }
        }

        return array_values($branchIds);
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
