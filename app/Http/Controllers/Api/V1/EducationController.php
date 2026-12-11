<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Employee;
use App\Services\Education\EducationDashboard;
use App\Services\Education\EducationService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 10A education workspace API. Route middleware is the first gate; the service re-checks company and branch. */
class EducationController extends Controller
{
    public function __construct(private EducationService $edu, private EducationDashboard $dash, private AccessService $access) {}

    private function find(string $model, string $uuid)
    {
        $m = $model::query()->where('uuid', $uuid)->first();
        if (! $m) {
            throw new RuleViolation('not_found', 'Record not found.', 404);
        }

        return $m;
    }

    private function page(Request $r, $q, callable $map): JsonResponse
    {
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $p = $q->paginate($per, ['*'], 'page', max(1, (int) $r->query('page', 1)));

        return response()->json(['data' => collect($p->items())->map($map)->values(), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $per]]);
    }

    private function like(string $s): string
    {
        return '%'.str_replace(['%', '_'], ['\\%', '\\_'], $s).'%';
    }

    /** Companies where the workspace is on and the user holds any education permission, with what they can do. */
    public function options(): JsonResponse
    {
        $out = [];
        foreach (Company::query()->where('status', '!=', 'archived')->orderBy('name')->get() as $c) {
            // A branch-scoped manager holds the permission on their branch only: list the company with just those branches.
            $viewable = $this->access->branchIds('education.dashboard.view');
            $mine = Branch::withoutGlobalScopes()->where('company_id', $c->id)->where('status', 'active')->when($viewable !== null, fn ($q) => $q->whereIn('id', $viewable ?: [0]))->get();
            $companyWide = $this->access->can('education.dashboard.view', $c->id);
            if (! $this->edu->workspaceEnabled($c) || (! $companyWide && $mine->isEmpty())) {
                continue;
            }
            $out[] = ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn,
                'can_manage_categories' => $this->access->can('education.category.manage', $c->id), 'can_manage_courses' => $this->access->can('education.course.manage', $c->id),
                'can_manage_students' => $this->access->can('education.student.manage', $c->id) || $this->access->branchIds('education.student.manage') !== [],
                'can_manage_batches' => $this->access->can('education.batch.manage', $c->id) || $this->access->branchIds('education.batch.manage') !== [],
                'branches' => ($companyWide ? Branch::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('name')->get() : $mine->sortBy('name'))->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])->values(),
                'categories' => CourseCategory::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('sort_order')->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(),
                'courses' => Course::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'code' => $x->code])->values(),
                'instructors' => $this->access->can('workforce.employee.view', $c->id) ? Employee::query()->where(['company_id' => $c->id, 'employment_status' => 'active'])->orderBy('name')->get()->map(fn ($e) => ['id' => $e->uuid, 'name' => $e->name, 'name_bn' => $e->name_bn])->values() : []];
        }

        return response()->json(['data' => ['companies' => $out, 'days' => EducationService::DAYS]]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $request->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26']]);
        $co = Company::query()->where('uuid', (string) $request->query('company'))->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $b = null;
        if ($request->query('branch')) {
            $b = Branch::query()->where(['uuid' => (string) $request->query('branch'), 'company_id' => $co->id])->first() ?: throw new RuleViolation('not_found', 'Branch not found.', 404);
        }
        // A company-wide view needs the company-level permission; a branch manager may open the dashboard of a branch they manage.
        if ($b !== null && ! $this->access->can('education.dashboard.view', $co->id) && $this->access->can('education.dashboard.view', $co->id, $b->id)) {
            $this->edu->requireWorkspace($co);
            $c = $co;
        } else {
            $c = $this->edu->company((string) $request->query('company'), 'education.dashboard.view');
        }

        return response()->json(['data' => $this->dash->build($c, $b)]);
    }

    // categories
    public function categories(Request $r): JsonResponse
    {
        $q = CourseCategory::query()->orderBy('sort_order')->orderBy('name');
        if ($r->query('company')) {
            $q->where('company_id', Company::query()->where('uuid', (string) $r->query('company'))->value('id') ?: 0);
        }
        if ($s = $r->query('status')) {
            $q->where('status', (string) $s);
        }
        if ($s = trim((string) $r->query('q', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', $this->like($s))->orWhere('name_bn', 'like', $this->like($s))->orWhere('code', 'like', $this->like($s)));
        }

        return $this->page($r, $q, fn ($c) => $this->edu->presentCategory($c) + ['company' => ['id' => Company::query()->find($c->company_id)?->uuid]]);
    }

    public function categoryStore(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'code' => ['nullable', 'string', 'max:40'], 'name' => ['required', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'], 'status' => ['nullable', 'string', 'max:12']]);

        return response()->json(['data' => $this->edu->presentCategory($this->edu->saveCategory($r->user(), $in))], 201);
    }

    public function categoryUpdate(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(['code' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'], 'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'], 'status' => ['nullable', 'string', 'max:12']]);

        return response()->json(['data' => $this->edu->presentCategory($this->edu->saveCategory($r->user(), array_filter($in, fn ($v) => $v !== null), $this->find(CourseCategory::class, $uuid)))]);
    }

    public function categoryStatus(string $uuid, string $to): JsonResponse
    {
        return response()->json(['data' => $this->edu->presentCategory($this->edu->setCategoryStatus($this->find(CourseCategory::class, $uuid), $to === 'archive' ? 'archived' : 'active'))]);
    }

    // courses
    public function courses(Request $r): JsonResponse
    {
        $q = Course::query()->orderBy('name');
        if ($r->query('company')) {
            $q->where('company_id', Company::query()->where('uuid', (string) $r->query('company'))->value('id') ?: 0);
        }
        if ($r->query('category')) {
            $q->where('category_id', CourseCategory::query()->where('uuid', (string) $r->query('category'))->value('id') ?: 0);
        }
        if ($r->query('branch')) {
            $bid = Branch::query()->where('uuid', (string) $r->query('branch'))->value('id') ?: 0;
            $q->where(fn ($w) => $w->where('all_branches', true)->orWhereIn('id', \DB::table('course_branches')->where('branch_id', $bid)->pluck('course_id')));
        }
        if ($s = $r->query('status')) {
            $q->where('status', (string) $s);
        }
        if ($s = trim((string) $r->query('q', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', $this->like($s))->orWhere('name_bn', 'like', $this->like($s))->orWhere('code', 'like', $this->like($s)));
        }

        return $this->page($r, $q, fn ($c) => $this->edu->presentCourse($c));
    }

    public function courseShow(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->edu->presentCourse($this->find(Course::class, $uuid), true)]);
    }

    private const COURSE_RULES = ['code' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:150'], 'name_bn' => ['nullable', 'string', 'max:150'], 'category_id' => ['nullable', 'string', 'size:26'],
        'description' => ['nullable', 'string', 'max:5000'], 'duration_value' => ['nullable', 'string', 'max:6'], 'duration_unit' => ['nullable', 'string', 'max:10'], 'total_classes' => ['nullable', 'string', 'max:6'],
        'fee' => ['nullable', 'string', 'max:20'], 'all_branches' => ['nullable', 'boolean'], 'branches' => ['nullable', 'array', 'max:100'], 'branches.*' => ['string', 'size:26'], 'status' => ['nullable', 'string', 'max:12']];

    public function courseStore(Request $r): JsonResponse
    {
        $in = $r->validate(self::COURSE_RULES + ['company' => ['required', 'string', 'size:26']]);
        $in['name'] = $in['name'] ?? '';

        return response()->json(['data' => $this->edu->presentCourse($this->edu->saveCourse($r->user(), $in), true)], 201);
    }

    public function courseUpdate(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(self::COURSE_RULES);

        return response()->json(['data' => $this->edu->presentCourse($this->edu->saveCourse($r->user(), $in, $this->find(Course::class, $uuid)), true)]);
    }

    public function courseStatus(string $uuid, string $to): JsonResponse
    {
        return response()->json(['data' => $this->edu->presentCourse($this->edu->setCourseStatus($this->find(Course::class, $uuid), $to === 'archive' ? 'archived' : 'active'), true)]);
    }

    // batches
    public function batches(Request $r): JsonResponse
    {
        $q = ClassBatch::query()->orderByDesc('start_date')->orderBy('name');
        foreach (['company' => [Company::class, 'company_id'], 'branch' => [Branch::class, 'branch_id'], 'course' => [Course::class, 'course_id']] as $k => [$m, $col]) {
            if ($r->query($k)) {
                $q->where($col, $m::query()->where('uuid', (string) $r->query($k))->value('id') ?: 0);
            }
        }
        if ($s = $r->query('status')) {
            $q->where('status', (string) $s);
        }
        if ($s = trim((string) $r->query('q', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', $this->like($s))->orWhere('code', 'like', $this->like($s)));
        }

        return $this->page($r, $q, fn ($b) => $this->edu->presentBatch($b));
    }

    public function batchShow(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->edu->presentBatch($this->find(ClassBatch::class, $uuid))]);
    }

    private const BATCH_RULES = ['code' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:150'], 'course' => ['nullable', 'string', 'size:26'], 'instructor_id' => ['nullable', 'string', 'size:26'],
        'start_date' => ['nullable', 'string', 'max:10'], 'expected_end_date' => ['nullable', 'string', 'max:10'], 'class_days' => ['nullable', 'array', 'max:7'], 'class_days.*' => ['string', 'max:3'],
        'class_time_start' => ['nullable', 'string', 'max:5'], 'class_time_end' => ['nullable', 'string', 'max:5'], 'capacity' => ['nullable', 'string', 'max:6'], 'status' => ['nullable', 'string', 'max:12']];

    public function batchStore(Request $r): JsonResponse
    {
        $in = $r->validate(self::BATCH_RULES + ['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26']]);

        return response()->json(['data' => $this->edu->presentBatch($this->edu->saveBatch($r->user(), $in))], 201);
    }

    public function batchUpdate(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(self::BATCH_RULES + ['branch' => ['nullable', 'string', 'size:26']]);

        return response()->json(['data' => $this->edu->presentBatch($this->edu->saveBatch($r->user(), $in, $this->find(ClassBatch::class, $uuid)))]);
    }

    public function batchStatus(string $uuid, string $to): JsonResponse
    {
        return response()->json(['data' => $this->edu->presentBatch($this->edu->setBatchStatus($this->find(ClassBatch::class, $uuid), $to === 'archive' ? 'archived' : 'planned'))]);
    }
}
