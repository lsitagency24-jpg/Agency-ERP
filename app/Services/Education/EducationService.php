<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10A education foundation: categories, courses, batches. Company-scoped and branch-scoped; money is integer minor units.
 * Business rules for admission, attendance, exams and certificates are NOT here (later phases).
 */
class EducationService
{
    public const DAYS = ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'];

    public function __construct(private AccessService $access, private AuditLogger $audit) {}

    // ---------------------------------------------------------------- helpers

    /** The company must have the education module switched on (workspace gate). */
    public function company(string $uuid, string $permission): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first();
        if (! $c) {
            throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        }
        $this->requireWorkspace($c);
        if (! $this->access->can($permission, $c->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    public function workspaceEnabled(Company $c): bool
    {
        return DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')
            ->where('company_modules.company_id', $c->id)->where('company_modules.is_enabled', true)->where('modules.key', 'education')->where('modules.status', 'implemented')->exists();
    }

    public function requireWorkspace(Company $c): void
    {
        if (! $this->workspaceEnabled($c)) {
            throw new RuleViolation('workspace_off', 'The education workspace is not switched on for this company.', 409);
        }
    }

    private function log(string $action, string $type, string $uuid, int $companyId, ?int $branchId, array $new = [], array $old = []): void
    {
        $this->audit->record($action, ['company_id' => $companyId, 'branch_id' => $branchId, 'subject_type' => $type, 'subject_id' => $uuid, 'new' => $new, 'old' => $old ?: null]);
    }

    private function text(mixed $v, int $max, bool $req = false, string $label = 'This field'): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_input', "$label is required.", 422);
            }

            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new RuleViolation('invalid_input', "$label is too long.", 422);
        }

        return $v;
    }

    private function code(mixed $v, string $label): string
    {
        $v = strtoupper(trim((string) $v));
        if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $v)) {
            throw new RuleViolation('invalid_code', "$label may contain letters, numbers, dot, dash and underscore only.", 422);
        }

        return $v;
    }

    // ---------------------------------------------------------------- categories

    public function saveCategory(User $actor, array $in, ?CourseCategory $cat = null): CourseCategory
    {
        $company = $cat ? Company::query()->findOrFail($cat->company_id) : $this->company((string) ($in['company'] ?? ''), 'education.category.manage');
        if ($cat) {
            $this->requireWorkspace($company);
            if (! $this->access->can('education.category.manage', $company->id)) {
                throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
            }
        }
        $name = $this->text($in['name'] ?? ($cat?->name), 120, true, 'Category name');
        $data = ['name' => $name, 'name_bn' => $this->text($in['name_bn'] ?? ($cat?->name_bn), 120), 'sort_order' => (int) ($in['sort_order'] ?? ($cat?->sort_order ?? 0))];
        $status = $in['status'] ?? ($cat?->status ?? 'active');
        if (! in_array($status, ['active', 'inactive'], true) && ! ($cat && $status === $cat->status)) {
            throw new RuleViolation('invalid_status', 'Status must be active or inactive. Use archive to hide a category.', 422);
        }
        $data['status'] = $status;
        $code = $this->code($in['code'] ?? ($cat?->code ?? strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name))), 'Category code');

        return DB::transaction(function () use ($actor, $company, $cat, $data, $code, $name) {
            $dup = CourseCategory::query()->where('company_id', $company->id)->when($cat, fn ($q) => $q->where('id', '!=', $cat->id))
                ->where(fn ($q) => $q->where('code', $code)->orWhere('name', $name))->exists();
            if ($dup) {
                throw new RuleViolation('duplicate', 'A category with this name or code already exists.', 409);
            }
            if ($cat) {
                $old = $cat->only(['code', 'name', 'name_bn', 'status', 'sort_order']);
                $cat->fill($data + ['code' => $code])->save();
                $this->log('education.category.updated', 'course_category', $cat->uuid, $cat->company_id, null, $cat->only(array_keys($old)), $old);

                return $cat;
            }
            $cat = CourseCategory::query()->create($data + ['company_id' => $company->id, 'code' => $code, 'created_by' => $actor->id]);
            $this->log('education.category.created', 'course_category', $cat->uuid, $company->id, null, ['name' => $name]);

            return $cat;
        });
    }

    /** Next free serial course code (0001, 0002, ...) for the company; owners never type it. */
    private function nextCourseCode(Company $company): string
    {
        $max = 0;
        foreach (Course::query()->where('company_id', $company->id)->pluck('code') as $c) {
            if (ctype_digit((string) $c)) {
                $max = max($max, (int) $c);
            }
        }
        do {
            $code = str_pad((string) ++$max, 4, '0', STR_PAD_LEFT);
        } while (Course::query()->where('company_id', $company->id)->where('code', $code)->exists());

        return $code;
    }

    public function setCategoryStatus(CourseCategory $cat, string $status): CourseCategory
    {
        $company = Company::query()->findOrFail($cat->company_id);
        $this->requireWorkspace($company);
        if (! $this->access->can('education.category.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }
        if ($status === 'archived' && Course::query()->where('category_id', $cat->id)->where('status', '!=', 'archived')->exists()) {
            throw new RuleViolation('category_in_use', 'Archive or move the courses of this category first.', 409);
        }
        $old = $cat->status;
        $cat->update(['status' => $status]);
        $this->log('education.category.'.($status === 'archived' ? 'archived' : 'restored'), 'course_category', $cat->uuid, $cat->company_id, null, ['status' => $status], ['status' => $old]);

        return $cat;
    }

    public function presentCategory(CourseCategory $c): array
    {
        return ['id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn, 'sort_order' => $c->sort_order, 'status' => $c->status,
            'courses' => Course::query()->where('category_id', $c->id)->where('status', '!=', 'archived')->count()];
    }

    // ---------------------------------------------------------------- courses

    private function branchesFor(Company $company, array $uuids): array
    {
        $ids = Branch::query()->where('company_id', $company->id)->whereIn('uuid', $uuids)->pluck('id')->all();
        if (count($ids) !== count(array_unique($uuids))) {
            throw new RuleViolation('invalid_branch', 'Choose branches of this company.', 422);
        }

        return $ids;
    }

    public function saveCourse(User $actor, array $in, ?Course $course = null): Course
    {
        $company = $course ? Company::query()->findOrFail($course->company_id) : $this->company((string) ($in['company'] ?? ''), 'education.course.manage');
        if ($course) {
            $this->requireWorkspace($company);
            if (! $this->access->can('education.course.manage', $company->id)) {
                throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
            }
            if ($course->status === 'archived') {
                throw new RuleViolation('archived', 'Restore this course before editing it.', 409);
            }
        }
        $g = fn (string $k, $d = null) => array_key_exists($k, $in) ? $in[$k] : $d;
        $cat = CourseCategory::query()->where(['uuid' => (string) $g('category_id', $course ? CourseCategory::query()->find($course->category_id)?->uuid : ''), 'company_id' => $company->id])->first();
        if (! $cat || $cat->status === 'archived') {
            throw new RuleViolation('invalid_category', 'Choose an active course category of this company.', 422);
        }
        try {
            $fee = Money::parse((string) $g('fee', $course ? Money::format((int) $course->fee_minor) : '0'));
        } catch (\InvalidArgumentException) {
            throw new RuleViolation('invalid_fee', 'Enter the course fee as a positive amount with up to 2 decimals.', 422);
        }
        $unit = $g('duration_unit', $course?->duration_unit);
        $dur = $g('duration_value', $course?->duration_value);
        if ($dur !== null && $dur !== '') {
            if (! ctype_digit((string) $dur) || (int) $dur < 1 || (int) $dur > 9999 || ! in_array($unit, ['days', 'weeks', 'months', 'hours'], true)) {
                throw new RuleViolation('invalid_duration', 'Give a whole-number duration with a unit (days, weeks, months or hours).', 422);
            }
        } else {
            $dur = null;
            $unit = null;
        }
        $classes = $g('total_classes', $course?->total_classes);
        if ($classes !== null && $classes !== '' && (! ctype_digit((string) $classes) || (int) $classes > 9999)) {
            throw new RuleViolation('invalid_classes', 'Total classes must be a whole number.', 422);
        }
        $status = $g('status', $course?->status ?? 'active');
        if (! in_array($status, ['active', 'inactive'], true)) {
            throw new RuleViolation('invalid_status', 'Status must be active or inactive. Use archive to hide a course.', 422);
        }
        $name = $this->text($g('name', $course?->name), 150, true, 'Course name');
        $given = $g('code', $course?->code);
        $code = $this->code(($given === null || trim((string) $given) === '') ? $this->nextCourseCode($company) : $given, 'Course code');
        $all = (bool) $g('all_branches', $course?->all_branches ?? true);
        $branchIds = $all ? [] : $this->branchesFor($company, (array) $g('branches', []));
        if (! $all && ! $branchIds) {
            throw new RuleViolation('branches_required', 'Choose at least one branch or select all branches.', 422);
        }
        $data = ['category_id' => $cat->id, 'code' => $code, 'name' => $name, 'name_bn' => $this->text($g('name_bn', $course?->name_bn), 150), 'description' => $this->text($g('description', $course?->description), 5000),
            'duration_value' => $dur, 'duration_unit' => $unit, 'total_classes' => ($classes === null || $classes === '') ? null : (int) $classes, 'fee_minor' => $fee, 'all_branches' => $all, 'status' => $status];

        return DB::transaction(function () use ($actor, $company, $course, $data, $code, $branchIds, $all) {
            if (Course::query()->where('company_id', $company->id)->where('code', $code)->when($course, fn ($q) => $q->where('id', '!=', $course->id))->exists()) {
                throw new RuleViolation('duplicate', 'A course with this code already exists.', 409);
            }
            if ($course) {
                $old = $course->only(['code', 'name', 'fee_minor', 'status', 'category_id']);
                if ($course->fee_minor !== $data['fee_minor']) {
                    // Fee changes never touch past invoices or admissions: they are separate records (later phases keep their own snapshot).
                }
                $course->fill($data)->save();
                $this->log('education.course.updated', 'course', $course->uuid, $course->company_id, null, $course->only(array_keys($old)), $old);
            } else {
                $course = Course::query()->create($data + ['company_id' => $company->id, 'created_by' => $actor->id, 'currency' => 'BDT']);
                $this->log('education.course.created', 'course', $course->uuid, $company->id, null, ['name' => $data['name'], 'fee_minor' => $data['fee_minor']]);
            }
            DB::table('course_branches')->where('course_id', $course->id)->delete();
            foreach ($all ? [] : $branchIds as $b) {
                DB::table('course_branches')->insert(['course_id' => $course->id, 'branch_id' => $b]);
            }

            return $course;
        });
    }

    public function setCourseStatus(Course $course, string $status): Course
    {
        $company = Company::query()->findOrFail($course->company_id);
        $this->requireWorkspace($company);
        if (! $this->access->can('education.course.manage', $company->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }
        if ($status === 'archived' && ClassBatch::query()->withoutGlobalScopes()->where('course_id', $course->id)->whereIn('status', ['planned', 'running'])->exists()) {
            throw new RuleViolation('course_in_use', 'This course has planned or running batches. Complete or archive them first.', 409);
        }
        if ($status === 'active' && CourseCategory::query()->find($course->category_id)?->status === 'archived') {
            throw new RuleViolation('category_archived', 'Restore the course category first.', 409);
        }
        $old = $course->status;
        $course->update(['status' => $status]);
        $this->log('education.course.'.($status === 'archived' ? 'archived' : 'status_changed'), 'course', $course->uuid, $course->company_id, null, ['status' => $status], ['status' => $old]);

        return $course;
    }

    public function presentCourse(Course $c, bool $detail = false): array
    {
        $cat = CourseCategory::query()->find($c->category_id);
        $branches = $c->all_branches ? [] : Branch::query()->whereIn('id', DB::table('course_branches')->where('course_id', $c->id)->pluck('branch_id'))->get(['uuid', 'name', 'name_bn']);
        $out = ['id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn, 'fee' => Money::format((int) $c->fee_minor), 'currency' => $c->currency,
            'duration_value' => $c->duration_value, 'duration_unit' => $c->duration_unit, 'total_classes' => $c->total_classes, 'status' => $c->status, 'all_branches' => (bool) $c->all_branches,
            'branches' => collect($branches)->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])->values(),
            'category' => $cat ? ['id' => $cat->uuid, 'name' => $cat->name, 'name_bn' => $cat->name_bn] : null,
            'company' => ['id' => Company::query()->find($c->company_id)?->uuid],
            'batches' => ClassBatch::query()->where('course_id', $c->id)->where('status', '!=', 'archived')->count()];
        if ($detail) {
            $out['description'] = $c->description;
        }

        return $out;
    }

    // ---------------------------------------------------------------- batches

    public function saveBatch(User $actor, array $in, ?ClassBatch $batch = null): ClassBatch
    {
        $company = $batch ? Company::query()->findOrFail($batch->company_id) : $this->company((string) ($in['company'] ?? ''), 'education.batch.manage');
        $g = fn (string $k, $d = null) => array_key_exists($k, $in) ? $in[$k] : $d;
        if ($batch) {
            $this->requireWorkspace($company);
            if (! $this->access->can('education.batch.manage', $company->id, $batch->branch_id)) {
                throw new RuleViolation('forbidden', 'You are not allowed to change this batch.', 403);
            }
            if ($batch->status === 'archived') {
                throw new RuleViolation('archived', 'Restore this batch before editing it.', 409);
            }
        }
        $branch = $batch ? Branch::query()->find($batch->branch_id) : Branch::query()->where(['uuid' => (string) ($in['branch'] ?? ''), 'company_id' => $company->id])->first();
        if (! $branch || $branch->status !== 'active') {
            throw new RuleViolation('invalid_branch', 'Choose an active branch of this company.', 422);
        }
        if ($batch && ! empty($in['branch']) && $in['branch'] !== $branch->uuid) {
            throw new RuleViolation('branch_locked', 'A batch cannot be moved to another branch.', 422);
        }
        if (! $this->access->can('education.batch.manage', $company->id, $branch->id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to manage batches of this branch.', 403);
        }
        $course = Course::query()->where(['uuid' => (string) $g('course', $batch ? Course::query()->find($batch->course_id)?->uuid : ''), 'company_id' => $company->id])->first();
        if (! $course || $course->status !== 'active') {
            if (! ($batch && $course && $course->id === $batch->course_id)) {
                throw new RuleViolation('invalid_course', 'Choose an active course of this company.', 422);
            }
        }
        if (! $course->all_branches && ! DB::table('course_branches')->where(['course_id' => $course->id, 'branch_id' => $branch->id])->exists()) {
            throw new RuleViolation('course_not_offered', 'This course is not offered at the chosen branch.', 422);
        }
        $start = $this->date($g('start_date', $batch?->start_date?->toDateString()), 'Start date', true);
        $end = $this->date($g('expected_end_date', $batch?->expected_end_date?->toDateString()), 'Expected end date');
        if ($end && $end < $start) {
            throw new RuleViolation('invalid_dates', 'The expected end date cannot be before the start date.', 422);
        }
        $days = $g('class_days', $batch?->class_days);
        $days = is_array($days) ? $days : array_filter(array_map('trim', explode(',', (string) $days)));
        $days = array_values(array_unique(array_map('strtolower', $days)));
        if (array_diff($days, self::DAYS)) {
            throw new RuleViolation('invalid_days', 'Class days must be from sat, sun, mon, tue, wed, thu, fri.', 422);
        }
        $t1 = $this->time($g('class_time_start', $batch?->class_time_start));
        $t2 = $this->time($g('class_time_end', $batch?->class_time_end));
        if (($t1 xor $t2) || ($t1 && $t2 <= $t1)) {
            throw new RuleViolation('invalid_time', 'Give both class times, with the end after the start.', 422);
        }
        $cap = $g('capacity', $batch?->capacity);
        if ($cap !== null && $cap !== '' && (! ctype_digit((string) $cap) || (int) $cap < 1 || (int) $cap > 100000)) {
            throw new RuleViolation('invalid_capacity', 'Capacity must be a whole number of at least 1.', 422);
        }
        $status = $g('status', $batch?->status ?? 'planned');
        if (! in_array($status, ['planned', 'running', 'completed'], true)) {
            throw new RuleViolation('invalid_status', 'Status must be planned, running or completed. Use archive to hide a batch.', 422);
        }
        $inst = null;
        $instUuid = $g('instructor_id', $batch ? Employee::query()->find($batch->instructor_employee_id)?->uuid : null);
        if ($instUuid) {
            $inst = Employee::query()->where(['uuid' => $instUuid, 'company_id' => $company->id, 'employment_status' => 'active'])->first();
            if (! $inst) {
                throw new RuleViolation('invalid_instructor', 'Choose an active staff member of this company.', 422);
            }
        }
        $name = $this->text($g('name', $batch?->name), 150, true, 'Batch name');
        $code = $this->code($g('code', $batch?->code), 'Batch code');
        $data = ['course_id' => $course->id, 'name' => $name, 'code' => $code, 'instructor_employee_id' => $inst?->id, 'start_date' => $start, 'expected_end_date' => $end,
            'class_days' => $days ? implode(',', $days) : null, 'class_time_start' => $t1, 'class_time_end' => $t2, 'capacity' => ($cap === null || $cap === '') ? null : (int) $cap, 'status' => $status];

        return DB::transaction(function () use ($actor, $company, $branch, $batch, $data, $code) {
            if (ClassBatch::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code)->when($batch, fn ($q) => $q->where('id', '!=', $batch->id))->exists()) {
                throw new RuleViolation('duplicate', 'A batch with this code already exists.', 409);
            }
            if ($batch) {
                $old = $batch->only(['code', 'name', 'status', 'course_id', 'capacity']);
                $batch->fill($data)->save();
                $this->log('education.batch.updated', 'class_batch', $batch->uuid, $batch->company_id, $batch->branch_id, $batch->only(array_keys($old)), $old);

                return $batch;
            }
            $batch = ClassBatch::query()->create($data + ['company_id' => $company->id, 'branch_id' => $branch->id, 'created_by' => $actor->id]);
            $this->log('education.batch.created', 'class_batch', $batch->uuid, $company->id, $branch->id, ['name' => $data['name']]);

            return $batch;
        });
    }

    public function setBatchStatus(ClassBatch $batch, string $status): ClassBatch
    {
        $company = Company::query()->findOrFail($batch->company_id);
        $this->requireWorkspace($company);
        if (! $this->access->can('education.batch.manage', $company->id, $batch->branch_id)) {
            throw new RuleViolation('forbidden', 'You are not allowed to change this batch.', 403);
        }
        if ($status === 'archived' && $batch->status === 'running') {
            throw new RuleViolation('batch_running', 'A running batch cannot be archived. Mark it completed first.', 409);
        }
        $old = $batch->status;
        $batch->update(['status' => $status]);
        $this->log('education.batch.'.($status === 'archived' ? 'archived' : 'status_changed'), 'class_batch', $batch->uuid, $batch->company_id, $batch->branch_id, ['status' => $status], ['status' => $old]);

        return $batch;
    }

    public function presentBatch(ClassBatch $b): array
    {
        $course = Course::query()->find($b->course_id);
        $branch = Branch::query()->find($b->branch_id);
        $inst = $b->instructor_employee_id ? Employee::query()->find($b->instructor_employee_id) : null;

        return ['id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'status' => $b->status, 'start_date' => $b->start_date->toDateString(), 'expected_end_date' => $b->expected_end_date?->toDateString(),
            'class_days' => $b->class_days ? explode(',', $b->class_days) : [], 'class_time_start' => $b->class_time_start, 'class_time_end' => $b->class_time_end, 'capacity' => $b->capacity,
            'course' => $course ? ['id' => $course->uuid, 'code' => $course->code, 'name' => $course->name, 'name_bn' => $course->name_bn] : null,
            'branch' => $branch ? ['id' => $branch->uuid, 'name' => $branch->name, 'name_bn' => $branch->name_bn] : null,
            'company' => ['id' => Company::query()->find($b->company_id)?->uuid],
            'instructor' => $inst ? ['id' => $inst->uuid, 'name' => $inst->name, 'name_bn' => $inst->name_bn] : null];
    }

    private function date(mixed $v, string $label, bool $req = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            if ($req) {
                throw new RuleViolation('invalid_date', "$label is required.", 422);
            }

            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('Y-m-d', $v);
        } catch (\Throwable) {
            $d = false;
        }
        if (! $d || $d->format('Y-m-d') !== $v) {
            throw new RuleViolation('invalid_date', "$label must be a valid date (YYYY-MM-DD).", 422);
        }
        if ((int) $d->format('Y') < 2000 || (int) $d->format('Y') > 2100) {
            throw new RuleViolation('invalid_date', "$label has an impossible year ({$d->format('Y')}). Check the year.", 422);
        }

        return $v;
    }

    private function time(mixed $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            throw new RuleViolation('invalid_time', 'Use the 24-hour format HH:MM.', 422);
        }

        return $v;
    }
}
