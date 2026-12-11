<?php

namespace App\Services\Education\Staff;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduStaff;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionService;
use App\Services\Education\EducationService;
use App\Services\UserService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * LSIT-010I centre staff. A manager hires staff for the branch they manage; the staff member gets an individual account with the
 * fixed `education_staff` role (student attendance for their own batches + their own attendance, nothing about money or other staff).
 * Everything is scoped here by company and branch; another branch answers 404.
 */
class StaffService
{
    public const ROLE = 'education_staff';

    public function __construct(private AccessService $access, private AuditLogger $audit, private EducationService $edu) {}

    public function me(): User
    {
        return $this->access->user() ?? throw new RuleViolation('forbidden', 'Sign in again.', 403);
    }

    /** The branch a manager works on: must exist in the company and be covered by the permission. */
    public function place(string $companyUuid, string $branchUuid, string $perm): array
    {
        $c = Company::withoutGlobalScopes()->where('uuid', $companyUuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $b = Branch::withoutGlobalScopes()->where(['uuid' => $branchUuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('invalid_branch', 'Choose a branch.', 422);
        $this->edu->requireWorkspace($c);
        if (! $this->access->can($perm, $c->id, $b->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this branch.', 403);
        }

        return [$c, $b];
    }

    /** One staff row, only if the signed-in user may manage that branch (otherwise 404, nothing leaks). */
    public function find(string $uuid, string $perm): EduStaff
    {
        $s = EduStaff::query()->where('uuid', $uuid)->first();
        // A manager's own attendance row is never managed through the staff screens (a manager cannot edit their own attendance).
        if (! $s || $s->is_manager || ! $this->access->can($perm, $s->company_id, $s->branch_id)) {
            throw new RuleViolation('not_found', 'Staff member not found.', 404);
        }

        return $s;
    }

    /** The signed-in user's own staff row (for the "I have arrived" button). */
    public function mine(): ?EduStaff
    {
        $me = $this->me();
        $row = EduStaff::query()->where(['user_id' => $me->id, 'status' => 'active'])->first();
        if ($row) {
            return $row;
        }
        if (EduStaff::query()->where('user_id', $me->id)->exists()) {
            return null; // a stopped staff member
        }

        return $this->managerRow($me);
    }

    /** A branch manager has no hired-staff row: make a hidden one (first use) so their own attendance and daily report can be recorded and tracked. */
    private function managerRow(User $me): ?EduStaff
    {
        $ids = $this->access->branchIds('education.staff.manage');
        if (! is_array($ids) || $ids === []) {
            return null; // CEO / company-wide roles do not give a daily attendance
        }
        $b = Branch::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->first();
        if (! $b) {
            return null;
        }
        $this->edu->requireWorkspace(Company::withoutGlobalScopes()->findOrFail($b->company_id));

        return EduStaff::query()->create(['company_id' => $b->company_id, 'branch_id' => $b->id, 'user_id' => $me->id, 'title' => 'Manager', 'status' => 'active', 'is_manager' => true, 'created_by' => $me->id]);
    }

    public function list(Company $c, Branch $b, bool $withSalary): array
    {
        $rows = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'is_manager' => false])->orderByDesc('status')->orderBy('id')->get();
        $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->map(fn (EduStaff $s) => $this->present($s, $users[$s->user_id] ?? null, $withSalary))->values()->all();
    }

    public function present(EduStaff $s, ?User $u, bool $withSalary): array
    {
        return ['id' => $s->uuid, 'name' => $u?->name, 'name_bn' => $u?->name_bn, 'username' => $u?->username, 'phone' => $u?->phone, 'title' => $s->title,
            'status' => $s->status, 'joined_on' => $s->joined_on?->toDateString(),
            'monthly_salary' => $withSalary && $s->monthly_salary_minor !== null ? Money::format((int) $s->monthly_salary_minor) : null];
    }

    private function money(?string $v): ?int
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        try {
            return Money::parse(trim($v));
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', 'Salary is not a valid amount.', 422);
        }
    }

    /** A sign-in name chosen by the manager: 3-30 lowercase letters, digits, dot, dash or underscore, not used by anyone else. */
    private function cleanUsername(?string $raw, ?int $exceptUserId = null): ?string
    {
        $u = $raw === null ? '' : mb_strtolower(trim($raw));
        if ($u === '') {
            return null;
        }
        if (! preg_match('/^[a-z0-9._-]{3,30}$/', $u)) {
            throw new RuleViolation('invalid_username', 'Username must be 3 to 30 letters, numbers, dot, dash or underscore (no spaces).', 422);
        }
        $taken = AccessService::runAsSystem(fn () => User::withTrashed()->withoutGlobalScopes()->where('username', $u)->when($exceptUserId, fn ($q) => $q->where('id', '!=', $exceptUserId))->exists());
        if ($taken) {
            throw new RuleViolation('username_taken', 'This username is already used. Choose another one.', 422);
        }

        return $u;
    }

    /**
     * Hire: creates the account, the employee record and the staff row in one transaction.
     *
     * @return array{staff:EduStaff, user:User, password:string}
     */
    public function hire(array $in): array
    {
        [$c, $b] = $this->place($in['company'], $in['branch'], 'education.staff.manage');
        $actor = $this->me();
        $role = AccessService::runAsSystem(fn () => Role::query()->where('organization_id', $actor->organization_id)->where('key', self::ROLE)->where('status', 'active')->first())
            ?: throw new RuleViolation('no_role', 'The staff role is not set up yet. Wait a few minutes after the update and try again.', 422);
        // Anti-escalation: a manager can only hand out what they hold themselves.
        foreach (AccessService::runAsSystem(fn () => $role->permissions()->where('permissions.status', 'implemented')->pluck('permissions.key')) as $key) {
            if (! str_starts_with($key, 'dashboard.') && ! $this->access->can($key, $c->id, $b->id)) {
                throw new RuleViolation('privilege_escalation', 'You cannot give access you do not hold yourself.', 403);
            }
        }
        $in['username'] = $this->cleanUsername($in['username'] ?? null);
        $salary = $this->money($in['monthly_salary'] ?? null);
        if (! empty($in['monthly_salary']) && ! $this->access->can('education.salary.manage', $c->id, $b->id)) {
            throw new RuleViolation('forbidden', 'You cannot set salaries.', 403);
        }

        return DB::transaction(function () use ($in, $c, $b, $role, $actor, $salary) {
            // Account creation uses the existing user service; our own checks above replace its identity.* checks for this narrow case.
            $res = AccessService::runAsSystem(fn () => app(UserService::class)->create([
                'name' => $in['name'], 'name_bn' => $in['name_bn'] ?? null, 'phone' => $in['phone'] ?? null, 'email' => $in['email'] ?? null, 'username' => $in['username'] ?? null,
                'role_id' => $role->id, 'scope' => 'branch', 'company_id' => $c->id, 'branch_id' => $b->id,
                'employee' => ['employment_type' => 'full_time', 'branch_ids' => [$b->id], 'joining_date' => $in['joined_on'] ?? now('Asia/Dhaka')->toDateString()],
            ]));
            $user = $res['user'];
            $emp = AccessService::runAsSystem(fn () => Employee::query()->where('user_id', $user->id)->first());
            $s = EduStaff::query()->create(['company_id' => $c->id, 'branch_id' => $b->id, 'user_id' => $user->id, 'employee_id' => $emp?->id, 'title' => ($in['title'] ?? null) ?: null,
                'monthly_salary_minor' => $salary, 'joined_on' => $in['joined_on'] ?? now('Asia/Dhaka')->toDateString(), 'status' => 'active', 'created_by' => $actor->id]);
            // The audit row says a person was hired, never the salary.
            $this->audit->record('education.staff.hired', ['company_id' => $c->id, 'branch_id' => $b->id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid, 'new' => ['name' => $user->name]]);

            return ['staff' => $s, 'user' => $user, 'password' => $res['password']];
        });
    }

    public function update(string $uuid, array $in): EduStaff
    {
        $s = $this->find($uuid, 'education.staff.manage');
        $set = [];
        if (array_key_exists('title', $in)) {
            $set['title'] = ($in['title'] ?? null) ?: null;
        }
        if (array_key_exists('monthly_salary', $in)) {
            if (! $this->access->can('education.salary.manage', $s->company_id, $s->branch_id)) {
                throw new RuleViolation('forbidden', 'You cannot set salaries.', 403);
            }
            $set['monthly_salary_minor'] = $this->money($in['monthly_salary']);
        }
        if (array_key_exists('username', $in) && ($new = $this->cleanUsername($in['username'], $s->user_id)) !== null) {
            AccessService::runAsSystem(fn () => User::withoutGlobalScopes()->whereKey($s->user_id)->update(['username' => $new, 'updated_by' => $this->me()->id]));
            $set['username'] = true; // the audit row lists the changed fields only
        }
        unset($set['username']);
        $s->forceFill($set)->save();
        $this->audit->record('education.staff.updated', ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid, 'new' => ['fields' => array_keys($set)]]);

        return $s->refresh();
    }

    /** Stop or restart a staff member. Stopping also suspends the sign-in; nothing is deleted. */
    public function setStatus(string $uuid, string $to): EduStaff
    {
        $s = $this->find($uuid, 'education.staff.manage');
        if (! in_array($to, ['active', 'stopped'], true)) {
            throw new RuleViolation('invalid_status', 'Unknown status.', 422);
        }
        DB::transaction(function () use ($s, $to) {
            $s->forceFill(['status' => $to])->save();
            AccessService::runAsSystem(fn () => User::withoutGlobalScopes()->whereKey($s->user_id)->update($to === 'stopped'
                ? ['status' => 'suspended', 'is_active' => false, 'suspended_at' => now(), 'status_reason' => 'Staff stopped by manager']
                : ['status' => 'active', 'is_active' => true, 'suspended_at' => null, 'status_reason' => null]));
            if ($to === 'stopped') {
                app(\App\Services\SessionService::class)->revokeAll(AccessService::runAsSystem(fn () => User::withoutGlobalScopes()->find($s->user_id)));
            }
        });
        $this->audit->record('education.staff.'.($to === 'stopped' ? 'stopped' : 'restarted'), ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid]);

        return $s->refresh();
    }

    /** A new one-time password for a staff member who lost theirs. The old sessions end; the staff member must choose a new password at the next sign-in. */
    public function resetPassword(string $uuid): array
    {
        $s = $this->find($uuid, 'education.staff.manage');
        $actor = $this->me();
        $user = AccessService::runAsSystem(fn () => User::withoutGlobalScopes()->find($s->user_id));
        if (! $user || $user->id === $actor->id) {
            throw new RuleViolation('forbidden', 'You cannot reset this password here.', 403);
        }
        $password = UserService::generatePassword();
        DB::transaction(function () use ($user, $password, $actor, $s) {
            AccessService::runAsSystem(function () use ($user, $password, $actor) {
                $user->forceFill(['password' => $password, 'must_change_password' => true, 'password_changed_at' => null, 'remember_token' => null, 'updated_by' => $actor->id])->save();
            });
            app(SessionService::class)->revokeAll($user);
            $this->audit->record('education.staff.password_reset', ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid]);
        });

        return ['password' => $password, 'username' => $user->username];
    }
}
