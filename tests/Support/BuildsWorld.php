<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\AssignmentService;
use App\Services\SetupService;
use App\Support\Access\AccessService;
use Illuminate\Support\Facades\Hash;

/** Test helpers: seeds the catalogue and makes users with explicit scopes. */
trait BuildsWorld
{
    public const PASSWORD = 'Correct-Horse-9-Battery';

    protected function seedWorld(): void
    {
        app(SetupService::class)->run();
        app(AccessService::class)->forget();
    }

    protected function company(string $code): Company
    {
        return AccessService::runAsSystem(fn () => Company::query()->where('code', $code)->firstOrFail());
    }

    protected function branch(string $code): Branch
    {
        return AccessService::runAsSystem(fn () => Branch::query()->where('code', $code)->firstOrFail());
    }

    protected function role(string $key): Role
    {
        return AccessService::runAsSystem(fn () => Role::query()->where('key', $key)->firstOrFail());
    }

    protected function makeUser(string $email, string $roleKey, string $scope = AccessService::GROUP, ?Company $company = null, ?Branch $branch = null, bool $active = true): User
    {
        $user = AccessService::runAsSystem(function () use ($email, $active) {
            $org = Organization::query()->firstOrFail();

            return User::query()->create([
                'organization_id' => $org->id, 'name' => 'Test '.$email, 'email' => $email,
                'password' => self::PASSWORD, 'is_active' => $active,
            ]);
        });
        app(AssignmentService::class)->grant($user, $this->role($roleKey), $scope, $company, $branch);
        app(AccessService::class)->forget();

        return $user;
    }
}
