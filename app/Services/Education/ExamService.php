<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamComponent;
use App\Models\ExamCorrection;
use App\Models\ExamMark;
use App\Models\ExamResult;
use App\Models\ExamRoster;
use App\Models\GradingPolicy;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Exams and results (LSIT-010F-01). Two separate lifecycles:
 *   exam status:   draft -> scheduled -> in_progress -> completed (or cancelled)
 *   result status: not_started -> entry -> submitted -> review -> approved -> published (returned goes back to entry)
 * Every query is scoped here (company, manager branches, the examiner's own exams); the exam tables carry no global scope.
 * Marks and results are calculated only by ResultCalculator. A published result is never overwritten: a correction creates a new revision.
 */
class ExamService
{
    public const KINDS = ['theory', 'practical', 'viva', 'assignment', 'project', 'custom'];
    public const ATTENDANCE = ['present', 'absent', 'excused'];
    public const EDITABLE_RESULT = ['not_started', 'entry', 'returned'];

    public function __construct(private AccessService $access, private AuditLogger $audit, private EducationService $edu, private ExamNotifier $notes) {}

    // ------------------------------------------------------------ scope

    public function me(): User
    {
        return $this->access->user() ?? throw new RuleViolation('forbidden', 'Sign in again.', 403);
    }

    private function log(string $action, Exam $e, array $new = [], array $old = []): void
    {
        $this->audit->record($action, ['company_id' => $e->company_id, 'branch_id' => $e->branch_id, 'subject_type' => 'exam', 'subject_id' => $e->uuid, 'new' => $new, 'old' => $old ?: null]);
    }

    public function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    public function moduleOn(Company $c): bool
    {
        return DB::table('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')
            ->where('company_modules.company_id', $c->id)->where('company_modules.is_enabled', true)->where('modules.key', 'examinations')->where('modules.status', 'implemented')->exists();
    }

    public function company(string $uuid, string $permission = 'education.exam.view'): Company
    {
        $c = Company::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('invalid_company', 'Choose a company.', 422);
        $this->edu->requireWorkspace($c);
        if (! $this->moduleOn($c)) {
            throw new RuleViolation('module_off', 'Exams are not switched on for this company.', 403);
        }
        if (! $this->access->can($permission, $c->id) && $this->access->branchIds($permission) === []) {
            throw new RuleViolation('forbidden', 'You are not allowed to do this for this company.', 403);
        }

        return $c;
    }

    /** Employee ids of the signed-in user (the examiner / instructor link). */
    public function myEmployeeIds(): array
    {
        return Employee::withoutGlobalScopes()->where('user_id', $this->me()->id)->pluck('id')->all();
    }

    /** Exam ids where the user is the exam examiner, a component examiner or the batch instructor. */
    public function ownExamIds(): array
    {
        $emp = $this->myEmployeeIds();
        if (! $emp) {
            return [];
        }
        $byBatch = ClassBatch::withoutGlobalScopes()->whereIn('instructor_employee_id', $emp)->pluck('id');

        return Exam::query()->where(fn ($w) => $w->whereIn('examiner_employee_id', $emp)->orWhereIn('batch_id', $byBatch)
            ->orWhereIn('id', ExamComponent::query()->whereIn('examiner_employee_id', $emp)->select('exam_id')))->pluck('id')->all();
    }

    /** Branches where the user holds a manager-type exam permission: null = everywhere, [] = nowhere. */
    private function wideBranches(): ?array
    {
        $out = [];
        foreach (['education.exam.manage', 'education.exam.review', 'education.exam.approve', 'education.exam.publish', 'education.exam.settings'] as $p) {
            $b = $this->access->branchIds($p);
            if ($b === null) {
                return null;
            }
            $out = array_merge($out, $b);
        }

        return array_values(array_unique($out));
    }

    private function wideCompanies(): ?array
    {
        $out = [];
        foreach (['education.exam.manage', 'education.exam.review', 'education.exam.approve', 'education.exam.publish', 'education.exam.settings'] as $p) {
            $c = $this->access->companyIds($p);
            if ($c === null) {
                return null;
            }
            $out = array_merge($out, $c);
        }

        return array_values(array_unique($out));
    }

    /** Company + manager-branch + own-exam rule for a query with company_id, branch_id and id (or exam_id) columns. */
    public function scoped($q, ?string $table = null, string $idCol = 'id')
    {
        $p = $table ? $table.'.' : '';
        $b = $this->wideBranches();
        $c = $this->wideCompanies();
        if ($b === null && $c === null) {
            return $q;
        }
        $own = $this->ownExamIds();

        return $q->where(function ($w) use ($p, $b, $c, $own, $idCol) {
            $w->where(function ($m) use ($p, $b, $c) {
                $m->whereRaw('1 = 1');
                if ($b !== null) {
                    $m->whereIn($p.'branch_id', $b ?: [0]);
                }
                if ($c !== null) {
                    $m->whereIn($p.'company_id', $c ?: [0]);
                }
                if ($b !== null && $b === [] && $c === []) {
                    $m->whereRaw('1 = 0');
                }
            })->orWhereIn($p.$idCol, $own ?: [0]);
        });
    }

    public function exam(string $uuid): Exam
    {
        $e = $this->scoped(Exam::query())->where('uuid', $uuid)->first();
        if (! $e) {
            throw new RuleViolation('not_found', 'Exam not found.', 404);
        }
        $this->edu->requireWorkspace(Company::query()->findOrFail($e->company_id));

        return $e;
    }

    private function perm(string $p, Exam $e): bool
    {
        return $this->access->can($p, $e->company_id, $e->branch_id);
    }

    private function isWide(Exam $e): bool
    {
        return $this->perm('education.exam.manage', $e) || $this->perm('education.exam.review', $e) || $this->perm('education.exam.approve', $e) || $this->perm('education.exam.publish', $e);
    }

    public function isOwn(Exam $e): bool
    {
        return in_array($e->id, $this->ownExamIds(), true);
    }

    /** What the signed-in user may do with one exam (the server re-checks every action). */
    public function can(Exam $e): array
    {
        $open = ! in_array($e->status, ['cancelled'], true);
        $marksOk = $this->perm('education.exam.marks', $e) && ($this->isOwn($e) || $this->perm('education.exam.manage', $e));

        return [
            'edit' => $this->perm('education.exam.manage', $e) && $e->status === 'draft',
            'schedule' => $this->perm('education.exam.manage', $e) && $e->status === 'draft',
            'reschedule' => $this->perm('education.exam.manage', $e) && $e->status === 'scheduled',
            'cancel' => $this->perm('education.exam.manage', $e) && in_array($e->status, ['draft', 'scheduled', 'in_progress'], true) && $e->result_status !== 'published',
            'start' => $this->perm('education.exam.manage', $e) && $e->status === 'scheduled',
            'marks' => $open && $marksOk && in_array($e->status, ['in_progress', 'completed'], true) && in_array($e->result_status, self::EDITABLE_RESULT, true),
            'submit' => $open && $marksOk && in_array($e->status, ['in_progress', 'completed'], true) && in_array($e->result_status, self::EDITABLE_RESULT, true),
            'review' => $this->perm('education.exam.review', $e) && in_array($e->result_status, ['submitted', 'review'], true),
            'return' => $this->perm('education.exam.review', $e) && in_array($e->result_status, ['submitted', 'review', 'approved'], true),
            'approve' => $this->perm('education.exam.approve', $e) && in_array($e->result_status, ['submitted', 'review'], true) && $e->submitted_by !== $this->me()->id,
            'publish' => $this->perm('education.exam.publish', $e) && $e->result_status === 'approved',
            'correct' => $this->perm('education.exam.correct', $e) && $e->result_status === 'published' && ($this->isOwn($e) || $this->perm('education.exam.manage', $e)),
            'retake' => $this->perm('education.exam.manage', $e) && $e->result_status === 'published',
            'roster' => $this->perm('education.exam.manage', $e) && in_array($e->status, ['scheduled', 'in_progress'], true) && in_array($e->result_status, self::EDITABLE_RESULT, true),
        ];
    }

    // ------------------------------------------------------------ validation helpers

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
            throw new RuleViolation('invalid_input', "$label is too long (up to $max characters).", 422);
        }

        return $v;
    }

    private function date(mixed $v, string $label = 'Date'): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new RuleViolation('invalid_date', "$label is not a valid date.", 422);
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
            throw new RuleViolation('invalid_time', 'Time must look like 10:30.', 422);
        }

        return $v;
    }

    private function marks(mixed $v, string $label, bool $allowZero = true): ?string
    {
        if ($v === null || trim((string) $v) === '') {
            return null;
        }
        $s = trim((string) $v);
        if (! preg_match('/^\d{1,5}(\.\d{1,2})?$/', $s)) {
            throw new RuleViolation('invalid_marks', "$label must be a number with up to 2 decimals (no negative values).", 422);
        }

        return ResultCalculator::s(ResultCalculator::h($s));
    }

    private function branchOf(Company $c, string $uuid): Branch
    {
        return Branch::query()->where(['uuid' => $uuid, 'company_id' => $c->id, 'status' => 'active'])->first() ?: throw new RuleViolation('invalid_branch', 'Choose an active branch of this company.', 422);
    }

    private function employee(Company $c, mixed $uuid): ?Employee
    {
        if (! $uuid) {
            return null;
        }

        return Employee::withoutGlobalScopes()->where(['uuid' => (string) $uuid, 'company_id' => $c->id])->first() ?: throw new RuleViolation('invalid_examiner', 'Choose an examiner from this company.', 422);
    }

    // ------------------------------------------------------------ configuration snapshot

    /** Config used for calculation: the frozen snapshot once scheduled, otherwise the live draft. */
    public function config(Exam $e): array
    {
        if ($e->snapshot) {
            return $e->snapshot;
        }

        return $this->buildSnapshot($e);
    }

    private function buildSnapshot(Exam $e): array
    {
        $comps = ExamComponent::query()->where('exam_id', $e->id)->orderBy('sort_order')->orderBy('id')->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'max' => ResultCalculator::s(ResultCalculator::h($c->max_marks)),
            'pass' => $c->pass_marks !== null ? ResultCalculator::s(ResultCalculator::h($c->pass_marks)) : null, 'required' => (bool) $c->required, 'examiner_employee_id' => $c->examiner_employee_id])->values()->all();
        $policy = $e->grading_policy_id ? GradingPolicy::query()->find($e->grading_policy_id) : null;
        $ranges = $policy ? DB::table('edu_grading_ranges')->where('policy_id', $policy->id)->orderBy('sort_order')->orderBy('min_percent')->get()
            ->map(fn ($r) => ['min' => (string) $r->min_percent, 'max' => (string) $r->max_percent, 'grade' => $r->grade, 'point' => $r->grade_point !== null ? (string) $r->grade_point : null, 'is_pass' => (bool) $r->is_pass])->all() : [];

        return ['pass_percent' => number_format((float) $e->pass_percent, 2, '.', ''), 'components' => $comps, 'ranges' => $ranges, 'policy' => $policy?->name, 'policy_id' => $policy?->uuid,
            'total_max' => ResultCalculator::s(array_sum(array_map(fn ($c) => ResultCalculator::h($c['max']), $comps)))];
    }

    // ------------------------------------------------------------ create / update

    private function components(mixed $list, Company $c): array
    {
        $out = [];
        foreach ((array) $list as $i => $x) {
            $name = $this->text($x['name'] ?? '', 80, true, 'Component name');
            $kind = $x['kind'] ?? 'custom';
            if (! in_array($kind, self::KINDS, true)) {
                throw new RuleViolation('invalid_component', 'Choose a valid assessment type.', 422);
            }
            $max = $this->marks($x['max_marks'] ?? null, 'Maximum marks');
            if ($max === null || ResultCalculator::h($max) <= 0) {
                throw new RuleViolation('invalid_component', "Maximum marks of \"$name\" must be more than 0.", 422);
            }
            $pass = $this->marks($x['pass_marks'] ?? null, 'Pass marks');
            if ($pass !== null && ResultCalculator::h($pass) > ResultCalculator::h($max)) {
                throw new RuleViolation('invalid_component', "Pass marks of \"$name\" cannot be more than its maximum.", 422);
            }
            $emp = $this->employee($c, $x['examiner'] ?? null);
            $out[] = ['name' => $name, 'kind' => $kind, 'max_marks' => $max, 'pass_marks' => $pass, 'required' => (bool) ($x['required'] ?? true), 'sort_order' => ($i + 1) * 10, 'examiner_employee_id' => $emp?->id];
        }
        if (! $out) {
            throw new RuleViolation('invalid_component', 'Add at least one assessment component.', 422);
        }
        if (count($out) > 12) {
            throw new RuleViolation('invalid_component', 'Use up to 12 components.', 422);
        }
        if (count(array_unique(array_map(fn ($o) => mb_strtolower($o['name']), $out))) !== count($out)) {
            throw new RuleViolation('invalid_component', 'Component names must be different.', 422);
        }

        return $out;
    }

    private function overlap(?string $s1, ?string $e1, ?string $s2, ?string $e2): bool
    {
        if (! $s1 || ! $e1 || ! $s2 || ! $e2) {
            return true;
        }

        return $s1 < $e2 && $s2 < $e1;
    }

    /** Overlapping exams for the same batch, examiner or room on a date (cancelled exams do not count). */
    public function conflicts(Exam|array $x, ?int $ignore = null): array
    {
        $d = is_array($x) ? $x : $x->only(['company_id', 'batch_id', 'exam_date', 'start_time', 'end_time', 'examiner_employee_id', 'venue']);
        $date = is_string($d['exam_date']) ? $d['exam_date'] : $d['exam_date']->toDateString();
        $rows = Exam::query()->where('company_id', $d['company_id'])->whereDate('exam_date', $date)->where('status', '!=', 'cancelled')->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->get();
        $out = [];
        foreach ($rows as $o) {
            $time = $this->overlap($d['start_time'] ?? null, $d['end_time'] ?? null, $o->start_time, $o->end_time);
            if ($o->batch_id === $d['batch_id'] && $time) {
                $out[] = ['type' => 'batch', 'exam' => $o->name, 'code' => $o->code];
            }
            if ($d['examiner_employee_id'] && $o->examiner_employee_id === $d['examiner_employee_id'] && ($d['start_time'] ?? null) && $o->start_time && $time) {
                $out[] = ['type' => 'examiner', 'exam' => $o->name, 'code' => $o->code];
            }
            if (! empty($d['venue']) && $o->venue && mb_strtolower($o->venue) === mb_strtolower($d['venue']) && ($d['start_time'] ?? null) && $o->start_time && $time) {
                $out[] = ['type' => 'venue', 'exam' => $o->name, 'code' => $o->code];
            }
        }

        return $out;
    }

    private function nextCode(Company $c): string
    {
        $n = Exam::query()->where('company_id', $c->id)->count() + 1;
        do {
            $code = 'EXM-'.CarbonImmutable::now('Asia/Dhaka')->format('y').'-'.str_pad((string) $n++, 4, '0', STR_PAD_LEFT);
        } while (Exam::query()->where(['company_id' => $c->id, 'code' => $code])->exists());

        return $code;
    }

    /** Validates and normalises the exam header fields (create and edit). */
    private function header(array $in, ?Exam $exam = null): array
    {
        $c = $exam ? Company::query()->findOrFail($exam->company_id) : $this->company((string) ($in['company'] ?? ''), 'education.exam.manage');
        $branch = $this->branchOf($c, (string) ($in['branch'] ?? ($exam ? Branch::query()->find($exam->branch_id)?->uuid : '')));
        if (! $this->access->can('education.exam.manage', $c->id, $branch->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage exams in this branch.', 403);
        }
        $batch = ClassBatch::withoutGlobalScopes()->where(['uuid' => (string) ($in['batch'] ?? ''), 'company_id' => $c->id])->first();
        if (! $batch || $batch->branch_id !== $branch->id || $batch->status === 'archived') {
            throw new RuleViolation('invalid_batch', 'Choose a batch of this branch.', 422);
        }
        $course = Course::withoutGlobalScopes()->find($batch->course_id);
        if (! empty($in['course']) && $course?->uuid !== $in['course']) {
            throw new RuleViolation('invalid_course', 'The batch does not belong to that course.', 422);
        }
        $date = $this->date($in['exam_date'] ?? '', 'Exam date');
        if ($batch->start_date->toDateString() > $date) {
            throw new RuleViolation('before_batch_start', 'The exam date is before this batch started.', 422);
        }
        $start = $this->time($in['start_time'] ?? null);
        $end = $this->time($in['end_time'] ?? null);
        if (($start xor $end) || ($start && $end <= $start)) {
            throw new RuleViolation('invalid_time', 'Give both times, with the end after the start.', 422);
        }
        $cat = null;
        if (! empty($in['category'])) {
            $cat = ExamCategory::query()->where(['uuid' => (string) $in['category'], 'company_id' => $c->id])->first() ?: throw new RuleViolation('invalid_category', 'Choose an exam category of this company.', 422);
            if ($cat->status === 'archived' && (! $exam || $exam->category_id !== $cat->id)) {
                throw new RuleViolation('invalid_category', 'That exam category is archived.', 422);
            }
        }
        $policy = null;
        if (! empty($in['grading_policy'])) {
            $policy = GradingPolicy::query()->where(['uuid' => (string) $in['grading_policy'], 'company_id' => $c->id, 'status' => 'active'])->first() ?: throw new RuleViolation('invalid_policy', 'Choose an active grading policy.', 422);
        }
        $pass = $in['pass_percent'] ?? '40';
        if (! is_numeric($pass) || (float) $pass < 0 || (float) $pass > 100) {
            throw new RuleViolation('invalid_pass', 'Pass percentage must be between 0 and 100.', 422);
        }
        $examiner = $this->employee($c, $in['examiner'] ?? null);
        $venue = $this->text($in['venue'] ?? '', 120);
        $code = $this->text($in['code'] ?? '', 40) ?: ($exam?->code ?? $this->nextCode($c));
        if (Exam::query()->where(['company_id' => $c->id, 'code' => $code])->when($exam, fn ($q) => $q->where('id', '!=', $exam->id))->exists()) {
            throw new RuleViolation('duplicate_code', 'This exam code is already used.', 422);
        }
        $data = ['company_id' => $c->id, 'branch_id' => $branch->id, 'course_id' => $batch->course_id, 'batch_id' => $batch->id, 'category_id' => $cat?->id, 'grading_policy_id' => $policy?->id, 'code' => $code,
            'name' => $this->text($in['name'] ?? '', 160, true, 'Exam name'), 'exam_date' => $date, 'start_time' => $start, 'end_time' => $end, 'venue' => $venue, 'examiner_employee_id' => $examiner?->id,
            'pass_percent' => number_format((float) $pass, 2, '.', ''), 'instructions' => $this->text($in['instructions'] ?? '', 3000), 'notes' => $this->text($in['notes'] ?? '', 3000)];
        if (! $exam) {
            $this->components($in['components'] ?? [], $c); // validate before the clash check
        }
        $cf = $this->conflicts($data, $exam?->id);
        if ($cf) {
            throw new RuleViolation('schedule_conflict', 'This schedule clashes with another exam ('.implode(', ', array_map(fn ($x) => $x['type'].': '.$x['code'], $cf)).').', 409, ['conflicts' => $cf]);
        }

        return [$c, $data];
    }

    public function create(User $actor, array $in): Exam
    {
        [$c, $data] = $this->header($in);
        $comps = $this->components($in['components'] ?? [], $c);

        return DB::transaction(function () use ($actor, $data, $comps, $in) {
            $e = Exam::query()->create($data + ['status' => 'draft', 'result_status' => 'not_started', 'created_by' => $actor->id]);
            foreach ($comps as $x) {
                ExamComponent::query()->create($x + ['exam_id' => $e->id]);
            }
            $this->log('education.exam.created', $e, ['code' => $e->code, 'components' => count($comps)]);
            if (! empty($in['schedule'])) {
                $this->schedule($actor, $e);
            }

            return $e->refresh();
        });
    }

    public function update(User $actor, string $uuid, array $in): Exam
    {
        $e = $this->exam($uuid);
        if ($e->status !== 'draft' || ! $this->perm('education.exam.manage', $e)) {
            throw new RuleViolation($e->status === 'draft' ? 'forbidden' : 'not_draft', $e->status === 'draft' ? 'You cannot edit this exam.' : 'Only a draft exam can be edited. Reschedule or cancel a scheduled exam.', $e->status === 'draft' ? 403 : 409);
        }
        if (isset($in['version']) && (int) $in['version'] !== $e->version) {
            throw new RuleViolation('stale', 'Someone else changed this exam. Reload and try again.', 409);
        }
        $in += ['company' => Company::query()->find($e->company_id)?->uuid];
        [$c, $data] = $this->header($in + ['branch' => Branch::query()->find($e->branch_id)?->uuid, 'batch' => ClassBatch::withoutGlobalScopes()->find($e->batch_id)?->uuid], $e);

        return DB::transaction(function () use ($e, $data, $in, $c) {
            $old = $e->only(['name', 'exam_date', 'start_time', 'end_time', 'pass_percent']);
            $e->fill($data);
            $e->version++;
            $e->save();
            if (isset($in['components'])) {
                ExamComponent::query()->where('exam_id', $e->id)->delete();
                foreach ($this->components($in['components'], $c) as $x) {
                    ExamComponent::query()->create($x + ['exam_id' => $e->id]);
                }
            }
            $this->log('education.exam.updated', $e, $e->only(array_keys($old)), $old);

            return $e;
        });
    }

    // ------------------------------------------------------------ lifecycle

    /** Draft -> scheduled: freezes the configuration and builds the roster from the batch's enrolled students. */
    public function schedule(User $actor, Exam $e): Exam
    {
        return DB::transaction(function () use ($e) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'draft') {
                throw new RuleViolation('invalid_state', 'Only a draft exam can be scheduled.', 409);
            }
            $snap = $this->buildSnapshot($e);
            if (! $snap['components']) {
                throw new RuleViolation('invalid_component', 'Add at least one assessment component.', 422);
            }
            if ($snap['ranges'] && ($err = ResultCalculator::rangeError(array_map(fn ($r) => ['min_percent' => $r['min'], 'max_percent' => $r['max']], $snap['ranges']))) !== null) {
                throw new RuleViolation('invalid_grading', 'The grading policy is not valid: '.$err, 422);
            }
            $students = Student::withoutGlobalScopes()->where(['company_id' => $e->company_id, 'batch_id' => $e->batch_id, 'status' => 'active'])->whereDate('admission_date', '<=', $e->exam_date->toDateString())->orderBy('student_code')->get();
            foreach ($students as $s) {
                ExamRoster::query()->create(['exam_id' => $e->id, 'student_id' => $s->id, 'student_code' => $s->student_code, 'student_name' => $s->name, 'enrollment_status' => $s->status, 'eligible' => true]);
            }
            $e->forceFill(['status' => 'scheduled', 'snapshot' => $snap, 'finalized_at' => now()])->save();
            $this->log('education.exam.scheduled', $e, ['students' => $students->count()]);
            $this->log('education.exam.roster_finalized', $e, ['students' => $students->count()]);
            $this->notes->assigned($e);

            return $e;
        });
    }

    public function scheduleById(User $actor, string $uuid): Exam
    {
        $e = $this->exam($uuid);
        if (! $this->perm('education.exam.manage', $e)) {
            throw new RuleViolation('forbidden', 'You cannot schedule this exam.', 403);
        }

        return $this->schedule($actor, $e);
    }

    public function reschedule(User $actor, string $uuid, array $in): Exam
    {
        $e = $this->exam($uuid);
        if (! $this->perm('education.exam.manage', $e)) {
            throw new RuleViolation('forbidden', 'You cannot reschedule this exam.', 403);
        }
        $reason = $this->text($in['reason'] ?? '', 255, true, 'Reason');
        $date = $this->date($in['exam_date'] ?? '', 'New date');
        $start = $this->time($in['start_time'] ?? null);
        $end = $this->time($in['end_time'] ?? null);
        if (($start xor $end) || ($start && $end <= $start)) {
            throw new RuleViolation('invalid_time', 'Give both times, with the end after the start.', 422);
        }

        return DB::transaction(function () use ($actor, $e, $reason, $date, $start, $end) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'scheduled') {
                throw new RuleViolation('invalid_state', 'Only a scheduled exam can be rescheduled.', 409);
            }
            $batch = ClassBatch::withoutGlobalScopes()->findOrFail($e->batch_id);
            if ($batch->start_date->toDateString() > $date) {
                throw new RuleViolation('before_batch_start', 'The new date is before this batch started.', 422);
            }
            $cf = $this->conflicts(['company_id' => $e->company_id, 'batch_id' => $e->batch_id, 'exam_date' => $date, 'start_time' => $start, 'end_time' => $end, 'examiner_employee_id' => $e->examiner_employee_id, 'venue' => $e->venue], $e->id);
            if ($cf) {
                throw new RuleViolation('schedule_conflict', 'The new time clashes with another exam.', 409, ['conflicts' => $cf]);
            }
            DB::table('edu_exam_schedule_changes')->insert(['exam_id' => $e->id, 'old_date' => $e->exam_date->toDateString(), 'old_start' => $e->start_time, 'old_end' => $e->end_time, 'new_date' => $date, 'new_start' => $start, 'new_end' => $end, 'reason' => $reason, 'user_id' => $actor->id, 'created_at' => now()]);
            $old = $e->only(['exam_date', 'start_time', 'end_time']);
            $e->forceFill(['exam_date' => $date, 'start_time' => $start, 'end_time' => $end, 'version' => $e->version + 1])->save();
            $this->log('education.exam.rescheduled', $e, ['exam_date' => $date, 'start_time' => $start, 'end_time' => $end, 'reason' => $reason], $old);
            $this->notes->changed($e, 'exam_rescheduled');

            return $e;
        });
    }

    public function cancel(User $actor, string $uuid, string $reason): Exam
    {
        $e = $this->exam($uuid);
        if (! $this->perm('education.exam.manage', $e)) {
            throw new RuleViolation('forbidden', 'You cannot cancel this exam.', 403);
        }
        $reason = $this->text($reason, 255, true, 'Cancellation reason');

        return DB::transaction(function () use ($e, $reason) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['draft', 'scheduled', 'in_progress'], true) || $e->result_status === 'published') {
                throw new RuleViolation('invalid_state', 'This exam can no longer be cancelled.', 409);
            }
            $e->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $e->version + 1])->save();
            $this->log('education.exam.cancelled', $e, ['reason' => $reason]);
            $this->notes->changed($e, 'exam_cancelled');

            return $e;
        });
    }

    public function start(User $actor, string $uuid): Exam
    {
        $e = $this->exam($uuid);
        if (! $this->perm('education.exam.manage', $e)) {
            throw new RuleViolation('forbidden', 'You cannot start this exam.', 403);
        }

        return DB::transaction(function () use ($e) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'scheduled') {
                throw new RuleViolation('invalid_state', 'Only a scheduled exam can be started.', 409);
            }
            if ($e->exam_date->toDateString() > $this->today()) {
                throw new RuleViolation('too_early', 'This exam is scheduled for a later date.', 422);
            }
            $e->forceFill(['status' => 'in_progress', 'version' => $e->version + 1])->save();
            $this->log('education.exam.started', $e);

            return $e;
        });
    }

    // ------------------------------------------------------------ roster

    public function rosterChange(User $actor, string $uuid, string $studentUuid, string $action, ?string $reason): Exam
    {
        $e = $this->exam($uuid);
        if (! $this->can($e)['roster']) {
            throw new RuleViolation('forbidden', 'The roster cannot be changed now.', 403);
        }
        $reason = $this->text($reason, 255, true, 'Reason');
        $s = Student::withoutGlobalScopes()->where(['uuid' => $studentUuid, 'company_id' => $e->company_id])->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
        if (! in_array($action, ['add', 'remove'], true)) {
            throw new RuleViolation('invalid_action', 'Choose add or remove.', 422);
        }

        return DB::transaction(function () use ($e, $s, $action, $reason) {
            $row = ExamRoster::query()->where(['exam_id' => $e->id, 'student_id' => $s->id])->first();
            if ($action === 'add') {
                if ($s->course_id !== $e->course_id || $s->branch_id !== $e->branch_id || $s->status !== 'active') {
                    throw new RuleViolation('not_eligible', 'Only an active student of this course and branch can be added.', 422);
                }
                $row ? $row->update(['eligible' => true, 'removed_reason' => null]) : ExamRoster::query()->create(['exam_id' => $e->id, 'student_id' => $s->id, 'student_code' => $s->student_code, 'student_name' => $s->name, 'enrollment_status' => $s->status, 'eligible' => true]);
            } else {
                if (! $row) {
                    throw new RuleViolation('not_found', 'This student is not on the roster.', 404);
                }
                $row->update(['eligible' => false, 'removed_reason' => $reason, 'attendance' => null]);
                ExamMark::query()->where(['exam_id' => $e->id, 'student_id' => $s->id])->delete();
            }
            $e->forceFill(['version' => $e->version + 1])->save();
            $this->log('education.exam.roster_'.$action.'ed', $e, ['student' => $s->student_code, 'reason' => $reason]);

            return $e;
        });
    }

    // ------------------------------------------------------------ marks

    /** Live calculation of one roster student from the saved marks. */
    public function calc(Exam $e, ExamRoster $r, $marks): array
    {
        $cfg = $this->config($e);
        $m = [];
        foreach (($marks[$r->student_id] ?? collect()) as $row) {
            $m[$row->component_id] = ['attendance' => $row->attendance, 'marks' => $row->marks !== null ? (string) $row->marks : null];
        }

        return ResultCalculator::calculate($cfg, $r->attendance, $m);
    }

    private function allMarks(Exam $e)
    {
        return ExamMark::query()->where('exam_id', $e->id)->get()->groupBy('student_id');
    }

    public function sheet(string $uuid): array
    {
        $e = $this->exam($uuid);
        $cfg = $this->config($e);
        $roster = ExamRoster::query()->where('exam_id', $e->id)->where('eligible', true)->orderBy('student_code')->get();
        $marks = $this->allMarks($e);
        $students = Student::withoutGlobalScopes()->whereIn('id', $roster->pluck('student_id'))->get()->keyBy('id');
        $rows = $roster->map(function ($r) use ($e, $marks, $students) {
            $calc = $this->calc($e, $r, $marks);
            $by = ($marks[$r->student_id] ?? collect())->keyBy('component_id');
            $s = $students[$r->student_id] ?? null;

            return ['student' => $s?->uuid, 'student_code' => $r->student_code, 'name' => $r->student_name, 'name_bn' => $s?->name_bn, 'attendance' => $r->attendance, 'remarks' => $r->remarks,
                'marks' => $by->map(fn ($m) => ['attendance' => $m->attendance, 'marks' => $m->marks !== null ? ResultCalculator::s(ResultCalculator::h($m->marks)) : null])->all(),
                'result' => ['outcome' => $calc['outcome'], 'obtained' => $calc['obtained'], 'maximum' => $calc['maximum'], 'percent' => $calc['percent'], 'grade' => $calc['grade'], 'missing' => $calc['missing']]];
        })->values();
        $removed = ExamRoster::query()->where('exam_id', $e->id)->where('eligible', false)->get(['student_code', 'student_name', 'removed_reason']);

        return ['exam' => $this->present($e), 'components' => $cfg['components'], 'rows' => $rows, 'removed' => $removed, 'can' => $this->can($e)];
    }

    /** Saves attendance and marks for some or all students. Whole call is one transaction; invalid input saves nothing. */
    public function saveMarks(User $actor, string $uuid, array $in, bool $submit = false): Exam
    {
        $e0 = $this->exam($uuid);
        if (! $this->can($e0)['marks']) {
            throw new RuleViolation('forbidden', 'You cannot enter marks for this exam now.', 403);
        }

        return DB::transaction(function () use ($actor, $e0, $in, $submit) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e0->id);
            if (! in_array($e->status, ['in_progress', 'completed'], true) || ! in_array($e->result_status, self::EDITABLE_RESULT, true)) {
                throw new RuleViolation('invalid_state', 'Marks cannot be changed now.', 409);
            }
            if (isset($in['version']) && (int) $in['version'] !== $e->version) {
                throw new RuleViolation('stale', 'Someone else saved marks for this exam. Reload before saving.', 409);
            }
            $cfg = $this->config($e);
            $comps = collect($cfg['components'])->keyBy('id');
            $roster = ExamRoster::query()->where(['exam_id' => $e->id, 'eligible' => true])->get()->keyBy(fn ($r) => Student::withoutGlobalScopes()->whereKey($r->student_id)->value('uuid'));
            $touched = 0;
            foreach ((array) ($in['rows'] ?? []) as $row) {
                $r = $roster[(string) ($row['student'] ?? '')] ?? throw new RuleViolation('invalid_student', 'A listed student is not on this exam roster.', 422);
                $att = $row['attendance'] ?? null;
                if ($att === '') {
                    $att = null;
                }
                if ($att !== null && ! in_array($att, self::ATTENDANCE, true)) {
                    throw new RuleViolation('invalid_attendance', 'Attendance must be present, absent or excused.', 422);
                }
                $given = [];
                foreach ((array) ($row['components'] ?? []) as $cm) {
                    $cid = (int) ($cm['id'] ?? 0);
                    $c = $comps[$cid] ?? throw new RuleViolation('invalid_component', 'A mark was sent for a component that is not part of this exam.', 422);
                    $ca = $cm['attendance'] ?? null;
                    if ($ca === '') {
                        $ca = null;
                    }
                    if ($ca !== null && ! in_array($ca, self::ATTENDANCE, true)) {
                        throw new RuleViolation('invalid_attendance', 'Attendance must be present, absent or excused.', 422);
                    }
                    $mk = $this->marks($cm['marks'] ?? null, $c['name'].' marks');
                    if ($mk !== null && ResultCalculator::h($mk) > ResultCalculator::h($c['max'])) {
                        throw new RuleViolation('marks_too_high', $c['name'].': marks cannot be more than '.$c['max'].'.', 422);
                    }
                    if ($mk !== null && ($ca === 'absent' || $ca === 'excused' || $att === 'absent' || $att === 'excused')) {
                        throw new RuleViolation('marks_for_absent', 'An absent or excused student cannot have marks.', 422);
                    }
                    $given[$cid] = [$ca, $mk];
                }
                if ($att === null && array_filter($given, fn ($g) => $g[1] !== null)) {
                    $att = 'present';
                }
                $r->update(['attendance' => $att, 'remarks' => $this->text($row['remarks'] ?? '', 255)]);
                foreach ($given as $cid => [$ca, $mk]) {
                    ExamMark::query()->updateOrCreate(['exam_id' => $e->id, 'student_id' => $r->student_id, 'component_id' => $cid], ['attendance' => $ca, 'marks' => $mk]);
                }
                if ($att === 'absent' || $att === 'excused') {
                    ExamMark::query()->where(['exam_id' => $e->id, 'student_id' => $r->student_id])->update(['marks' => null]);
                }
                $touched++;
            }
            $before = $e->result_status;
            $e->forceFill(['result_status' => $before === 'returned' ? 'returned' : 'entry', 'version' => $e->version + 1])->save();
            $this->log('education.exam.marks_saved', $e, ['students' => $touched]);
            if ($submit) {
                $this->submitLocked($actor, $e);
            }

            return $e;
        });
    }

    private function submitLocked(User $actor, Exam $e): void
    {
        $roster = ExamRoster::query()->where(['exam_id' => $e->id, 'eligible' => true])->get();
        if ($roster->isEmpty()) {
            throw new RuleViolation('no_students', 'There are no students on this exam roster.', 422);
        }
        $marks = $this->allMarks($e);
        $unmarked = $roster->filter(fn ($r) => $r->attendance === null)->count();
        if ($unmarked > 0) {
            throw new RuleViolation('attendance_missing', "Mark exam attendance for every student before submitting ($unmarked left).", 422);
        }
        $from = $e->result_status;
        $e->forceFill(['result_status' => 'submitted', 'status' => 'completed', 'submitted_by' => $actor->id, 'submitted_at' => now(), 'version' => $e->version + 1])->save();
        $this->review($e, 'submit', $from, 'submitted', null, $actor);
        $this->log('education.exam.result_submitted', $e, ['incomplete' => $roster->filter(fn ($r) => $this->calc($e, $r, $marks)['outcome'] === 'incomplete')->count()], ['result_status' => $from]);
        $this->notes->submitted($e);
    }

    public function submit(User $actor, string $uuid): Exam
    {
        $e0 = $this->exam($uuid);
        if (! $this->can($e0)['submit']) {
            throw new RuleViolation('forbidden', 'You cannot submit this result now.', 403);
        }

        return DB::transaction(function () use ($actor, $e0) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e0->id);
            if (! in_array($e->result_status, self::EDITABLE_RESULT, true)) {
                throw new RuleViolation('invalid_state', 'This result was already submitted.', 409);
            }
            $this->submitLocked($actor, $e);

            return $e;
        });
    }

    private function review(Exam $e, string $action, ?string $from, ?string $to, ?string $note, User $by): void
    {
        DB::table('edu_exam_reviews')->insert(['exam_id' => $e->id, 'action' => $action, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => $by->id, 'created_at' => now()]);
    }

    /** Result workflow: review (start), return, approve, publish. Every move is checked against the current state inside a lock. */
    public function workflow(User $actor, string $uuid, string $action, ?string $note = null): Exam
    {
        $e0 = $this->exam($uuid);
        $can = $this->can($e0);
        if (! ($can[$action] ?? false)) {
            $known = in_array($action, ['review', 'return', 'approve', 'publish'], true);
            throw new RuleViolation($known ? 'forbidden' : 'invalid_action', $known ? 'You cannot do this to this result now.' : 'Unknown action.', $known ? 403 : 422);
        }
        $note = $this->text($note, 255, $action === 'return', 'The reason');

        return DB::transaction(function () use ($actor, $e0, $action, $note) {
            $e = Exam::query()->lockForUpdate()->findOrFail($e0->id);
            $from = $e->result_status;
            $allowed = ['review' => ['submitted'], 'return' => ['submitted', 'review', 'approved'], 'approve' => ['submitted', 'review'], 'publish' => ['approved']][$action];
            if (! in_array($from, $allowed, true)) {
                throw new RuleViolation('invalid_state', 'The result is not in a state where this can be done.', 409);
            }
            if ($action === 'approve' && $e->submitted_by === $actor->id) {
                throw new RuleViolation('self_approval', 'You cannot approve a result that you submitted yourself.', 403);
            }
            if ($action === 'approve' || $action === 'publish') {
                $this->assertComplete($e);
            }
            $to = ['review' => 'review', 'return' => 'returned', 'approve' => 'approved', 'publish' => 'published'][$action];
            $fill = ['result_status' => $to, 'version' => $e->version + 1];
            if ($action === 'approve') {
                $fill += ['approved_by' => $actor->id, 'approved_at' => now()];
            }
            if ($action === 'publish') {
                $fill += ['published_by' => $actor->id, 'published_at' => now()];
            }
            $e->forceFill($fill)->save();
            if ($action === 'publish') {
                $this->createResults($e);
            }
            $this->review($e, $action, $from, $to, $note, $actor);
            $this->log('education.exam.result_'.$action, $e, ['result_status' => $to, 'note' => $note], ['result_status' => $from]);
            $this->notes->workflow($e, $action);

            return $e;
        });
    }

    /** Publication and approval need a final outcome for every eligible student. */
    private function assertComplete(Exam $e): void
    {
        $marks = $this->allMarks($e);
        $bad = ExamRoster::query()->where(['exam_id' => $e->id, 'eligible' => true])->get()->filter(fn ($r) => $this->calc($e, $r, $marks)['outcome'] === 'incomplete');
        if ($bad->isNotEmpty()) {
            throw new RuleViolation('incomplete', $bad->count().' student(s) have missing marks or attendance. Complete them (or return the result) first.', 422, ['students' => $bad->pluck('student_code')->values()->all()]);
        }
        $cfg = $this->config($e);
        if ($cfg['ranges'] && ResultCalculator::rangeError(array_map(fn ($r) => ['min_percent' => $r['min'], 'max_percent' => $r['max']], $cfg['ranges'])) !== null) {
            throw new RuleViolation('invalid_grading', 'The grading configuration of this exam is not valid.', 422);
        }
    }

    private function reference(Exam $e, Student $s, int $rev): string
    {
        return strtoupper($e->code.'-'.$s->student_code.'-R'.$rev);
    }

    private function createResults(Exam $e): void
    {
        $marks = $this->allMarks($e);
        foreach (ExamRoster::query()->where(['exam_id' => $e->id, 'eligible' => true])->get() as $r) {
            $calc = $this->calc($e, $r, $marks);
            $s = Student::withoutGlobalScopes()->findOrFail($r->student_id);
            ExamResult::query()->create(['uuid' => (string) Str::ulid(), 'reference' => $this->reference($e, $s, 1), 'company_id' => $e->company_id, 'branch_id' => $e->branch_id, 'exam_id' => $e->id, 'student_id' => $s->id, 'revision' => 1, 'is_current' => true,
                'outcome' => $calc['outcome'], 'attendance' => $r->attendance, 'obtained' => $calc['obtained'], 'maximum' => $calc['maximum'], 'percent' => $calc['percent'], 'grade' => $calc['grade'], 'grade_point' => $calc['grade_point'],
                'components' => $calc['components'], 'published_at' => $e->published_at]);
        }
    }

    // ------------------------------------------------------------ corrections

    public function requestCorrection(User $actor, string $uuid, string $studentUuid, string $reason, array $changes): ExamCorrection
    {
        $e = $this->exam($uuid);
        if (! $this->can($e)['correct']) {
            throw new RuleViolation('forbidden', 'You cannot request a correction for this exam.', 403);
        }
        $reason = $this->text($reason, 255, true, 'Reason');
        $s = Student::withoutGlobalScopes()->where(['uuid' => $studentUuid, 'company_id' => $e->company_id])->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
        $res = ExamResult::query()->where(['exam_id' => $e->id, 'student_id' => $s->id, 'is_current' => true])->first() ?: throw new RuleViolation('not_found', 'This student has no published result in this exam.', 404);
        $cfg = $this->config($e);
        $comps = collect($cfg['components'])->keyBy('id');
        $cur = collect($res->components)->keyBy('id');
        $out = [];
        foreach ($changes as $ch) {
            $cid = (int) ($ch['component'] ?? 0);
            $c = $comps[$cid] ?? throw new RuleViolation('invalid_component', 'Choose a component of this exam.', 422);
            $to = $this->marks($ch['marks'] ?? null, $c['name'].' marks');
            if ($to === null) {
                throw new RuleViolation('invalid_marks', 'Enter the corrected marks.', 422);
            }
            if (ResultCalculator::h($to) > ResultCalculator::h($c['max'])) {
                throw new RuleViolation('marks_too_high', $c['name'].': marks cannot be more than '.$c['max'].'.', 422);
            }
            $from = $cur[$cid]['marks'] ?? null;
            if ($from !== $to) {
                $out[$cid] = ['component_id' => $cid, 'name' => $c['name'], 'from' => $from, 'to' => $to];
            }
        }
        if (! $out) {
            throw new RuleViolation('no_change', 'Nothing is different from the published marks.', 422);
        }
        if (ExamCorrection::query()->where(['exam_id' => $e->id, 'student_id' => $s->id, 'status' => 'pending'])->exists()) {
            throw new RuleViolation('pending_exists', 'A correction for this student is already waiting for a decision.', 409);
        }
        $c = ExamCorrection::query()->create(['company_id' => $e->company_id, 'branch_id' => $e->branch_id, 'exam_id' => $e->id, 'student_id' => $s->id, 'result_id' => $res->id, 'reason' => $reason, 'changes' => array_values($out), 'status' => 'pending', 'requested_by' => $actor->id]);
        $this->log('education.exam.correction_requested', $e, ['student' => $s->student_code, 'changes' => count($out), 'reason' => $reason]);
        $this->notes->correction($e, 'exam_correction_pending');

        return $c;
    }

    public function decideCorrection(User $actor, string $uuid, string $decision, ?string $note): ExamCorrection
    {
        $c = ExamCorrection::query()->where('uuid', $uuid)->first() ?: throw new RuleViolation('not_found', 'Correction not found.', 404);
        $e = $this->exam(Exam::query()->whereKey($c->exam_id)->value('uuid'));
        if (! $this->perm('education.exam.correct_approve', $e)) {
            throw new RuleViolation('forbidden', 'You cannot decide corrections for this exam.', 403);
        }
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw new RuleViolation('invalid_action', 'Choose approve or reject.', 422);
        }
        $note = $this->text($note, 255, $decision === 'reject', 'The reason');

        return DB::transaction(function () use ($actor, $c, $e, $decision, $note) {
            $c = ExamCorrection::query()->lockForUpdate()->findOrFail($c->id);
            if ($c->status !== 'pending') {
                throw new RuleViolation('invalid_state', 'This correction was already decided.', 409);
            }
            if ($c->requested_by === $actor->id) {
                throw new RuleViolation('self_approval', 'You cannot decide your own correction request.', 403);
            }
            $new = null;
            if ($decision === 'approve') {
                $old = ExamResult::query()->lockForUpdate()->findOrFail($c->result_id);
                if (! $old->is_current) {
                    throw new RuleViolation('stale', 'The result changed after this request. Ask for a new correction.', 409);
                }
                foreach ($c->changes as $ch) {
                    ExamMark::query()->updateOrCreate(['exam_id' => $e->id, 'student_id' => $c->student_id, 'component_id' => $ch['component_id']], ['marks' => $ch['to'], 'attendance' => 'present']);
                }
                $r = ExamRoster::query()->where(['exam_id' => $e->id, 'student_id' => $c->student_id])->first();
                $calc = $this->calc($e, $r, $this->allMarks($e));
                $s = Student::withoutGlobalScopes()->findOrFail($c->student_id);
                $rev = $old->revision + 1;
                $old->update(['is_current' => false]);
                $new = ExamResult::query()->create(['uuid' => (string) Str::ulid(), 'reference' => $this->reference($e, $s, $rev), 'company_id' => $e->company_id, 'branch_id' => $e->branch_id, 'exam_id' => $e->id, 'student_id' => $s->id, 'revision' => $rev, 'is_current' => true,
                    'outcome' => $calc['outcome'], 'attendance' => $r->attendance, 'obtained' => $calc['obtained'], 'maximum' => $calc['maximum'], 'percent' => $calc['percent'], 'grade' => $calc['grade'], 'grade_point' => $calc['grade_point'], 'components' => $calc['components'], 'correction_id' => $c->id, 'published_at' => now()]);
            }
            $c->update(['status' => $decision === 'approve' ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note, 'new_result_id' => $new?->id]);
            $this->log('education.exam.correction_'.($decision === 'approve' ? 'approved' : 'rejected'), $e, ['correction' => $c->uuid, 'changes' => $c->changes, 'new_revision' => $new?->revision]);
            $this->notes->correctionDecided($e, $c);

            return $c;
        });
    }

    // ------------------------------------------------------------ retake

    public function createRetake(User $actor, string $uuid, array $in): Exam
    {
        $o = $this->exam($uuid);
        if (! $this->can($o)['retake']) {
            throw new RuleViolation('forbidden', 'A retake can be created only from a published exam you manage.', 403);
        }
        $type = $in['type'] ?? 'retake';
        if (! in_array($type, ['retake', 'improvement'], true)) {
            throw new RuleViolation('invalid_type', 'Choose retake or improvement.', 422);
        }
        $date = $this->date($in['exam_date'] ?? '', 'Exam date');
        $current = ExamResult::query()->where(['exam_id' => $o->id, 'is_current' => true])->get();
        $uuids = array_filter((array) ($in['students'] ?? []));
        $students = Student::withoutGlobalScopes()->whereIn('id', $current->pluck('student_id'))->get();
        $pick = $uuids ? $students->whereIn('uuid', $uuids) : ($type === 'retake' ? $students->filter(fn ($s) => in_array($current->firstWhere('student_id', $s->id)->outcome, ['fail', 'absent'], true)) : collect());
        if ($pick->isEmpty()) {
            throw new RuleViolation('no_students', $type === 'retake' ? 'No student failed or was absent in this exam. Choose students to include.' : 'Choose the students who will improve.', 422);
        }
        $cfg = $o->snapshot ?? $this->config($o);

        return DB::transaction(function () use ($actor, $o, $type, $date, $pick, $cfg, $in) {
            $root = $o->retake_of_exam_id ?: $o->id;
            $data = ['company_id' => $o->company_id, 'branch_id' => $o->branch_id, 'course_id' => $o->course_id, 'batch_id' => $o->batch_id, 'category_id' => $o->category_id, 'grading_policy_id' => $o->grading_policy_id,
                'code' => $this->nextCode(Company::query()->findOrFail($o->company_id)), 'name' => $o->name.' ('.ucfirst($type).')', 'exam_date' => $date, 'start_time' => $this->time($in['start_time'] ?? null), 'end_time' => $this->time($in['end_time'] ?? null),
                'venue' => $o->venue, 'examiner_employee_id' => $o->examiner_employee_id, 'pass_percent' => $o->pass_percent];
            if (($data['start_time'] xor $data['end_time']) || ($data['start_time'] && $data['end_time'] <= $data['start_time'])) {
                throw new RuleViolation('invalid_time', 'Give both times, with the end after the start.', 422);
            }
            $cf = $this->conflicts($data);
            if ($cf) {
                throw new RuleViolation('schedule_conflict', 'This schedule clashes with another exam.', 409, ['conflicts' => $cf]);
            }
            $n = Exam::query()->create($data + ['status' => 'draft', 'result_status' => 'not_started', 'retake_of_exam_id' => $root, 'attempt_type' => $type, 'attempt_no' => Exam::query()->where(fn ($w) => $w->where('id', $root)->orWhere('retake_of_exam_id', $root))->count() + 1, 'created_by' => $actor->id]);
            foreach ($cfg['components'] as $i => $c) {
                ExamComponent::query()->create(['exam_id' => $n->id, 'name' => $c['name'], 'kind' => $c['kind'], 'max_marks' => $c['max'], 'pass_marks' => $c['pass'], 'required' => $c['required'], 'sort_order' => ($i + 1) * 10, 'examiner_employee_id' => $c['examiner_employee_id'] ?? null]);
            }
            $snap = $this->buildSnapshot($n);
            $snap['ranges'] = $cfg['ranges']; // same grading as the original attempt, frozen
            $snap['policy'] = $cfg['policy'];
            $n->forceFill(['status' => 'scheduled', 'snapshot' => $snap, 'finalized_at' => now()])->save();
            foreach ($pick as $s) {
                ExamRoster::query()->create(['exam_id' => $n->id, 'student_id' => $s->id, 'student_code' => $s->student_code, 'student_name' => $s->name, 'enrollment_status' => $s->status, 'eligible' => true]);
            }
            $this->log('education.exam.retake_created', $n, ['original' => $o->code, 'type' => $type, 'students' => $pick->count()]);

            return $n;
        });
    }

    // ------------------------------------------------------------ presenting

    public function present(Exam $e, bool $detail = false): array
    {
        $branch = Branch::query()->find($e->branch_id);
        $course = Course::withoutGlobalScopes()->find($e->course_id);
        $batch = ClassBatch::withoutGlobalScopes()->find($e->batch_id);
        $cat = $e->category_id ? ExamCategory::query()->find($e->category_id) : null;
        $emp = $e->examiner_employee_id ? Employee::withoutGlobalScopes()->find($e->examiner_employee_id) : null;
        $cfg = $this->config($e);
        $out = ['id' => $e->uuid, 'code' => $e->code, 'name' => $e->name, 'status' => $e->status, 'result_status' => $e->result_status, 'exam_date' => $e->exam_date->toDateString(), 'start_time' => $e->start_time, 'end_time' => $e->end_time, 'venue' => $e->venue,
            'branch' => $branch ? ['id' => $branch->uuid, 'name' => $branch->name, 'name_bn' => $branch->name_bn] : null, 'course' => $course ? ['id' => $course->uuid, 'name' => $course->name, 'name_bn' => $course->name_bn] : null,
            'batch' => $batch ? ['id' => $batch->uuid, 'name' => $batch->name, 'code' => $batch->code] : null, 'category' => $cat ? ['id' => $cat->uuid, 'name' => $cat->name, 'name_bn' => $cat->name_bn] : null,
            'examiner' => $emp ? ['id' => $emp->uuid, 'name' => $emp->name, 'name_bn' => $emp->name_bn] : null, 'pass_percent' => number_format((float) $e->pass_percent, 2, '.', ''), 'total_max' => $cfg['total_max'] ?? null,
            'attempt_type' => $e->attempt_type, 'attempt_no' => $e->attempt_no, 'finalized' => (bool) $e->finalized_at, 'version' => $e->version, 'published_at' => $e->published_at?->toIso8601String(), 'cancel_reason' => $e->cancel_reason,
            'students' => ExamRoster::query()->where(['exam_id' => $e->id, 'eligible' => true])->count()];
        if ($detail) {
            $policy = $e->grading_policy_id ? GradingPolicy::query()->find($e->grading_policy_id) : null;
            $retakeOf = $e->retake_of_exam_id ? Exam::query()->find($e->retake_of_exam_id) : null;
            $out += ['instructions' => $e->instructions, 'notes' => $e->notes, 'components' => $cfg['components'], 'ranges' => $cfg['ranges'], 'grading_policy' => $policy ? ['id' => $policy->uuid, 'name' => $policy->name] : null,
                'can' => $this->can($e), 'retake_of' => $retakeOf ? ['id' => $retakeOf->uuid, 'code' => $retakeOf->code, 'name' => $retakeOf->name] : null,
                'retakes' => Exam::query()->where('retake_of_exam_id', $e->retake_of_exam_id ?: $e->id)->where('id', '!=', $e->id)->get(['uuid', 'code', 'name', 'attempt_type', 'attempt_no', 'result_status'])->map(fn ($x) => ['id' => $x->uuid, 'code' => $x->code, 'name' => $x->name, 'type' => $x->attempt_type, 'attempt' => $x->attempt_no, 'result_status' => $x->result_status])->values(),
                'history' => DB::table('edu_exam_reviews')->where('exam_id', $e->id)->orderBy('id')->get()->map(fn ($r) => ['action' => $r->action, 'from' => $r->from_status, 'to' => $r->to_status, 'note' => $r->note, 'at' => CarbonImmutable::parse($r->created_at)->toIso8601String(), 'by' => User::withoutGlobalScopes()->whereKey($r->user_id)->value('name')])->values(),
                'schedule_changes' => DB::table('edu_exam_schedule_changes')->where('exam_id', $e->id)->orderBy('id')->get()->map(fn ($r) => ['from' => $r->old_date.' '.$r->old_start, 'to' => $r->new_date.' '.$r->new_start, 'reason' => $r->reason, 'at' => CarbonImmutable::parse($r->created_at)->toIso8601String()])->values()];
        }

        return $out;
    }

    public function show(string $uuid): array
    {
        return $this->present($this->exam($uuid), true);
    }

    public function roster(string $uuid): array
    {
        $e = $this->exam($uuid);
        $rows = ExamRoster::query()->where('exam_id', $e->id)->orderBy('student_code')->get();
        $st = Student::withoutGlobalScopes()->whereIn('id', $rows->pluck('student_id'))->get()->keyBy('id');

        return $rows->map(fn ($r) => ['student' => $st[$r->student_id]->uuid ?? null, 'student_code' => $r->student_code, 'name' => $r->student_name, 'enrollment_status' => $r->enrollment_status, 'eligible' => (bool) $r->eligible, 'removed_reason' => $r->removed_reason,
            'admission_date' => $st[$r->student_id]->admission_date?->toDateString()])->values()->all();
    }

    public function list(Company $c, array $f): array
    {
        $q = $this->scoped(Exam::query()->where('company_id', $c->id))->orderByDesc('exam_date')->orderByDesc('id');
        $this->filters($q, $c, $f);
        foreach (['status', 'result_status'] as $k) {
            if (! empty($f[$k])) {
                $q->where($k, (string) $f[$k]);
            }
        }
        $per = max(5, min(100, (int) ($f['per_page'] ?? 25)));
        $p = $q->paginate($per, ['*'], 'page', max(1, (int) ($f['page'] ?? 1)));

        return ['data' => collect($p->items())->map(fn ($e) => $this->present($e))->values()->all(), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]];
    }

    /** branch / course / batch / category / examiner / date-range filters (uuids), shared by lists and reports. */
    public function filters($q, Company $c, array $f, string $t = 'edu_exams'): void
    {
        $map = ['branch' => [Branch::class, 'branch_id'], 'course' => [Course::class, 'course_id'], 'batch' => [ClassBatch::class, 'batch_id'], 'category' => [ExamCategory::class, 'category_id']];
        foreach ($map as $k => [$m, $col]) {
            if (! empty($f[$k])) {
                $q->where($t.'.'.$col, $m::withoutGlobalScopes()->where(['uuid' => (string) $f[$k], 'company_id' => $c->id])->value('id') ?: 0);
            }
        }
        if (! empty($f['examiner'])) {
            $q->where($t.'.examiner_employee_id', Employee::withoutGlobalScopes()->where(['uuid' => (string) $f['examiner'], 'company_id' => $c->id])->value('id') ?: 0);
        }
        if (! empty($f['from'])) {
            $q->whereDate($t.'.exam_date', '>=', $this->date($f['from'], 'From date'));
        }
        if (! empty($f['to'])) {
            $q->whereDate($t.'.exam_date', '<=', $this->date($f['to'], 'To date'));
        }
        if (! empty($f['q'])) {
            $s = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['q']).'%';
            $q->where(fn ($w) => $w->where($t.'.name', 'like', $s)->orWhere($t.'.code', 'like', $s));
        }
    }

    /** Dropdown data for the exam form and filters; only records the user may use. */
    public function options(Company $c): array
    {
        $batchQ = ClassBatch::withoutGlobalScopes()->where('company_id', $c->id)->whereIn('status', ['planned', 'running', 'completed']);
        $b = $this->access->branchIds('education.exam.manage');
        if ($b !== null) {
            $batchQ->whereIn('branch_id', $b ?: [0]);
        }
        $batches = $batchQ->orderBy('name')->get();
        $emps = Employee::withoutGlobalScopes()->where('company_id', $c->id)->where('employment_status', 'active')->orderBy('name')->get();
        $manage = $this->access->can('education.exam.manage', $c->id) || $this->access->branchIds('education.exam.manage') !== [];
        $has = fn (string $p) => $this->access->can($p, $c->id) || $this->access->branchIds($p) !== [];

        return ['can' => ['manage' => $manage, 'settings' => $has('education.exam.settings'), 'marks' => $has('education.exam.marks'), 'review' => $has('education.exam.review'), 'approve' => $has('education.exam.approve'), 'publish' => $has('education.exam.publish'),
            'correct' => $has('education.exam.correct'), 'correct_approve' => $has('education.exam.correct_approve'), 'export' => $has('education.exam.export')],
            'branches' => Branch::query()->where(['company_id' => $c->id, 'status' => 'active'])->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(),
            'courses' => Course::withoutGlobalScopes()->whereIn('id', $batches->pluck('course_id')->unique())->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(),
            'batches' => $batches->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'code' => $x->code, 'status' => $x->status, 'branch_id' => Branch::query()->whereKey($x->branch_id)->value('uuid'), 'course_id' => Course::withoutGlobalScopes()->whereKey($x->course_id)->value('uuid')])->values(),
            'categories' => ExamCategory::query()->where(['company_id' => $c->id, 'status' => 'active'])->orderBy('sort_order')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'defaults' => $x->defaults, 'course_ids' => $x->course_ids])->values(),
            'policies' => GradingPolicy::query()->where(['company_id' => $c->id, 'status' => 'active'])->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'is_default' => $x->is_default, 'course_ids' => $x->course_ids])->values(),
            'examiners' => $emps->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(), 'kinds' => self::KINDS];
    }
}
