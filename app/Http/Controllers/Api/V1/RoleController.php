<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\UserRoleAssignment;
use App\Services\AuditLogger;
use App\Services\UserAccess;
use App\Support\Access\AccessService;
use App\Support\PeoplePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    use GuardsScope;

    public function __construct(private UserAccess $guard, private AccessService $access, private AuditLogger $audit) {}

    private function role(string $id): Role
    {
        $r = AccessService::runAsSystem(fn () => Role::query()->where('organization_id', $this->guard->actor()->organization_id)->find($id));
        if (! $r) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }

        return $r;
    }

    public function permissions(): JsonResponse
    {
        $rows = Permission::query()->orderBy('module_key')->orderBy('key')->get();

        return response()->json(['data' => $rows->map(fn ($p) => [
            'key' => $p->key, 'group' => $p->module_key, 'name' => $p->name, 'is_sensitive' => (bool) $p->is_sensitive, 'status' => $p->status,
        ])->all()]);
    }

    public function index(): JsonResponse
    {
        $roles = Role::query()->where('organization_id', $this->guard->actor()->organization_id)->withCount(['permissions'])->orderByDesc('is_system')->orderBy('name')->get();
        $users = UserRoleAssignment::query()->select('role_id', DB::raw('count(distinct user_id) as c'))->groupBy('role_id')->pluck('c', 'role_id');
        foreach ($roles as $r) {
            $r->users_count = (int) ($users[$r->id] ?? 0);
        }

        return response()->json(['data' => $roles->map(fn ($r) => PeoplePresenter::role($r))->all()]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => PeoplePresenter::role($this->role($id), true)]);
    }

    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:80'], 'name_bn' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'], 'scope_limit' => ['sometimes', 'in:branch,company,group'],
            'permissions' => ['sometimes', 'array'], 'permissions.*' => ['string'],
        ]);
    }

    /** Only permissions the actor holds anywhere and that are implemented may go into a role. */
    private function assertPermissions(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        $rows = Permission::query()->whereIn('key', $keys)->get();
        if ($rows->count() !== count($keys)) {
            $this->invalid('unknown_permission', 'One of the permissions does not exist.');
        }
        if ($rows->contains('status', 'planned')) {
            $this->invalid('planned_permission', 'Planned permissions cannot be added until their module is built.');
        }
        foreach ($keys as $k) {
            if (! str_starts_with($k, 'dashboard.') && ! $this->access->hasAnywhere($k)) {
                $this->invalid('privilege_escalation', 'You cannot put a permission you do not hold into a role.', 403);
            }
        }

        return $rows->pluck('id')->all();
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, true);
        $ids = $this->assertPermissions($d['permissions'] ?? []);
        $actor = $this->guard->actor();
        $key = 'custom_'.Str::slug($d['name'], '_');
        if (Role::query()->where('organization_id', $actor->organization_id)->where('key', $key)->exists()) {
            $this->invalid('duplicate_role', 'A role with this name already exists.');
        }
        $role = DB::transaction(function () use ($d, $ids, $actor, $key) {
            $r = Role::query()->create(['organization_id' => $actor->organization_id, 'key' => $key, 'name' => $d['name'], 'name_bn' => $d['name_bn'] ?? null,
                'description' => $d['description'] ?? null, 'is_system' => false, 'status' => 'active', 'scope_limit' => $d['scope_limit'] ?? 'company', 'is_protected' => false]);
            $r->permissions()->sync($ids);
            $this->audit->record('role.created', ['subject_type' => 'role', 'subject_id' => $r->id, 'new' => ['key' => $key, 'permissions' => count($ids)]]);

            return $r;
        });

        return response()->json(['data' => PeoplePresenter::role($role, true)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $role = $this->role($id);
        if ($role->is_protected) {
            throw new RuleViolation('protected_role', 'This role is protected and cannot be edited.', 403);
        }
        if ($role->is_system && $request->has('permissions') && ! $this->guard->isCeo($this->guard->actor())) {
            throw new RuleViolation('protected_role', 'Only the CEO can change the permissions of a built-in role.', 403);
        }
        $d = $this->validated($request, false);
        $ids = array_key_exists('permissions', $d) ? $this->assertPermissions($d['permissions']) : null;
        DB::transaction(function () use ($role, $d, $ids) {
            $before = $role->permissions()->pluck('permissions.key')->all();
            $role->fill(array_intersect_key($d, array_flip(['name', 'name_bn', 'description', 'scope_limit'])))->save();
            if ($ids !== null) {
                $role->permissions()->sync($ids);
                $after = $role->permissions()->pluck('permissions.key')->all();
                // Everyone holding the role is re-evaluated at their next request.
                $users = UserRoleAssignment::query()->where('role_id', $role->id)->pluck('user_id');
                if (config('session.driver') === 'database') {
                    DB::table('sessions')->whereIn('user_id', $users)->delete();
                }
                $this->audit->record('role.permissions_changed', ['subject_type' => 'role', 'subject_id' => $role->id, 'old' => ['removed' => array_values(array_diff($before, $after))], 'new' => ['added' => array_values(array_diff($after, $before))]]);
            }
            $this->access->forget();
        });

        return response()->json(['data' => PeoplePresenter::role($role->refresh(), true)]);
    }

    public function duplicate(Request $request, string $id): JsonResponse
    {
        $src = $this->role($id);
        $d = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $keys = $src->permissions()->pluck('permissions.key')->all();
        // Copy only what the actor could assign themselves.
        $keys = array_values(array_filter($keys, fn ($k) => str_starts_with($k, 'dashboard.') || $this->access->hasAnywhere($k)));
        $request->merge(['name' => $d['name'], 'permissions' => $keys, 'scope_limit' => $src->scope_limit === 'group' ? 'company' : $src->scope_limit, 'description' => $src->description]);

        return $this->store($request);
    }

    public function archive(string $id): JsonResponse
    {
        $role = $this->role($id);
        if ($role->is_protected || $role->is_system) {
            throw new RuleViolation('protected_role', 'Built-in roles cannot be archived.', 403);
        }
        if (UserRoleAssignment::query()->where('role_id', $role->id)->exists()) {
            throw new RuleViolation('role_in_use', 'This role is still assigned to people. Move them to another role first.');
        }
        $role->forceFill(['status' => 'archived'])->save();
        $this->audit->record('role.archived', ['subject_type' => 'role', 'subject_id' => $role->id]);

        return response()->json(['data' => PeoplePresenter::role($role)]);
    }

    public function restore(string $id): JsonResponse
    {
        $role = $this->role($id);
        $role->forceFill(['status' => 'active'])->save();
        $this->audit->record('role.restored', ['subject_type' => 'role', 'subject_id' => $role->id]);

        return response()->json(['data' => PeoplePresenter::role($role)]);
    }
}
