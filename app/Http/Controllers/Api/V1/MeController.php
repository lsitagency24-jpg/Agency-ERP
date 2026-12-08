<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\UserPreference;
use App\Services\AuditLogger;
use App\Services\NavigationBuilder;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MeController extends Controller
{
    public function __construct(
        private AccessService $access,
        private NavigationBuilder $navigation,
        private AuditLogger $audit,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($request));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['sometimes', 'in:'.implode(',', config('lsit.locales'))],
            'theme' => ['sometimes', 'in:'.implode(',', config('lsit.themes'))],
            'sidebar_collapsed' => ['sometimes', 'boolean'],
        ]);

        $pref = $this->preference($request);
        $old = $pref->only(array_keys($data));
        $pref->fill($data)->save();
        if ($old != $pref->only(array_keys($data))) {
            $this->audit->record('user.preferences_updated', [
                'subject_type' => 'user', 'subject_id' => $request->user()->uuid, 'old' => $old, 'new' => $data,
            ]);
        }

        return response()->json($this->payload($request));
    }

    /** Switch the working company/branch. Only values the user is authorised for are accepted. */
    public function setContext(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'string', 'size:26'],
            'branch_id' => ['nullable', 'string', 'size:26'],
        ]);

        $company = null;
        $branch = null;
        if (! empty($data['company_id'])) {
            $company = Company::query()->where('uuid', $data['company_id'])->first();
            if (! $company) {
                return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
            }
        }
        if (! empty($data['branch_id'])) {
            $branch = Branch::query()->where('uuid', $data['branch_id'])->first();
            if (! $branch || ! $company || $branch->company_id !== $company->id) {
                return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
            }
        }

        $this->preference($request)->fill([
            'current_company_id' => $company?->id,
            'current_branch_id' => $branch?->id,
        ])->save();
        $this->audit->record('user.context_switched', [
            'company_id' => $company?->id, 'branch_id' => $branch?->id,
            'subject_type' => 'user', 'subject_id' => $request->user()->uuid,
        ]);

        return response()->json($this->payload($request));
    }

    private function preference(Request $request): UserPreference
    {
        return UserPreference::query()->firstOrCreate(
            ['user_id' => $request->user()->id],
            ['locale' => 'en', 'theme' => 'light']
        );
    }

    private function payload(Request $request): array
    {
        $user = $request->user();
        $pref = $this->preference($request);

        $companies = Company::query()->with(['branches' => fn ($q) => $q->orderBy('name')])->orderBy('name')->get();
        $company = $companies->firstWhere('id', $pref->current_company_id);
        $branch = $company?->branches->firstWhere('id', $pref->current_branch_id);

        $perms = DB::table('user_role_assignments as a')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.user_id', $user->id)->distinct()->pluck('p.key')->sort()->values();
        $roles = DB::table('user_role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.user_id', $user->id)->select('r.key', 'r.name', 'r.name_bn')->distinct()->get();

        return [
            'user' => ['id' => $user->uuid, 'name' => $user->name, 'email' => $user->email, 'username' => $user->username],
            'roles' => $roles,
            // For showing/hiding controls only. The server re-checks every request.
            'permissions' => $perms,
            'home_path' => $this->access->homePath(),
            'preferences' => [
                'locale' => $pref->locale, 'theme' => $pref->theme, 'sidebar_collapsed' => $pref->sidebar_collapsed,
            ],
            'context' => ['company_id' => $company?->uuid, 'branch_id' => $branch?->uuid],
            'companies' => $companies->map(fn (Company $c) => [
                'id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn,
                'branches' => $c->branches->map(fn (Branch $b) => [
                    'id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn, 'is_primary_unit' => $b->is_primary_unit,
                ])->values(),
            ])->values(),
            'navigation' => $this->navigation->build(),
        ];
    }
}
