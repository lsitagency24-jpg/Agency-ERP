<?php

namespace App\Services;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * "Safe delete": a record is physically removed only when nothing else in the system points at it.
 * If anything does, nothing is deleted, the response is 409 `in_use` with the list of blocking
 * record types and counts, and the caller is told to archive instead.
 *
 * The check is generic: it reads the database's own foreign keys, so tables added by future phases
 * (accounting, students, projects ...) automatically block a delete without anyone remembering to
 * update this class. Rows that merely configure the record (module switches, settings, a user's
 * own role grants) are listed explicitly as "owned" and are removed together with it.
 */
class SafeDelete
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Rows in other tables that reference table.id = $id (through real foreign keys).
     *
     * @param  list<string>  $ignore tables whose rows are owned by the record and go with it
     * @return array<string,int> table => number of referencing rows
     */
    public function usage(string $table, int $id, array $ignore = []): array
    {
        $found = [];
        foreach (Schema::getTableListing() as $name) {
            $name = preg_replace('/^.*\./', '', $name);
            if (in_array($name, $ignore, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($name) as $fk) {
                if ($fk['foreign_table'] !== $table) {
                    continue;
                }
                $i = array_search('id', $fk['foreign_columns'], true);
                if ($i === false) {
                    continue;
                }
                $count = DB::table($name)->where($fk['columns'][$i], $id)->count();
                if ($count > 0) {
                    $found[$name] = max($found[$name] ?? 0, $count);   // composite + simple FKs can describe the same rows
                }
            }
        }
        ksort($found);

        return $found;
    }

    /** @param array<string,int> $usage */
    private function refuse(string $what, array $usage): never
    {
        throw new RuleViolation('in_use', "This $what is already in use, so it cannot be deleted. Archive it instead.", 409, [
            'usage' => collect($usage)->map(fn ($count, $table) => ['table' => $table, 'count' => $count])->values()->all(),
        ]);
    }

    private function done(string $action, string $type, string|int $subject, array $snapshot, ?int $companyId = null): void
    {
        // Snapshot holds names/codes only: never passwords, salary or other sensitive values.
        $this->audit->record($action, ['company_id' => $companyId, 'subject_type' => $type, 'subject_id' => $subject, 'old' => $snapshot]);
    }

    public function businessType(BusinessType $type): void
    {
        $usage = $this->usage('business_types', $type->id);
        if ($usage) {
            $this->refuse('business type', $usage);
        }
        DB::transaction(function () use ($type) {
            $snap = ['code' => $type->code, 'name' => $type->name];
            $type->delete();
            $this->done('business_type.deleted', 'business_type', $snap['code'], $snap);
        });
    }

    public function branch(Branch $branch): void
    {
        if ($branch->is_primary_unit) {
            $others = Branch::withoutGlobalScopes()->where('company_id', $branch->company_id)->where('id', '!=', $branch->id)->exists();
            if ($others) {
                throw new RuleViolation('primary_unit', 'Choose another primary operating unit before deleting this one.');
            }
        }
        $usage = $this->usage('branches', $branch->id);
        if ($usage) {
            $this->refuse('branch', $usage);
        }
        DB::transaction(function () use ($branch) {
            $snap = ['code' => $branch->code, 'name' => $branch->name];
            DB::table('settings')->where('scope_type', 'branch')->where('scope_id', $branch->id)->delete();
            $uuid = $branch->uuid;
            $companyId = $branch->company_id;
            $branch->forceDelete();   // models soft-delete by default; this removes the row for real
            $this->done('branch.deleted', 'branch', $uuid, $snap, $companyId);
        });
    }

    public function company(Company $company): void
    {
        $usage = $this->usage('companies', $company->id, ['company_modules']);
        if ($usage) {
            $this->refuse('company', $usage);
        }
        $logo = $company->logo_path;
        DB::transaction(function () use ($company) {
            $snap = ['code' => $company->code, 'name' => $company->name];
            DB::table('company_modules')->where('company_id', $company->id)->delete();
            DB::table('settings')->where('scope_type', 'company')->where('scope_id', $company->id)->delete();
            $uuid = $company->uuid;
            $company->forceDelete();
            $this->done('company.deleted', 'company', $uuid, $snap);
        });
        if ($logo) {
            Storage::disk('local')->delete($logo);   // only after the database commit succeeded
        }
    }

    /** Departments and designations. */
    public function lookup(Department|Designation $row, string $kind): void
    {
        $usage = $this->usage($row->getTable(), $row->id);
        if ($usage) {
            $this->refuse($kind, $usage);
        }
        DB::transaction(function () use ($row, $kind) {
            $snap = ['name' => $row->name];
            $uuid = $row->uuid;
            $companyId = $row->company_id;
            $row->delete();
            $this->done("$kind.deleted", $kind, $uuid, $snap, $companyId);
        });
    }

    /**
     * A user can be deleted only if the account never did anything: never signed in, never wrote an audit
     * entry, nobody else points at it, and its employee profile (if any) holds no pay configuration.
     * Its own role grants, assignments, overrides, preferences and sessions are removed with it.
     */
    public function user(User $user): void
    {
        $owned = ['user_role_assignments', 'user_company_assignments', 'user_branch_assignments', 'user_permission_overrides', 'user_preferences', 'employees'];
        $usage = $this->usage('users', $user->id, $owned);

        $signedIn = DB::table('login_events')->where('user_id', $user->id)->whereIn('event', ['login', 'password_changed'])->count();
        if ($signedIn) {
            $usage['login_events'] = $signedIn;
        }
        $acted = DB::table('audit_logs')->where('actor_user_id', $user->id)->count();
        if ($acted) {
            $usage['audit_logs'] = $acted;
        }
        $employee = DB::table('employees')->where('user_id', $user->id)->first();
        if ($employee) {
            $usage += $this->usage('employees', $employee->id, ['employee_branches']);   // pay profiles, reports, future HR data
        }
        if ($usage) {
            $this->refuse('account', $usage);
        }

        DB::transaction(function () use ($user, $employee) {
            $snap = ['username' => $user->username, 'name' => $user->name];
            $uuid = $user->uuid;
            foreach (['user_role_assignments', 'user_company_assignments', 'user_branch_assignments', 'user_permission_overrides', 'user_preferences'] as $t) {
                DB::table($t)->where('user_id', $user->id)->delete();
            }
            if ($employee) {
                DB::table('employee_branches')->where('employee_id', $employee->id)->delete();
                DB::table('employees')->where('id', $employee->id)->delete();
            }
            DB::table('assignment_history')->where('user_id', $user->id)->delete();
            DB::table('login_events')->where('user_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            $user->forceDelete();
            $this->done('user.deleted', 'user', $uuid, $snap);
        });
    }
}
