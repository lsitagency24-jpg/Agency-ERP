<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Support\Access\AccessService;

/** API shapes for people. Never includes password hashes, tokens, internal ids or raw session ids. */
class PeoplePresenter
{
    public static function user(User $u, bool $detail = false): array
    {
        $assignments = AccessService::runAsSystem(fn () => UserRoleAssignment::query()->with('role')->where('user_id', $u->id)->get());
        $companyIds = $assignments->pluck('company_id')->filter()->merge([$u->home_company_id])->filter()->unique()->values();
        $branchIds = $assignments->pluck('branch_id')->filter()->unique()->values();
        $companies = AccessService::runAsSystem(fn () => Company::query()->whereIn('id', $companyIds)->get()->keyBy('id'));
        $branches = AccessService::runAsSystem(fn () => Branch::query()->whereIn('id', $branchIds)->get()->keyBy('id'));

        $row = [
            'id' => $u->uuid, 'name' => $u->name, 'name_bn' => $u->name_bn, 'username' => $u->username,
            'email' => str_ends_with((string) $u->email, '@no-email.invalid') ? null : $u->email,
            'phone' => $u->phone, 'status' => $u->status,
            'must_change_password' => (bool) $u->must_change_password,
            'home_company' => ($c = $companies->get($u->home_company_id)) ? ['id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn] : null,
            'roles' => $assignments->map(fn ($a) => self::assignment($a, $companies, $branches))->values()->all(),
            'last_login_at' => $u->last_login_at?->utc()->toIso8601String(),
            'last_activity_at' => $u->last_activity_at?->utc()->toIso8601String(),
            'created_at' => $u->created_at?->utc()->toIso8601String(),
        ];
        if ($detail) {
            $row += [
                'address' => $u->address, 'status_reason' => $u->status_reason,
                'suspended_at' => $u->suspended_at?->utc()->toIso8601String(),
                'password_changed_at' => $u->password_changed_at?->utc()->toIso8601String(),
            ];
        }

        return $row;
    }

    public static function assignment(UserRoleAssignment $a, $companies, $branches): array
    {
        $c = $a->company_id ? $companies->get($a->company_id) : null;
        $b = $a->branch_id ? $branches->get($a->branch_id) : null;

        return [
            'id' => (string) $a->id,
            'role' => ['key' => $a->role->key, 'name' => $a->role->name, 'name_bn' => $a->role->name_bn, 'is_protected' => (bool) $a->role->is_protected],
            'scope' => $a->scope_type,
            'company' => $c ? ['id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn] : null,
            'branch' => $b ? ['id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn] : null,
            'granted_at' => $a->created_at?->utc()->toIso8601String(),
        ];
    }

    public static function role(Role $r, bool $withPermissions = false): array
    {
        $row = [
            'id' => (string) $r->id, 'key' => $r->key, 'name' => $r->name, 'name_bn' => $r->name_bn, 'description' => $r->description,
            'is_system' => (bool) $r->is_system, 'is_protected' => (bool) $r->is_protected, 'status' => $r->status, 'scope_limit' => $r->scope_limit,
            'permission_count' => $r->permissions_count ?? null, 'user_count' => $r->users_count ?? null,
        ];
        if ($withPermissions) {
            $row['permissions'] = $r->permissions()->pluck('permissions.key')->sort()->values()->all();
        }

        return $row;
    }

    public static function employee(Employee $e, bool $showCompensation = false): array
    {
        $branchIds = \Illuminate\Support\Facades\DB::table('employee_branches')->where('employee_id', $e->id)->pluck('branch_id');
        $branches = AccessService::runAsSystem(fn () => Branch::query()->whereIn('id', $branchIds)->get());
        $row = [
            'id' => $e->uuid, 'employee_code' => $e->employee_code, 'name' => $e->name, 'name_bn' => $e->name_bn,
            'phone' => $e->phone, 'email' => $e->email,
            'company' => $e->relationLoaded('company') && $e->company ? ['id' => $e->company->uuid, 'code' => $e->company->code, 'name' => $e->company->name, 'name_bn' => $e->company->name_bn] : null,
            'branches' => $branches->map(fn ($b) => ['id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn])->values()->all(),
            'department' => $e->relationLoaded('department') && $e->department ? ['id' => $e->department->uuid, 'name' => $e->department->name, 'name_bn' => $e->department->name_bn] : null,
            'designation' => $e->relationLoaded('designation') && $e->designation ? ['id' => $e->designation->uuid, 'name' => $e->designation->name, 'name_bn' => $e->designation->name_bn] : null,
            'joining_date' => $e->joining_date?->format('Y-m-d'),
            'employment_type' => $e->employment_type, 'employment_status' => $e->employment_status,
            'account' => $e->relationLoaded('user') && $e->user ? ['id' => $e->user->uuid, 'username' => $e->user->username, 'status' => $e->user->status] : null,
            'notes' => $e->notes,
        ];
        if ($showCompensation) {
            $row['compensation'] = $e->compensation->map(fn ($p) => [
                'id' => $p->uuid, 'salary_type' => $p->salary_type, 'monthly_amount_minor' => $p->monthly_amount_minor,
                'daily_rate_minor' => $p->daily_rate_minor, 'commission' => $p->commission, 'currency' => $p->currency,
                'effective_from' => $p->effective_from?->format('Y-m-d'), 'effective_to' => $p->effective_to?->format('Y-m-d'), 'notes' => $p->notes,
            ])->values()->all();
        }

        return $row;
    }
}
