<?php

namespace App\Services;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompensationProfile;
use App\Models\Employee;
use App\Models\User;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\DB;

class EmployeeService
{
    public function __construct(private UserAccess $guard, private AuditLogger $audit, private SessionService $sessions) {}

    public function nextCode(Company $company): string
    {
        $max = AccessService::runAsSystem(fn () => Employee::query()->where('company_id', $company->id)->lockForUpdate()->pluck('employee_code'))
            ->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 0;

        return sprintf('%s-E%04d', $company->code, $max + 1);
    }

    /** Create the employee profile for an account (or without one). Branches must belong to the single company. */
    public function createFor(?User $user, Company $company, array $data, ?Branch $branch = null): Employee
    {
        $actor = $this->guard->actor();
        if (! app(AccessService::class)->can('workforce.employee.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage employees of this company.', 403);
        }

        return DB::transaction(function () use ($user, $company, $data, $branch, $actor) {
            $this->assertParents($company, $data);
            $emp = AccessService::runAsSystem(fn () => Employee::query()->create([
                'company_id' => $company->id, 'user_id' => $user?->id,
                'employee_code' => $data['employee_code'] ?? $this->nextCode($company),
                'name' => $data['name'] ?? $user?->name, 'name_bn' => $data['name_bn'] ?? $user?->name_bn,
                'phone' => $user?->phone ?? UserService::normalizePhone($data['phone'] ?? null),
                'email' => $data['email'] ?? null,
                'department_id' => $data['department_id'] ?? null, 'designation_id' => $data['designation_id'] ?? null,
                'reporting_employee_id' => $data['reporting_employee_id'] ?? null,
                'joining_date' => $data['joining_date'] ?? null,
                'employment_type' => $data['employment_type'] ?? 'full_time', 'employment_status' => 'active',
                'notes' => $data['notes'] ?? null, 'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]));
            $this->syncBranches($emp, $company, $data['branch_ids'] ?? ($branch ? [$branch->id] : []));
            $this->audit->record('employee.created', ['company_id' => $company->id, 'subject_type' => 'employee', 'subject_id' => $emp->uuid, 'new' => ['code' => $emp->employee_code, 'type' => $emp->employment_type]]);

            return $emp;
        });
    }

    private function assertParents(Company $company, array $data): void
    {
        foreach ([['department_id', \App\Models\Department::class], ['designation_id', \App\Models\Designation::class], ['reporting_employee_id', Employee::class]] as [$key, $model]) {
            if (! empty($data[$key]) && ! AccessService::runAsSystem(fn () => $model::query()->where('company_id', $company->id)->whereKey($data[$key])->exists())) {
                throw new RuleViolation('invalid_reference', 'The selected '.str_replace('_id', '', $key).' does not belong to this company.');
            }
        }
    }

    /** @param list<int> $branchIds */
    public function syncBranches(Employee $emp, Company $company, array $branchIds): void
    {
        $valid = AccessService::runAsSystem(fn () => Branch::query()->where('company_id', $company->id)->whereIn('id', $branchIds)->pluck('id')->all());
        if (count($valid) !== count(array_unique($branchIds))) {
            throw new RuleViolation('invalid_branch', 'A selected branch does not belong to the employee\'s company.');
        }
        DB::table('employee_branches')->where('employee_id', $emp->id)->delete();
        foreach ($valid as $id) {
            DB::table('employee_branches')->insert(['employee_id' => $emp->id, 'company_id' => $company->id, 'branch_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function update(Employee $emp, array $data): Employee
    {
        $company = AccessService::runAsSystem(fn () => Company::query()->findOrFail($emp->company_id));
        if (! app(AccessService::class)->can('workforce.employee.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage employees of this company.', 403);
        }
        $this->assertParents($company, $data);
        if (isset($data['reporting_employee_id']) && (int) $data['reporting_employee_id'] === $emp->id) {
            throw new RuleViolation('invalid_reference', 'A person cannot report to themselves.');
        }
        $fields = array_intersect_key($data, array_flip(['name', 'name_bn', 'phone', 'email', 'department_id', 'designation_id', 'reporting_employee_id', 'joining_date', 'employment_type', 'notes']));
        if (array_key_exists('phone', $fields)) {
            $fields['phone'] = UserService::normalizePhone($fields['phone']);
        }

        return DB::transaction(function () use ($emp, $fields, $data, $company) {
            $before = $emp->only(array_keys($fields));
            $emp->forceFill($fields + ['updated_by' => $this->guard->actor()->id])->save();
            if (array_key_exists('branch_ids', $data)) {
                $this->syncBranches($emp, $company, (array) $data['branch_ids']);
            }
            $this->audit->record('employee.updated', ['company_id' => $company->id, 'subject_type' => 'employee', 'subject_id' => $emp->uuid, 'old' => $before, 'new' => $fields]);

            return $emp->refresh();
        });
    }

    /** Employment status is separate from login status; ending employment suspends the account safely. */
    public function setStatus(Employee $emp, string $status): Employee
    {
        if (! in_array($status, Employee::STATUSES, true)) {
            throw new RuleViolation('invalid_status', 'Unknown employment status.');
        }
        if (! app(AccessService::class)->can('workforce.employee.manage', $emp->company_id)) {
            throw new RuleViolation('forbidden', 'You cannot manage employees of this company.', 403);
        }
        return DB::transaction(function () use ($emp, $status) {
            $old = $emp->employment_status;
            $emp->forceFill(['employment_status' => $status, 'updated_by' => $this->guard->actor()->id])->save();
            $user = $emp->user_id ? AccessService::runAsSystem(fn () => User::query()->find($emp->user_id)) : null;
            $accountNote = null;
            if ($user && in_array($status, Employee::ENDED, true) && $user->status === 'active') {
                $this->guard->assertNotSelf($user, 'end your own employment');
                $this->guard->assertNotLastAdministrator($user);
                $user->forceFill(['status' => 'suspended', 'is_active' => false, 'suspended_at' => now(), 'status_reason' => 'Employment ended'])->save();
                $this->sessions->revokeAll($user);
                app(SecurityEvents::class)->record('suspended', $user, null, ['reason' => 'employment_ended']);
                $accountNote = 'account_suspended';
            }
            $this->audit->record('employee.status', ['company_id' => $emp->company_id, 'subject_type' => 'employee', 'subject_id' => $emp->uuid, 'old' => ['status' => $old], 'new' => ['status' => $status, 'account' => $accountNote]]);

            return $emp->refresh();
        });
    }

    /** New salary configuration closes the previous one the day before (history is kept). No payroll runs from this. */
    public function setCompensation(Employee $emp, array $data): CompensationProfile
    {
        if (! app(AccessService::class)->can('workforce.compensation.manage', $emp->company_id)) {
            throw new RuleViolation('forbidden', 'You cannot manage compensation for this company.', 403);
        }

        return DB::transaction(function () use ($emp, $data) {
            $from = \Illuminate\Support\Carbon::parse($data['effective_from']);
            AccessService::runAsSystem(fn () => CompensationProfile::query()->where('employee_id', $emp->id)->whereNull('effective_to')
                ->where('effective_from', '<', $from->format('Y-m-d'))->update(['effective_to' => $from->copy()->subDay()->format('Y-m-d')]));
            $row = AccessService::runAsSystem(fn () => CompensationProfile::query()->create([
                'employee_id' => $emp->id, 'company_id' => $emp->company_id, 'salary_type' => $data['salary_type'],
                'monthly_amount_minor' => $data['monthly_amount_minor'] ?? null, 'daily_rate_minor' => $data['daily_rate_minor'] ?? null,
                'commission' => $data['commission'] ?? null, 'currency' => 'BDT', 'effective_from' => $from->format('Y-m-d'),
                'notes' => $data['notes'] ?? null, 'created_by' => $this->guard->actor()->id,
            ]));
            // The audit row records that a change happened, never the amounts.
            $this->audit->record('compensation.changed', ['company_id' => $emp->company_id, 'subject_type' => 'employee', 'subject_id' => $emp->uuid, 'new' => ['salary_type' => $data['salary_type'], 'effective_from' => $from->format('Y-m-d')]]);

            return $row;
        });
    }
}
