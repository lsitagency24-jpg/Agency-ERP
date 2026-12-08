<?php

namespace App\Services;

use App\Exceptions\RuleViolation;
use App\Models\AssignmentHistory;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Account lifecycle: create, update, suspend/activate/archive/restore, password reset, assignments. */
class UserService
{
    public function __construct(private UserAccess $guard, private AssignmentService $assignments, private AuditLogger $audit, private SessionService $sessions, private SecurityEvents $events) {}

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $digits = preg_replace('/[^\d+]/', '', $phone);
        if (str_starts_with($digits, '+880')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '880')) {
            $digits = '0'.substr($digits, 3);
        }

        return $digits;
    }

    /** One-time initial password: 14 chars, shown once to the administrator, stored only as a hash. */
    public static function generatePassword(): string
    {
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 14; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out.random_int(10, 99);
    }

    public function uniqueUsername(string $base): string
    {
        $base = Str::of($base)->lower()->replaceMatches('/[^a-z0-9._-]/', '')->limit(30, '')->toString() ?: 'user';
        $name = $base;
        $i = 1;
        while (AccessService::runAsSystem(fn () => User::withTrashed()->where('username', $name)->exists())) {
            $name = $base.(++$i);
        }

        return $name;
    }

    /**
     * @param array{name:string,name_bn?:?string,email?:?string,username?:?string,phone?:?string,address?:?string,home_company_id?:?int,
     *   role_id:int,scope:string,company_id?:?int,branch_id?:?int,employee?:?array} $data
     * @return array{user:User, password:string}
     */
    public function create(array $data): array
    {
        $actor = $this->guard->actor();
        $role = AccessService::runAsSystem(fn () => Role::query()->where('organization_id', $actor->organization_id)->findOrFail($data['role_id']));
        $company = isset($data['company_id']) ? AccessService::runAsSystem(fn () => Company::query()->find($data['company_id'])) : null;
        $branch = isset($data['branch_id']) ? AccessService::runAsSystem(fn () => Branch::query()->find($data['branch_id'])) : null;
        $scope = $data['scope'];
        if ($branch) {
            $company = AccessService::runAsSystem(fn () => Company::query()->find($branch->company_id));
        }
        $this->guard->assertCanGrantRole($role, $scope, $company?->id, $branch?->id);
        if (! $this->canCreateAt($company?->id)) {
            throw new RuleViolation('forbidden', 'You cannot create accounts for this company.', 403);
        }

        $phone = self::normalizePhone($data['phone'] ?? null);
        $password = self::generatePassword();
        $email = $data['email'] ?? null;
        $email = $email ? Str::lower(trim($email)) : null;
        $username = $this->uniqueUsername($data['username'] ?? ($email ? Str::before($email, '@') : $data['name']));

        return DB::transaction(function () use ($data, $actor, $role, $company, $branch, $scope, $phone, $password, $email, $username) {
            if ($email && AccessService::runAsSystem(fn () => User::withTrashed()->where('email', $email)->exists())) {
                throw new RuleViolation('duplicate_email', 'This email is already used by another account.');
            }
            $user = AccessService::runAsSystem(fn () => User::query()->create([
                'organization_id' => $actor->organization_id,
                'home_company_id' => $company?->id,
                'name' => trim($data['name']), 'name_bn' => $data['name_bn'] ?? null,
                // Accounts without an email use a reserved placeholder that can never receive mail.
                'email' => $email ?? $username.'@no-email.invalid',
                'username' => $username, 'phone' => $phone, 'address' => $data['address'] ?? null,
                'password' => $password, 'status' => 'active', 'is_active' => true,
                'must_change_password' => true, 'password_changed_at' => null,
                'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]));
            $this->assignments->grant($user, $role, $scope, $company, $branch, $actor);
            $this->history($user, 'role_granted', $role, $scope, $company?->id, $branch?->id);
            if (! empty($data['employee']) && $company) {
                app(EmployeeService::class)->createFor($user, $company, $data['employee'], $branch);
            }
            $this->audit->record('user.created', ['company_id' => $company?->id, 'branch_id' => $branch?->id, 'subject_type' => 'user', 'subject_id' => $user->uuid,
                'new' => ['username' => $username, 'name' => $user->name, 'role' => $role->key, 'scope' => $scope]]);

            return ['user' => $user, 'password' => $password];
        });
    }

    private function canCreateAt(?int $companyId): bool
    {
        return app(AccessService::class)->can('identity.user.create', $companyId);
    }

    public function update(User $user, array $data): User
    {
        $actor = $this->guard->actor();
        $this->guard->authorizeTarget($user, 'identity.user.update');
        $allowed = array_intersect_key($data, array_flip(['name', 'name_bn', 'email', 'phone', 'address']));
        if (array_key_exists('phone', $allowed)) {
            $allowed['phone'] = self::normalizePhone($allowed['phone']);
        }
        if (! empty($allowed['email'])) {
            $allowed['email'] = Str::lower(trim($allowed['email']));
            if (AccessService::runAsSystem(fn () => User::withTrashed()->where('email', $allowed['email'])->where('id', '!=', $user->id)->exists())) {
                throw new RuleViolation('duplicate_email', 'This email is already used by another account.');
            }
        }
        $before = $user->only(array_keys($allowed));
        DB::transaction(function () use ($user, $allowed, $actor, $before) {
            $user->forceFill($allowed + ['updated_by' => $actor->id])->save();
            $changed = array_diff_assoc($allowed, $before);
            if ($changed) {
                $this->audit->record('user.updated', ['subject_type' => 'user', 'subject_id' => $user->uuid, 'old' => array_intersect_key($before, $changed), 'new' => $changed]);
            }
        });

        return $user->refresh();
    }

    /** @param 'suspend'|'activate'|'archive'|'restore' $action */
    public function changeStatus(User $user, string $action, ?string $reason = null): User
    {
        $this->guard->authorizeTarget($user, 'identity.user.status');
        $this->guard->assertNotSelf($user, 'suspend or archive your own account');
        $target = match ($action) {
            'suspend' => 'suspended', 'archive' => 'archived', 'activate', 'restore' => 'active',
        };
        if ($action === 'activate' && $user->status !== 'suspended') {
            throw new RuleViolation('invalid_state', 'Only suspended accounts can be activated.');
        }
        if ($action === 'restore' && $user->status !== 'archived') {
            throw new RuleViolation('invalid_state', 'Only archived accounts can be restored.');
        }
        if ($target !== 'active') {
            if ($user->status === $target) {
                throw new RuleViolation('invalid_state', 'The account is already in that state.');
            }
            $this->guard->assertNotLastAdministrator($user);
        }
        if (in_array($action, ['restore', 'activate'], true)) {
            $this->assertEmploymentAllowsLogin($user);
        }
        DB::transaction(function () use ($user, $target, $action, $reason) {
            $old = $user->status;
            $user->forceFill([
                'status' => $target, 'is_active' => $target === 'active',
                'suspended_at' => $target === 'active' ? null : now(),
                'status_reason' => $target === 'active' ? null : mb_substr((string) $reason, 0, 250),
                'updated_by' => $this->guard->actor()->id,
            ])->save();
            if ($target !== 'active') {
                $this->sessions->revokeAll($user);   // takes effect immediately
            }
            $this->events->record($action === 'suspend' ? 'suspended' : ($action === 'archive' ? 'archived' : 'activated'), $user, null, ['by' => $this->guard->actor()->uuid]);
            $this->audit->record("user.$action", ['subject_type' => 'user', 'subject_id' => $user->uuid, 'old' => ['status' => $old], 'new' => ['status' => $target, 'reason' => $reason]]);
            app(AccessService::class)->forget();
        });

        return $user->refresh();
    }

    private function assertEmploymentAllowsLogin(User $user): void
    {
        $ended = AccessService::runAsSystem(fn () => Employee::query()->where('user_id', $user->id)->whereIn('employment_status', Employee::ENDED)->exists());
        if ($ended) {
            throw new RuleViolation('employment_ended', 'This person\'s employment has ended. Reinstate the employee first.');
        }
    }

    /** @return string the one-time new password */
    public function resetPassword(User $user): string
    {
        $this->guard->authorizeTarget($user, 'identity.user.password_reset');
        $this->guard->assertNotSelf($user, 'reset your own password here; use Change password');
        $password = self::generatePassword();
        DB::transaction(function () use ($user, $password) {
            $user->forceFill(['password' => $password, 'must_change_password' => true, 'password_changed_at' => null, 'remember_token' => null, 'updated_by' => $this->guard->actor()->id])->save();
            $this->sessions->revokeAll($user);
            $this->events->record('password_reset', $user, null, ['by' => $this->guard->actor()->uuid]);
            $this->audit->record('user.password_reset', ['subject_type' => 'user', 'subject_id' => $user->uuid]);
        });

        return $password;
    }

    public function grantRole(User $user, Role $role, string $scope, ?Company $company, ?Branch $branch): UserRoleAssignment
    {
        $actor = $this->guard->actor();
        $this->guard->assertNotSelf($user);
        if ($branch) {
            $company = AccessService::runAsSystem(fn () => Company::query()->find($branch->company_id));
        }
        $this->guard->assertCanGrantRole($role, $scope, $company?->id, $branch?->id);

        return DB::transaction(function () use ($user, $role, $scope, $company, $branch, $actor) {
            $a = $this->assignments->grant($user, $role, $scope, $company, $branch, $actor);
            if (! $user->home_company_id && $company) {
                $user->forceFill(['home_company_id' => $company->id])->save();
            }
            $this->history($user, 'role_granted', $role, $scope, $company?->id, $branch?->id);
            $this->audit->record('user.role_granted', ['company_id' => $company?->id, 'branch_id' => $branch?->id, 'subject_type' => 'user', 'subject_id' => $user->uuid, 'new' => ['role' => $role->key, 'scope' => $scope]]);
            $this->sessions->revokeAll($user);   // re-evaluate access at next request
            app(AccessService::class)->forget();

            return $a;
        });
    }

    public function revokeRole(User $user, UserRoleAssignment $a): void
    {
        $this->guard->assertNotSelf($user);
        $role = AccessService::runAsSystem(fn () => Role::query()->findOrFail($a->role_id));
        $this->guard->assertCanTouchRole($role);
        if (! app(AccessService::class)->can('identity.assignment.manage', $a->company_id, $a->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot change access in this company or branch.', 403);
        }
        if ($role->key === 'ceo' && $a->scope_type === 'group') {
            $this->guard->assertNotLastAdministrator($user);
        }
        DB::transaction(function () use ($user, $a, $role) {
            $a->delete();
            if ($a->branch_id) {
                $left = AccessService::runAsSystem(fn () => UserRoleAssignment::query()->where('user_id', $user->id)->where('branch_id', $a->branch_id)->exists());
                if (! $left) {
                    DB::table('user_branch_assignments')->where('user_id', $user->id)->where('branch_id', $a->branch_id)->delete();
                }
            }
            if ($a->scope_type === 'company') {
                DB::table('user_company_assignments')->where('user_id', $user->id)->where('company_id', $a->company_id)->delete();
            }
            $this->history($user, 'role_revoked', $role, $a->scope_type, $a->company_id, $a->branch_id);
            $this->audit->record('user.role_revoked', ['company_id' => $a->company_id, 'branch_id' => $a->branch_id, 'subject_type' => 'user', 'subject_id' => $user->uuid, 'old' => ['role' => $role->key, 'scope' => $a->scope_type]]);
            $this->sessions->revokeAll($user);
            app(AccessService::class)->forget();
        });
    }

    public function history(User $user, string $action, ?Role $role, ?string $scope, ?int $companyId, ?int $branchId, array $meta = []): void
    {
        AccessService::runAsSystem(fn () => AssignmentHistory::query()->create([
            'user_id' => $user->id, 'action' => $action, 'role_key' => $role?->key, 'scope_type' => $scope,
            'company_id' => $companyId, 'branch_id' => $branchId, 'actor_user_id' => $this->guard->actor()->id,
            'meta' => $meta ?: null, 'occurred_at' => now()->utc(),
        ]));
    }
}
