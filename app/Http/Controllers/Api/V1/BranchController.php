<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Services\AuditLogger;
use App\Services\CodeGenerator;
use App\Services\SettingsResolver;
use App\Support\Access\AccessService;
use App\Support\Presenter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BranchController extends Controller
{
    use GuardsScope;

    private const SORTS = ['name', 'code', 'status', 'branch_type', 'created_at', 'company'];

    public function __construct(private AuditLogger $audit, private CodeGenerator $codes, private SettingsResolver $settings) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived', 'all'])],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'company' => ['nullable', 'string', 'size:26'],
        ]);
        ['page' => $page, 'per' => $per] = $this->paging($request);

        $companyId = null;
        if ($request->query('company')) {
            // Scoped lookup: a company the user cannot see is "not found", never an empty-looking success.
            $companyId = Company::query()->where('uuid', $request->query('company'))->firstOrFail()->id;
        }

        $scoped = fn () => Branch::query()->when($companyId, fn ($q) => $q->where('company_id', $companyId));
        $summary = [
            'total' => $scoped()->count(),
            'active' => $scoped()->where('status', 'active')->count(),
            'inactive' => $scoped()->where('status', 'inactive')->count(),
            'archived' => $scoped()->where('status', 'archived')->count(),
        ];

        $status = $request->query('status');
        $query = $scoped()->with('company:id,uuid,code,name,name_bn,status')
            ->when($status && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! $status, fn ($q) => $q->where('status', '!=', 'archived'))
            ->when(trim((string) $request->query('q')) !== '', function ($q) use ($request) {
                $like = $this->like(trim((string) $request->query('q')));
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('name_bn', 'like', $like)
                    ->orWhere('code', 'like', $like)->orWhere('address', 'like', $like));
            });

        $dir = $request->query('dir', 'asc') === 'desc' ? 'desc' : 'asc';
        $sort = $request->query('sort', 'name');
        if ($sort === 'company') {
            $query->orderBy(Company::withoutGlobalScopes()->select('name')->whereColumn('companies.id', 'branches.company_id'), $dir);
        } elseif ($sort === 'name') {
            $query->orderByRaw('LOWER(branches.name) '.$dir);
        } else {
            $query->orderBy($sort, $dir);
        }
        $result = $query->orderBy('id')->paginate($per, ['*'], 'page', $page);

        return response()->json([
            'data' => collect($result->items())->map(fn (Branch $b) => Presenter::branch($b))->values(),
            'meta' => Presenter::meta($result),
            'summary' => $summary,
        ]);
    }

    public function show(Branch $branch): JsonResponse
    {
        return response()->json(['data' => $this->detail($branch)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'string', 'size:26'],
            ...$this->rules(false),
        ]);
        $company = Company::query()->where('uuid', $data['company_id'])->firstOrFail();
        $this->authorizeCompany('organization.branch.create', $company);
        if (! $company->acceptsOperations()) {
            $this->invalid('company_not_active', 'New branches can only be added to an active company.');
        }
        $data = $this->clean($data);
        $this->assertUniqueName($company->id, $data['name']);

        $code = isset($data['code']) ? strtoupper($data['code']) : $this->codes->branchCode($company->id, $data['name']);
        if (Branch::withoutGlobalScopes()->withTrashed()->where(['company_id' => $company->id, 'code' => $code])->exists()) {
            throw ValidationException::withMessages(['code' => ['This branch code is already used in this company.']]);
        }
        $this->guardThreshold($company, $data);

        $branch = null;
        try {
            DB::transaction(function () use ($data, $company, $code, $request, &$branch) {
                $actor = $request->user()->id;
                if (! empty($data['is_primary_unit'])) {
                    $this->demoteOthers($company, null);
                }
                $branch = Branch::query()->create([
                    'company_id' => $company->id, 'code' => $code, 'name' => $data['name'], 'name_bn' => $data['name_bn'] ?? null,
                    'branch_type' => $data['branch_type'] ?? 'branch_office', 'address' => $data['address'] ?? null,
                    'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null, 'opened_on' => $data['opened_on'] ?? null,
                    'is_primary_unit' => (bool) ($data['is_primary_unit'] ?? false), 'status' => 'active',
                    'created_by' => $actor, 'updated_by' => $actor,
                ]);
                if (array_key_exists('expense_threshold_minor', $data)) {
                    $this->settings->setOverride('branch', $branch->id, $data['expense_threshold_minor'], $actor);
                }
                $this->audit->record('branch.created', [
                    'company_id' => $company->id, 'branch_id' => $branch->id, 'subject_type' => 'branch', 'subject_id' => $branch->uuid,
                    'new' => collect($data)->except('company_id')->all() + ['code' => $code],
                ]);
            });
        } catch (QueryException $e) {
            if ($e->getCode() !== '23000' && $e->getCode() !== 23000) {
                throw $e;
            }
            $this->invalid('duplicate', 'A branch with this code already exists in this company.');
        }

        return response()->json(['data' => $this->detail($branch->load('company:id,uuid,code,name,name_bn,status'))], 201);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $this->authorizeBranch('organization.branch.update', $branch);
        $data = $request->validate([
            'company_id' => ['prohibited'], 'code' => ['prohibited'], 'status' => ['prohibited'],
            ...$this->rules(true),
        ]);
        $data = $this->clean($data);
        if (isset($data['name'])) {
            $this->assertUniqueName($branch->company_id, $data['name'], $branch->id);
        }
        $company = Company::withoutGlobalScopes()->findOrFail($branch->company_id);
        $this->guardThreshold($company, $data, $branch);

        DB::transaction(function () use ($data, $branch, $company, $request) {
            $actor = $request->user()->id;
            $attrs = collect($data)->except('expense_threshold_minor')->all();
            $before = $branch->only(array_keys($attrs));

            if (($attrs['is_primary_unit'] ?? false) && ! $branch->is_primary_unit) {
                $this->demoteOthers($company, $branch->id);
            }
            if (($attrs['is_primary_unit'] ?? false) && $branch->status !== 'active') {
                $this->invalid('branch_not_active', 'Only an active branch can be the primary operating unit.');
            }
            $branch->fill($attrs + ['updated_by' => $actor]);
            $changed = $branch->getDirty();
            unset($changed['updated_by']);
            if ($changed) {
                $branch->save();
                [$old, $new] = $this->diff($before, $branch->only(array_keys($attrs)));
                $this->audit->record('branch.updated', [
                    'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'subject_type' => 'branch', 'subject_id' => $branch->uuid,
                    'old' => $old, 'new' => $new,
                ]);
            }
            if (array_key_exists('expense_threshold_minor', $data)) {
                [$oldT, $newT] = $this->settings->setOverride('branch', $branch->id, $data['expense_threshold_minor'], $actor);
                if ($oldT !== $newT) {
                    $this->audit->record('branch.expense_threshold_changed', [
                        'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'subject_type' => 'branch', 'subject_id' => $branch->uuid,
                        'old' => ['amount_minor' => $oldT], 'new' => ['amount_minor' => $newT],
                    ]);
                }
            }
        });

        return response()->json(['data' => $this->detail($branch->refresh()->load('company:id,uuid,code,name,name_bn,status'))]);
    }

    public function activate(Request $request, Branch $branch): JsonResponse
    {
        return $this->transition($request, $branch, ['inactive'], 'active', 'branch.activated');
    }

    public function deactivate(Request $request, Branch $branch): JsonResponse
    {
        return $this->transition($request, $branch, ['active'], 'inactive', 'branch.deactivated');
    }

    public function archive(Request $request, Branch $branch): JsonResponse
    {
        return $this->transition($request, $branch, ['active', 'inactive'], 'archived', 'branch.archived');
    }

    public function restore(Request $request, Branch $branch): JsonResponse
    {
        return $this->transition($request, $branch, ['archived'], 'active', 'branch.restored');
    }

    public function destroy(Request $request, Branch $branch): JsonResponse
    {
        $this->authorizeBranch('organization.branch.delete', $branch);
        app(\App\Services\SafeDelete::class)->branch($branch);

        return response()->json(['deleted' => true]);
    }

    /** @return array<string,array<int,mixed>> */
    private function rules(bool $partial): array
    {
        $s = $partial ? ['sometimes'] : [];

        return [
            'name' => [...$s, 'required', 'string', 'max:150'],
            'name_bn' => [...$s, 'nullable', 'string', 'max:150'],
            'code' => $partial ? ['prohibited'] : ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$/'],
            'branch_type' => [...$s, 'nullable', Rule::in(Branch::TYPES)],
            'address' => [...$s, 'nullable', 'string', 'max:500'],
            'phone' => [...$s, 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{5,40}$/'],
            'email' => [...$s, 'nullable', 'email:rfc', 'max:190'],
            'opened_on' => [...$s, 'nullable', 'date_format:Y-m-d'],
            'is_primary_unit' => [...$s, 'boolean'],
            'expense_threshold_minor' => [...$s, 'nullable', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }

    /** Changing an approval threshold needs the dedicated settings permission, not just branch edit. */
    private function guardThreshold(Company $company, array $data, ?Branch $branch = null): void
    {
        if (! array_key_exists('expense_threshold_minor', $data)) {
            return;
        }
        $current = $branch ? $this->settings->own('branch', $branch->id) : null;
        if ($current !== $data['expense_threshold_minor'] && ! app(AccessService::class)->can('organization.company_settings.manage', $company->id)) {
            $this->deny('Changing an expense approval threshold needs the company settings permission.');
        }
    }

    private function demoteOthers(Company $company, ?int $exceptId): void
    {
        $others = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('is_primary_unit', true)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->get();
        foreach ($others as $other) {
            $other->forceFill(['is_primary_unit' => false])->save();
            $this->audit->record('branch.updated', [
                'company_id' => $company->id, 'branch_id' => $other->id, 'subject_type' => 'branch', 'subject_id' => $other->uuid,
                'old' => ['is_primary_unit' => true], 'new' => ['is_primary_unit' => false],
            ]);
        }
    }

    private function assertUniqueName(int $companyId, string $name, ?int $ignoreId = null): void
    {
        $exists = Branch::withoutGlobalScopes()->withTrashed()->where('company_id', $companyId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => ['A branch with this name already exists in this company.']]);
        }
    }

    private function transition(Request $request, Branch $branch, array $from, string $to, string $action): JsonResponse
    {
        $this->authorizeBranch('organization.branch.archive', $branch);
        if (! in_array($branch->status, $from, true)) {
            $this->invalid('invalid_transition', "A {$branch->status} branch cannot be changed this way.");
        }
        if (in_array($to, ['inactive', 'archived'], true) && $branch->is_primary_unit) {
            $this->invalid('primary_unit', 'Choose another primary operating unit before deactivating or archiving this one.');
        }
        if (in_array($to, ['active'], true)) {
            $company = Company::withoutGlobalScopes()->findOrFail($branch->company_id);
            if (! $company->acceptsOperations()) {
                $this->invalid('company_not_active', 'The company must be active first.');
            }
        }
        $old = $branch->status;
        $branch->forceFill(['status' => $to, 'updated_by' => $request->user()->id])->save();
        $this->audit->record($action, [
            'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'subject_type' => 'branch', 'subject_id' => $branch->uuid,
            'old' => ['status' => $old], 'new' => ['status' => $to],
        ]);

        return response()->json(['data' => $this->detail($branch->load('company:id,uuid,code,name,name_bn,status'))]);
    }

    private function detail(Branch $branch): array
    {
        $branch->loadMissing('company:id,uuid,code,name,name_bn,status,functional_currency');
        $company = Company::withoutGlobalScopes()->findOrFail($branch->company_id);
        $access = app(AccessService::class);
        $row = Presenter::branch($branch);
        $row['threshold'] = $this->settings->threshold($company, $branch) + ['override_amount_minor' => $this->settings->own('branch', $branch->id)];
        $row['abilities'] = [
            'update' => $access->can('organization.branch.update', $branch->company_id, $branch->id),
            'archive' => $access->can('organization.branch.archive', $branch->company_id, $branch->id),
        ];

        return $row;
    }

    private function clean(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($v)) {
                $v = trim($v);
                $data[$k] = $v === '' ? null : $v;
            }
        }

        return $data;
    }
}
