<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CodeGenerator;
use App\Services\CompanyModuleService;
use App\Services\SettingsResolver;
use App\Support\Presenter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CompanyController extends Controller
{
    use GuardsScope;

    private const SORTS = ['name', 'code', 'status', 'created_at', 'business_type'];

    public function __construct(
        private AuditLogger $audit,
        private CodeGenerator $codes,
        private CompanyModuleService $modules,
        private SettingsResolver $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived', 'all'])],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        ['page' => $page, 'per' => $per] = $this->paging($request);

        $base = Company::query();
        $summary = [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('status', 'active')->count(),
            'inactive' => (clone $base)->where('status', 'inactive')->count(),
            'archived' => (clone $base)->where('status', 'archived')->count(),
        ];

        $status = $request->query('status');
        $query = Company::query()->with('businessType')
            ->withCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')])
            ->when($status === 'all', fn ($q) => $q)
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! $status, fn ($q) => $q->where('status', '!=', 'archived'))
            ->when($request->query('business_type'), fn ($q, $code) => $q->whereHas('businessType', fn ($t) => $t->where('code', $code)))
            ->when(trim((string) $request->query('q')) !== '', function ($q) use ($request) {
                $like = $this->like(trim((string) $request->query('q')));
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('name_bn', 'like', $like)
                    ->orWhere('code', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like));
            });

        $dir = $request->query('dir', 'asc') === 'desc' ? 'desc' : 'asc';
        $sort = $request->query('sort', 'name');
        if ($sort === 'business_type') {
            $query->orderBy(BusinessType::query()->select('name')->whereColumn('business_types.id', 'companies.business_type_id'), $dir);
        } elseif ($sort === 'name') {
            $query->orderByRaw('LOWER(companies.name) '.$dir);
        } else {
            $query->orderBy($sort, $dir);
        }
        $query->orderBy('id');

        $result = $query->paginate($per, ['*'], 'page', $page);

        return response()->json([
            'data' => collect($result->items())->map(fn (Company $c) => Presenter::company($c))->values(),
            'meta' => Presenter::meta($result),
            'summary' => $summary,
        ]);
    }

    public function show(Company $company): JsonResponse
    {
        $company->load('businessType')->loadCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')]);

        return response()->json(['data' => $this->detail($company)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeGroup('organization.company.create');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'business_type' => ['required', 'string', Rule::exists('business_types', 'code')->where('status', 'active')],
            'description' => ['nullable', 'string', 'max:2000'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{5,40}$/'],
            'whatsapp' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{5,40}$/'],
            'website' => ['nullable', 'url:http,https', 'max:190'],
            'address' => ['nullable', 'string', 'max:500'],
            'established_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['nullable', 'timezone:all'],
            'preferred_locale' => ['nullable', Rule::in(config('lsit.locales'))],
            'expense_threshold_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'initial_branch' => ['nullable', 'array'],
            'initial_branch.name' => ['required_with:initial_branch.code,initial_branch.address,initial_branch.name_bn', 'nullable', 'string', 'max:150'],
            'initial_branch.name_bn' => ['nullable', 'string', 'max:150'],
            'initial_branch.code' => ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$/'],
            'initial_branch.address' => ['nullable', 'string', 'max:500'],
            'modules' => ['nullable', 'array'],
            'modules.keys' => ['nullable', 'array'],
            'modules.keys.*' => ['string', 'exists:modules,key'],
        ]);
        $data = $this->clean($data);
        $this->assertUniqueName($data['name']);

        $company = null;
        try {
            DB::transaction(function () use ($data, $request, &$company) {
                $type = BusinessType::query()->where('code', $data['business_type'])->firstOrFail();
                $actor = $request->user()->id;
                $company = Company::query()->create([
                    'organization_id' => Organization::query()->value('id'),
                    'business_type_id' => $type->id,
                    'code' => $this->codes->companyCode($data['name']),
                    'name' => $data['name'], 'name_bn' => $data['name_bn'] ?? null,
                    'description' => $data['description'] ?? null, 'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null, 'whatsapp' => $data['whatsapp'] ?? null,
                    'website' => $data['website'] ?? null, 'address' => $data['address'] ?? null,
                    'established_on' => $data['established_on'] ?? null,
                    'functional_currency' => $data['currency'] ?? config('lsit.default_currency'),
                    'timezone' => $data['timezone'] ?? config('lsit.business_timezone'),
                    'preferred_locale' => $data['preferred_locale'] ?? null,
                    'status' => 'active', 'created_by' => $actor, 'updated_by' => $actor,
                ]);

                if (array_key_exists('expense_threshold_minor', $data)) {
                    $this->settings->setOverride('company', $company->id, $data['expense_threshold_minor'], $actor);
                }

                $branch = null;
                if (! empty($data['initial_branch']['name'])) {
                    $b = $data['initial_branch'];
                    $branch = Branch::query()->create([
                        'company_id' => $company->id,
                        'code' => strtoupper($b['code'] ?? '') ?: $this->codes->branchCode($company->id, $b['name']),
                        'name' => $b['name'], 'name_bn' => $b['name_bn'] ?? null, 'address' => $b['address'] ?? null,
                        'branch_type' => 'operational_unit', 'is_primary_unit' => true, 'status' => 'active',
                        'created_by' => $actor, 'updated_by' => $actor,
                    ]);
                }

                if (isset($data['modules']['keys'])) {
                    $this->modules->applyTemplate($company, BusinessType::query()->make(['default_modules' => []]), $actor);
                    $this->modules->apply($company, array_fill_keys($data['modules']['keys'], true), $actor);
                } else {
                    $this->modules->applyTemplate($company, $type, $actor);
                }

                $this->audit->record('company.created', [
                    'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid,
                    'new' => collect($data)->except(['initial_branch', 'modules'])->all() + ['code' => $company->code],
                ]);
                if ($branch) {
                    $this->audit->record('branch.created', [
                        'company_id' => $company->id, 'branch_id' => $branch->id, 'subject_type' => 'branch', 'subject_id' => $branch->uuid,
                        'new' => ['code' => $branch->code, 'name' => $branch->name, 'is_primary_unit' => true],
                    ]);
                }
            });
        } catch (QueryException $e) {
            if ($e->getCode() !== '23000' && $e->getCode() !== 23000) {
                throw $e;
            }
            // Concurrent duplicate (code or branch code unique index): same answer as validation.
            $this->invalid('duplicate', 'A company with these details already exists.');
        }

        $company->load('businessType')->loadCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')]);

        return response()->json(['data' => $this->detail($company)], 201);
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company.update', $company);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'business_type' => ['sometimes', 'required', 'string', 'exists:business_types,code'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{5,40}$/'],
            'whatsapp' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{5,40}$/'],
            'website' => ['sometimes', 'nullable', 'url:http,https', 'max:190'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'established_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'code' => ['prohibited'], 'status' => ['prohibited'], 'organization_id' => ['prohibited'],
        ]);
        $data = $this->clean($data);

        if (isset($data['name'])) {
            $this->assertUniqueName($data['name'], $company->id);
        }
        $attrs = collect($data)->except('business_type')->all();
        if (isset($data['business_type'])) {
            $type = BusinessType::query()->where('code', $data['business_type'])->firstOrFail();
            if ($type->id !== $company->business_type_id && $type->status !== 'active') {
                $this->invalid('type_archived', 'This business type is archived and cannot be assigned.');
            }
            $attrs['business_type_id'] = $type->id;
        }

        $before = $company->only(array_keys($attrs));
        $company->fill($attrs + ['updated_by' => $request->user()->id]);
        $changed = $company->getDirty();
        unset($changed['updated_by']);
        if ($changed) {
            $company->save();
            [$old, $new] = $this->diff($before, $company->only(array_keys($attrs)));
            $this->audit->record('company.updated', [
                'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid, 'old' => $old, 'new' => $new,
            ]);
        }

        $company->load('businessType')->loadCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')]);

        return response()->json(['data' => $this->detail($company)]);
    }

    public function activate(Request $request, Company $company): JsonResponse
    {
        return $this->transition($request, $company, ['inactive'], 'active', 'company.activated');
    }

    public function deactivate(Request $request, Company $company): JsonResponse
    {
        return $this->transition($request, $company, ['active'], 'inactive', 'company.deactivated');
    }

    public function archive(Request $request, Company $company): JsonResponse
    {
        return $this->transition($request, $company, ['active', 'inactive'], 'archived', 'company.archived');
    }

    public function restore(Request $request, Company $company): JsonResponse
    {
        return $this->transition($request, $company, ['archived'], 'active', 'company.restored');
    }

    public function logo(Company $company)
    {
        if (! $company->logo_path || ! Storage::disk('local')->exists($company->logo_path)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($company->logo_path, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return response()->file(Storage::disk('local')->path($company->logo_path), [
            'Content-Type' => $mime, 'Content-Disposition' => 'inline; filename="logo"', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadLogo(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company.update', $company);
        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:1024', 'dimensions:max_width=4000,max_height=4000,min_width=32,min_height=32'],
        ]);
        $file = $request->file('logo');
        $info = @getimagesize($file->getRealPath());
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if (! $ext) {
            $this->invalid('invalid_image', 'The file is not a valid PNG, JPG or WebP image.');
        }

        // Random server-side name and extension from the detected content; the client file name is never used.
        $path = $file->storeAs('company-logos', $company->uuid.'-'.bin2hex(random_bytes(6)).'.'.$ext, 'local');
        $old = $company->logo_path;
        $company->forceFill(['logo_path' => $path, 'updated_by' => $request->user()->id])->save();
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }
        $this->audit->record('company.logo_updated', [
            'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid, 'new' => ['logo' => 'uploaded'],
        ]);

        return response()->json(['data' => Presenter::company($company->load('businessType'))]);
    }

    public function removeLogo(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company.update', $company);
        if ($company->logo_path) {
            Storage::disk('local')->delete($company->logo_path);
            $company->forceFill(['logo_path' => null, 'updated_by' => $request->user()->id])->save();
            $this->audit->record('company.logo_updated', [
                'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid, 'new' => ['logo' => 'removed'],
            ]);
        }

        return response()->json(['data' => Presenter::company($company->load('businessType'))]);
    }

    public function activity(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.activity.view', $company);
        ['page' => $page, 'per' => $per] = $this->paging($request, 20);

        $result = AuditLog::query()->where('company_id', $company->id)->orderByDesc('id')->paginate($per, ['*'], 'page', $page);
        $actors = User::withTrashed()->whereIn('id', collect($result->items())->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return response()->json([
            'data' => collect($result->items())->map(fn (AuditLog $l) => [
                'id' => $l->id, 'occurred_at' => $l->occurred_at->utc()->toIso8601String(), 'action' => $l->action,
                'actor' => $l->actor_user_id ? ($actors[$l->actor_user_id] ?? null) : null,
                'subject_type' => $l->subject_type, 'subject_id' => $l->subject_id,
                'old_values' => $l->old_values, 'new_values' => $l->new_values,
            ])->values(),
            'meta' => Presenter::meta($result),
        ]);
    }

    /** @param array<int,string> $from */
    public function destroy(Request $request, Company $company): JsonResponse
    {
        $this->authorizeCompany('organization.company.delete', $company);
        app(\App\Services\SafeDelete::class)->company($company);

        return response()->json(['deleted' => true]);
    }

    private function transition(Request $request, Company $company, array $from, string $to, string $action): JsonResponse
    {
        $this->authorizeCompany('organization.company.archive', $company);
        if (! in_array($company->status, $from, true)) {
            $this->invalid('invalid_transition', "A {$company->status} company cannot be changed this way.");
        }
        $old = $company->status;
        $company->forceFill(['status' => $to, 'updated_by' => $request->user()->id])->save();
        $this->audit->record($action, [
            'company_id' => $company->id, 'subject_type' => 'company', 'subject_id' => $company->uuid,
            'old' => ['status' => $old], 'new' => ['status' => $to],
        ]);
        $company->load('businessType')->loadCount(['branches as branches_count' => fn ($q) => $q->where('status', '!=', 'archived')]);

        return response()->json(['data' => $this->detail($company)]);
    }

    private function detail(Company $company): array
    {
        $access = app(\App\Support\Access\AccessService::class);
        $row = Presenter::company($company, true);

        // Real assignments only: users holding a role scoped to this company or one of its branches.
        $row['assigned_users_count'] = DB::table('user_role_assignments as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.company_id', $company->id)->whereNull('u.deleted_at')->distinct()->count('a.user_id');
        $modules = CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->where('is_enabled', true)
            ->join('modules', 'modules.id', '=', 'company_modules.module_id');
        $row['enabled_modules_count'] = (clone $modules)->count();
        $row['operational_modules_count'] = (clone $modules)->where('modules.status', 'implemented')->count();
        $row['threshold'] = $this->settings->threshold($company);

        $row['abilities'] = [
            'update' => $access->can('organization.company.update', $company->id),
            'archive' => $access->can('organization.company.archive', $company->id),
            'manage_branches' => $access->can('organization.branch.create', $company->id),
            'manage_modules' => $access->can('organization.company_module.manage', $company->id),
            'manage_settings' => $access->can('organization.company_settings.manage', $company->id),
            'view_activity' => $access->can('organization.activity.view', $company->id),
        ];
        $row['recent_activity'] = $row['abilities']['view_activity']
            ? AuditLog::query()->where('company_id', $company->id)->orderByDesc('id')->limit(5)->get()
                ->map(fn (AuditLog $l) => ['id' => $l->id, 'action' => $l->action, 'occurred_at' => $l->occurred_at->utc()->toIso8601String()])->all()
            : [];

        return $row;
    }

    private function assertUniqueName(string $name, ?int $ignoreId = null): void
    {
        $exists = Company::withoutGlobalScopes()->withTrashed()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => ['A company with this name already exists.']]);
        }
    }

    /** Trim strings and turn empty strings into null so optional fields stay truly empty. */
    private function clean(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($v)) {
                $v = trim($v);
                $data[$k] = $v === '' ? null : $v;
            } elseif (is_array($v) && $k === 'initial_branch') {
                foreach ($v as $kk => $vv) {
                    $v[$kk] = is_string($vv) && trim($vv) === '' ? null : (is_string($vv) ? trim($vv) : $vv);
                }
                $data[$k] = $v;
            }
        }
        if (isset($data['initial_branch']) && empty($data['initial_branch']['name'])) {
            unset($data['initial_branch']);
        }

        return $data;
    }
}
