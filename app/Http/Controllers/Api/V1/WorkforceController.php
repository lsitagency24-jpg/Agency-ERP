<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Api\V1\Concerns\GuardsScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Services\AuditLogger;
use App\Services\EmployeeService;
use App\Support\Access\AccessService;
use App\Support\PeoplePresenter;
use App\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkforceController extends Controller
{
    use GuardsScope;

    public function __construct(private EmployeeService $employees, private AccessService $access, private AuditLogger $audit) {}

    private function company(?string $uuid): Company
    {
        $c = $uuid ? Company::query()->where('uuid', $uuid)->first() : null;   // company scope applies: unseen companies are not found
        if (! $c) {
            $this->invalid('company_required', 'Choose a company.');
        }

        return $c;
    }

    private function employee(string $id): Employee
    {
        return Employee::query()->with(['department', 'designation', 'company', 'user', 'compensation'])->where('uuid', $id)->firstOr(fn () => throw new RuleViolation('not_found', 'Not found.', 404));
    }

    // ---- employees -----------------------------------------------------------------------------------------
    public function employeesIndex(Request $request): JsonResponse
    {
        $p = $this->paging($request);
        $q = Employee::query()->with(['department', 'designation', 'company', 'user']);
        if ($s = trim((string) $request->query('search', ''))) {
            $like = $this->like($s);
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('employee_code', 'like', $like)->orWhere('phone', 'like', $like));
        }
        foreach (['employment_status' => 'status', 'employment_type' => 'type'] as $col => $param) {
            if ($v = $request->query($param)) {
                $q->where($col, $v);
            }
        }
        if ($cid = $request->query('company')) {
            $q->whereHas('company', fn ($c) => $c->where('uuid', $cid));
        }
        if ($did = $request->query('department')) {
            $q->whereHas('department', fn ($c) => $c->where('uuid', $did));
        }
        $page = $q->orderBy('name')->paginate($p['per'], ['*'], 'page', $p['page']);

        return response()->json(['data' => collect($page->items())->map(fn ($e) => PeoplePresenter::employee($e))->all(), 'meta' => Presenter::meta($page)]);
    }

    public function employeesShow(string $id): JsonResponse
    {
        $e = $this->employee($id);
        $comp = $this->access->can('workforce.compensation.view', $e->company_id);

        return response()->json(['data' => PeoplePresenter::employee($e, $comp), 'compensation_visible' => $comp]);
    }

    private function employeeRules(bool $creating): array
    {
        return [
            'company_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{6,30}$/'], 'email' => ['nullable', 'email', 'max:190'],
            'department_id' => ['nullable', 'string', 'size:26'], 'designation_id' => ['nullable', 'string', 'size:26'],
            'reporting_employee_id' => ['nullable', 'string', 'size:26'], 'joining_date' => ['nullable', 'date'],
            'employment_type' => ['sometimes', Rule::in(Employee::TYPES)], 'notes' => ['nullable', 'string', 'max:1000'],
            'branch_ids' => ['sometimes', 'array'], 'branch_ids.*' => ['string', 'size:26'],
        ];
    }

    /** Public ULIDs in, internal ids out; every reference is resolved inside the actor's visible data. */
    private function resolve(array $d): array
    {
        foreach (['department_id' => Department::class, 'designation_id' => Designation::class, 'reporting_employee_id' => Employee::class] as $k => $m) {
            if (array_key_exists($k, $d)) {
                $d[$k] = $d[$k] ? ($m::query()->where('uuid', $d[$k])->value('id') ?? $this->invalid('invalid_reference', 'A selected '.str_replace('_id', '', $k).' was not found.')) : null;
            }
        }
        if (isset($d['branch_ids'])) {
            $d['branch_ids'] = Branch::query()->whereIn('uuid', $d['branch_ids'])->pluck('id')->all();
        }

        return $d;
    }

    public function employeesStore(Request $request): JsonResponse
    {
        $d = $request->validate($this->employeeRules(true));
        $company = $this->company($d['company_id']);
        $e = $this->employees->createFor(null, $company, $this->resolve($d));

        return response()->json(['data' => PeoplePresenter::employee($this->employee($e->uuid))], 201);
    }

    public function employeesUpdate(Request $request, string $id): JsonResponse
    {
        $e = $this->employee($id);
        $d = $request->validate($this->employeeRules(false));

        return response()->json(['data' => PeoplePresenter::employee($this->employee($this->employees->update($e, $this->resolve($d))->uuid))]);
    }

    public function employeesStatus(Request $request, string $id): JsonResponse
    {
        $e = $this->employee($id);
        $d = $request->validate(['status' => ['required', Rule::in(Employee::STATUSES)]]);

        return response()->json(['data' => PeoplePresenter::employee($this->employee($this->employees->setStatus($e, $d['status'])->uuid))]);
    }

    public function compensationStore(Request $request, string $id): JsonResponse
    {
        $e = $this->employee($id);
        $d = $request->validate([
            'salary_type' => ['required', Rule::in(\App\Models\CompensationProfile::TYPES)],
            'monthly_amount_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000'], 'daily_rate_minor' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'commission' => ['nullable', 'array'], 'commission.percent' => ['nullable', 'numeric', 'min:0', 'max:100'], 'commission.basis' => ['nullable', 'string', 'max:80'],
            'effective_from' => ['required', 'date'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $t = $d['salary_type'];
        $need = ['fixed_monthly' => ['monthly_amount_minor'], 'daily_wage' => ['daily_rate_minor'], 'commission' => ['commission'], 'combined' => ['monthly_amount_minor', 'commission']][$t];
        foreach ($need as $k) {
            if (empty($d[$k]) && ($d[$k] ?? null) !== 0) {
                $this->invalid('missing_amount', 'Fill in the amount for this salary type.');
            }
        }
        $this->employees->setCompensation($e, $d);

        return $this->employeesShow($id);
    }

    // ---- departments & designations (same shape) -----------------------------------------------------------
    private function lookupIndex(Request $request, string $model): JsonResponse
    {
        $q = $model::query()->with('company');
        if ($cid = $request->query('company')) {
            $q->whereHas('company', fn ($c) => $c->where('uuid', $cid));
        }
        if (! $request->boolean('include_archived')) {
            $q->where('status', 'active');
        }
        $rows = $q->orderBy('name')->get();
        $counts = [];
        foreach ($rows as $r) {
            $col = $model === Department::class ? 'department_id' : 'designation_id';
            $counts[$r->id] = Employee::query()->where($col, $r->id)->count();
        }

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->uuid, 'name' => $r->name, 'name_bn' => $r->name_bn, 'status' => $r->status, 'employees' => $counts[$r->id] ?? 0,
            'company' => $r->company ? ['id' => $r->company->uuid, 'code' => $r->company->code, 'name' => $r->company->name] : null,
        ])->all()]);
    }

    private function lookupStore(Request $request, string $model, string $perm, string $audit): JsonResponse
    {
        $d = $request->validate(['company_id' => ['required', 'string', 'size:26'], 'name' => ['required', 'string', 'max:100'], 'name_bn' => ['nullable', 'string', 'max:100']]);
        $company = $this->company($d['company_id']);
        if (! $this->access->can($perm, $company->id)) {
            $this->deny();
        }
        if ($model::query()->where('company_id', $company->id)->where('name', $d['name'])->exists()) {
            $this->invalid('duplicate', 'This name already exists in the company.');
        }
        $row = $model::query()->create(['company_id' => $company->id, 'name' => trim($d['name']), 'name_bn' => $d['name_bn'] ?? null, 'status' => 'active']);
        $this->audit->record($audit.'.created', ['company_id' => $company->id, 'subject_type' => $audit, 'subject_id' => $row->uuid, 'new' => ['name' => $row->name]]);

        return response()->json(['data' => ['id' => $row->uuid, 'name' => $row->name, 'name_bn' => $row->name_bn, 'status' => $row->status]], 201);
    }

    private function lookupChange(Request $request, string $model, string $perm, string $audit, string $id, ?string $statusTo): JsonResponse
    {
        $row = $model::query()->where('uuid', $id)->firstOr(fn () => throw new RuleViolation('not_found', 'Not found.', 404));
        if (! $this->access->can($perm, $row->company_id)) {
            $this->deny();
        }
        if ($statusTo === null) {
            $d = $request->validate(['name' => ['sometimes', 'string', 'max:100'], 'name_bn' => ['nullable', 'string', 'max:100']]);
            if (isset($d['name']) && $model::query()->where('company_id', $row->company_id)->where('name', $d['name'])->where('id', '!=', $row->id)->exists()) {
                $this->invalid('duplicate', 'This name already exists in the company.');
            }
            $row->fill($d)->save();
        } else {
            $row->forceFill(['status' => $statusTo])->save();   // archived rows keep their history; employees keep the reference
        }
        $this->audit->record($audit.'.'.($statusTo ?? 'updated'), ['company_id' => $row->company_id, 'subject_type' => $audit, 'subject_id' => $row->uuid]);

        return response()->json(['data' => ['id' => $row->uuid, 'name' => $row->name, 'name_bn' => $row->name_bn, 'status' => $row->status]]);
    }

    private function lookupDestroy(string $model, string $kind, string $id): JsonResponse
    {
        $row = $model::query()->where('uuid', $id)->firstOr(fn () => throw new RuleViolation('not_found', 'Not found.', 404));
        if (! $this->access->can('workforce.lookup.delete', $row->company_id)) {
            $this->deny();
        }
        app(\App\Services\SafeDelete::class)->lookup($row, $kind);

        return response()->json(['deleted' => true]);
    }

    public function departmentsDestroy(string $id): JsonResponse { return $this->lookupDestroy(Department::class, 'department', $id); }
    public function designationsDestroy(string $id): JsonResponse { return $this->lookupDestroy(Designation::class, 'designation', $id); }

    public function departmentsIndex(Request $r): JsonResponse { return $this->lookupIndex($r, Department::class); }
    public function departmentsStore(Request $r): JsonResponse { return $this->lookupStore($r, Department::class, 'workforce.department.manage', 'department'); }
    public function departmentsUpdate(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Department::class, 'workforce.department.manage', 'department', $id, null); }
    public function departmentsArchive(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Department::class, 'workforce.department.manage', 'department', $id, 'archived'); }
    public function departmentsRestore(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Department::class, 'workforce.department.manage', 'department', $id, 'active'); }
    public function designationsIndex(Request $r): JsonResponse { return $this->lookupIndex($r, Designation::class); }
    public function designationsStore(Request $r): JsonResponse { return $this->lookupStore($r, Designation::class, 'workforce.designation.manage', 'designation'); }
    public function designationsUpdate(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Designation::class, 'workforce.designation.manage', 'designation', $id, null); }
    public function designationsArchive(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Designation::class, 'workforce.designation.manage', 'designation', $id, 'archived'); }
    public function designationsRestore(Request $r, string $id): JsonResponse { return $this->lookupChange($r, Designation::class, 'workforce.designation.manage', 'designation', $id, 'active'); }
}
