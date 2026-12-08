<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Grants a role at a scope and keeps the work-membership tables consistent. */
class AssignmentService
{
    public function grant(User $user, Role $role, string $scope, ?Company $company = null, ?Branch $branch = null, ?User $by = null): UserRoleAssignment
    {
        return AccessService::runAsSystem(fn () => DB::transaction(function () use ($user, $role, $scope, $company, $branch, $by) {
            if ($scope === AccessService::GROUP) {
                $company = $branch = null;
                $key = 'g';
            } elseif ($scope === AccessService::COMPANY) {
                if (! $company) {
                    throw new InvalidArgumentException('Company scope needs a company.');
                }
                $branch = null;
                $key = 'c:'.$company->id;
            } elseif ($scope === AccessService::BRANCH) {
                if (! $branch) {
                    throw new InvalidArgumentException('Branch scope needs a branch.');
                }
                $company = Company::query()->findOrFail($branch->company_id);
                $key = 'b:'.$branch->id;
            } else {
                throw new InvalidArgumentException('Unknown scope.');
            }
            if ($role->organization_id !== $user->organization_id) {
                throw new InvalidArgumentException('Role and user belong to different organizations.');
            }

            $assignment = UserRoleAssignment::query()->firstOrCreate(
                ['user_id' => $user->id, 'role_id' => $role->id, 'scope_key' => $key],
                ['scope_type' => $scope, 'company_id' => $company?->id, 'branch_id' => $branch?->id, 'granted_by' => $by?->id]
            );

            if ($company && $scope === AccessService::COMPANY) {
                DB::table('user_company_assignments')->updateOrInsert(
                    ['user_id' => $user->id, 'company_id' => $company->id],
                    ['is_primary' => $user->home_company_id === $company->id, 'created_at' => now(), 'updated_at' => now()]
                );
            }
            if ($branch) {
                DB::table('user_branch_assignments')->updateOrInsert(
                    ['user_id' => $user->id, 'branch_id' => $branch->id],
                    ['company_id' => $branch->company_id, 'created_at' => now(), 'updated_at' => now()]
                );
            }

            app(AccessService::class)->forget();

            return $assignment;
        }));
    }
}
