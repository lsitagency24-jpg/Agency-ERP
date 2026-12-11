<?php

namespace App\Services\Education;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\ExamRoster;
use App\Models\Student;
use App\Models\User;
use App\Services\Crm\CrmReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the exams module: dashboard figures, merit list, marksheet, student history, the 15 reports and in-app notifications.
 * Everything is derived from the exam tables through ExamService::scoped(); nothing is typed in by hand. Only published results are counted in result figures.
 * "Students" (distinct people) and "attempts" (student-exam results) are always reported separately.
 */
class ExamInsights
{
    public const REPORTS = ['schedule', 'register', 'student_result', 'course', 'batch', 'branch', 'instructor_submission', 'pending_marks', 'published', 'passed', 'failed', 'absent', 'merit', 'retakes', 'corrections'];

    public function __construct(private ExamService $exams) {}

    // ------------------------------------------------------------ result figures

    private function resultsQ(Company $c, array $f = [])
    {
        $q = DB::table('edu_exam_results as r')->join('edu_exams as e', 'e.id', '=', 'r.exam_id')->join('edu_students as s', 's.id', '=', 'r.student_id')
            ->where('r.company_id', $c->id)->where('r.is_current', true);
        $this->exams->scoped($q, 'r', 'exam_id');
        $this->exams->filters($q, $c, $f, 'e');
        if (! empty($f['exam'])) {
            $q->where('e.uuid', (string) $f['exam']);
        }
        if (! empty($f['student'])) {
            $q->where('s.uuid', (string) $f['student']);
        }
        if (! empty($f['grade'])) {
            $q->where('r.grade', (string) $f['grade']);
        }
        if (! empty($f['outcome']) && in_array($f['outcome'], ['pass', 'fail', 'absent'], true)) {
            $q->where('r.outcome', $f['outcome']);
        }

        return $q;
    }

    private function tally($q): array
    {
        $r = (clone $q)->selectRaw("count(*) attempts, count(distinct r.student_id) students, sum(case when r.outcome='pass' then 1 else 0 end) pass, sum(case when r.outcome='fail' then 1 else 0 end) fail, sum(case when r.outcome='absent' then 1 else 0 end) absent")->first();
        $p = (int) ($r->pass ?? 0);
        $f = (int) ($r->fail ?? 0);

        return ['attempts' => (int) ($r->attempts ?? 0), 'students' => (int) ($r->students ?? 0), 'pass' => $p, 'fail' => $f, 'absent' => (int) ($r->absent ?? 0), 'pass_rate' => ($p + $f) > 0 ? round($p / ($p + $f) * 100, 1) : null];
    }

    // ------------------------------------------------------------ overview

    public function overview(Company $c, ?string $branchUuid = null): array
    {
        $f = $branchUuid ? ['branch' => $branchUuid] : [];
        $today = $this->exams->today();
        $base = fn () => tap($this->exams->scoped(Exam::query()->where('company_id', $c->id)), fn ($q) => $this->exams->filters($q, $c, $f));
        $cnt = fn ($q) => (int) $q->count();
        $editable = ['not_started', 'entry', 'returned'];
        $res = $this->tally($this->resultsQ($c, $f));
        $pres = fn ($e) => $this->exams->present($e);
        $group = function (string $col, $model) use ($c, $f) {
            $rows = $this->resultsQ($c, $f)->selectRaw("e.$col as gid, count(*) attempts, sum(case when r.outcome='pass' then 1 else 0 end) pass, sum(case when r.outcome='fail' then 1 else 0 end) fail, sum(case when r.outcome='absent' then 1 else 0 end) absent")->groupBy('gid')->get();
            $names = $model::withoutGlobalScopes()->whereIn('id', $rows->pluck('gid'))->get()->keyBy('id');

            return $rows->map(fn ($r) => ['id' => $names[$r->gid]->uuid ?? null, 'name' => $names[$r->gid]->name ?? '—', 'name_bn' => $names[$r->gid]->name_bn ?? null, 'attempts' => (int) $r->attempts, 'pass' => (int) $r->pass, 'fail' => (int) $r->fail, 'absent' => (int) $r->absent,
                'pass_rate' => ($r->pass + $r->fail) > 0 ? round($r->pass / ($r->pass + $r->fail) * 100, 1) : null])->sortBy('name')->values()->all();
        };

        return [
            'cards' => [
                'total' => $cnt($base()), 'upcoming' => $cnt($base()->where('status', 'scheduled')->whereDate('exam_date', '>=', $today)), 'running' => $cnt($base()->where('status', 'in_progress')),
                'completed' => $cnt($base()->where('status', 'completed')), 'cancelled' => $cnt($base()->where('status', 'cancelled')), 'today' => $cnt($base()->whereDate('exam_date', $today)->where('status', '!=', 'cancelled')),
                'marks_pending' => $cnt($base()->whereIn('status', ['in_progress', 'completed'])->whereIn('result_status', $editable)), 'awaiting_review' => $cnt($base()->where('result_status', 'submitted')),
                'awaiting_approval' => $cnt($base()->whereIn('result_status', ['submitted', 'review'])), 'awaiting_publish' => $cnt($base()->where('result_status', 'approved')), 'published' => $cnt($base()->where('result_status', 'published')),
                'passed_students' => $this->distinct($c, $f, 'pass'), 'failed_students' => $this->distinct($c, $f, 'fail'), 'absent_students' => $this->distinct($c, $f, 'absent'),
                'passed_attempts' => $res['pass'], 'failed_attempts' => $res['fail'], 'absent_attempts' => $res['absent'], 'pass_rate' => $res['pass_rate'],
                'pending_corrections' => (int) $this->exams->scoped(DB::table('edu_exam_corrections')->where('company_id', $c->id)->where('status', 'pending'), 'edu_exam_corrections', 'exam_id')->count(),
            ],
            'upcoming' => $base()->where('status', 'scheduled')->whereDate('exam_date', '>=', $today)->orderBy('exam_date')->orderBy('start_time')->limit(8)->get()->map($pres)->values(),
            'recent' => $base()->orderByDesc('id')->limit(8)->get()->map($pres)->values(),
            'pending_marks' => $base()->whereIn('status', ['in_progress', 'completed'])->whereIn('result_status', $editable)->orderBy('exam_date')->limit(8)->get()->map($pres)->values(),
            'pending_approval' => $base()->whereIn('result_status', ['submitted', 'review', 'approved'])->orderBy('submitted_at')->limit(8)->get()->map($pres)->values(),
            'recent_published' => $base()->where('result_status', 'published')->orderByDesc('published_at')->limit(8)->get()->map($pres)->values(),
            'course_wise' => $group('course_id', Course::class), 'batch_wise' => $group('batch_id', ClassBatch::class), 'branch_wise' => $group('branch_id', Branch::class),
        ];
    }

    private function distinct(Company $c, array $f, string $outcome): int
    {
        return (int) (clone $this->resultsQ($c, $f))->where('r.outcome', $outcome)->distinct()->count('r.student_id');
    }

    /** Small block for the Education dashboard; null unless the user can see exams for this company. */
    public function dashboardBlock(Company $c, ?Branch $branch): ?array
    {
        if (! $this->exams->moduleOn($c) || (! $this->hasView($c))) {
            return null;
        }
        $o = $this->overview($c, $branch?->uuid);
        $k = $o['cards'];
        $opts = $this->exams->options($c);

        return ['state' => 'ok', 'upcoming' => $k['upcoming'], 'today' => $k['today'], 'completed' => $k['completed'], 'marks_pending' => $k['marks_pending'], 'awaiting_approval' => $k['awaiting_approval'], 'published' => $k['published'], 'pass_rate' => $k['pass_rate'],
            'passed_attempts' => $k['passed_attempts'], 'failed_attempts' => $k['failed_attempts'], 'pending' => $o['pending_marks'], 'can' => ['create' => $opts['can']['manage'], 'marks' => $opts['can']['marks'], 'review' => $opts['can']['review'] || $opts['can']['approve']]];
    }

    private function hasView(Company $c): bool
    {
        $a = app(\App\Support\Access\AccessService::class);

        return $a->can('education.exam.view', $c->id) || $a->branchIds('education.exam.view') !== [];
    }

    // ------------------------------------------------------------ merit

    public function merit(string $examUuid): array
    {
        $e = $this->exams->exam($examUuid);
        if ($e->result_status !== 'published') {
            throw new RuleViolation('not_published', 'The merit list is available after the results are published.', 409);
        }
        $rows = ExamResult::query()->where(['exam_id' => $e->id, 'is_current' => true])->whereIn('outcome', ['pass', 'fail'])->get();
        $sorted = $rows->sort(function ($a, $b) {
            $x = ResultCalculator::h($a->obtained) * ResultCalculator::h($b->maximum);
            $y = ResultCalculator::h($b->obtained) * ResultCalculator::h($a->maximum);

            return $y <=> $x;
        })->values();
        $st = Student::withoutGlobalScopes()->whereIn('id', $sorted->pluck('student_id'))->get()->keyBy('id');
        $out = [];
        $pos = 0;
        $prev = null;
        foreach ($sorted as $i => $r) {
            if ($prev === null || ResultCalculator::h($prev->obtained) * ResultCalculator::h($r->maximum) !== ResultCalculator::h($r->obtained) * ResultCalculator::h($prev->maximum)) {
                $pos = $i + 1; // equal results share a position; the next position is skipped (1,1,3)
            }
            $prev = $r;
            $s = $st[$r->student_id];
            $out[] = ['position' => $pos, 'student' => $s->uuid, 'student_code' => $s->student_code, 'name' => $s->name, 'obtained' => $r->obtained, 'maximum' => $r->maximum, 'percent' => $r->percent, 'grade' => $r->grade, 'outcome' => $r->outcome];
        }

        return ['exam' => $this->exams->present($e), 'policy' => 'Same exam only. Pass and fail attempts with marks are ranked by exact percentage; equal results share a position and the next position is skipped (1, 1, 3). Absent and incomplete attempts are not ranked.', 'rows' => $out];
    }

    // ------------------------------------------------------------ marksheet and student history

    public function marksheet(string $examUuid, string $studentUuid): array
    {
        $e = $this->exams->exam($examUuid);
        $s = Student::withoutGlobalScopes()->where(['uuid' => $studentUuid, 'company_id' => $e->company_id])->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
        $r = ExamRoster::query()->where(['exam_id' => $e->id, 'student_id' => $s->id, 'eligible' => true])->first() ?: throw new RuleViolation('not_found', 'This student is not on the exam roster.', 404);
        $published = $e->result_status === 'published';
        $res = $published ? ExamResult::query()->where(['exam_id' => $e->id, 'student_id' => $s->id, 'is_current' => true])->first() : null;
        if ($published && ! $res) {
            throw new RuleViolation('not_found', 'No published result for this student.', 404);
        }
        $cfg = $this->exams->config($e);
        $marks = ExamMarkLoad::forStudent($e, $s->id);
        $calc = $res ? ['outcome' => $res->outcome, 'obtained' => $res->obtained, 'maximum' => $res->maximum, 'percent' => $res->percent, 'grade' => $res->grade, 'components' => $res->components] : ResultCalculator::calculate($cfg, $r->attendance, $marks);
        $c = Company::query()->findOrFail($e->company_id);
        $branch = Branch::query()->find($e->branch_id);
        $course = Course::withoutGlobalScopes()->find($e->course_id);
        $batch = ClassBatch::withoutGlobalScopes()->find($e->batch_id);
        $emp = $e->examiner_employee_id ? Employee::withoutGlobalScopes()->find($e->examiner_employee_id) : null;
        $comps = collect($calc['components'] ?? [])->keyBy('id');

        return ['status' => $published ? 'published' : 'unpublished', 'reference' => $res?->reference, 'revision' => $res?->revision, 'published_at' => $res?->published_at?->toIso8601String(),
            'institute' => ['name' => $c->name, 'name_bn' => $c->name_bn, 'address' => $c->address ?? null, 'branch' => $branch?->name, 'branch_bn' => $branch?->name_bn],
            'student' => ['id' => $s->uuid, 'code' => $s->student_code, 'name' => $s->name, 'name_bn' => $s->name_bn, 'has_photo' => (bool) $s->photo_path, 'admission_date' => $s->admission_date?->toDateString(), 'admission_ref' => $s->student_code],
            'course' => $course?->name, 'course_bn' => $course?->name_bn, 'batch' => $batch?->name, 'exam' => ['id' => $e->uuid, 'name' => $e->name, 'code' => $e->code, 'date' => $e->exam_date->toDateString(), 'attempt' => $e->attempt_type, 'attempt_no' => $e->attempt_no],
            'attendance' => $r->attendance, 'components' => collect($cfg['components'])->map(fn ($x) => ['name' => $x['name'], 'max' => $x['max'], 'marks' => $comps[$x['id']]['marks'] ?? null, 'counted' => $comps[$x['id']]['counted'] ?? false, 'attendance' => $comps[$x['id']]['attendance'] ?? null])->values(),
            'total' => ['obtained' => $calc['obtained'], 'maximum' => $calc['maximum'], 'percent' => $calc['percent'], 'grade' => $calc['grade'], 'outcome' => $calc['outcome'], 'missing' => $calc['missing'] ?? []],
            'examiner' => $emp?->name, 'approved_by' => $e->approved_by ? User::withoutGlobalScopes()->whereKey($e->approved_by)->value('name') : null, 'published_by' => $e->published_by ? User::withoutGlobalScopes()->whereKey($e->published_by)->value('name') : null];
    }

    /** All published attempts of one student. policy: separate (default, every attempt), best, latest. */
    public function studentResults(string $studentUuid, string $policy = 'separate'): array
    {
        $s = Student::withoutGlobalScopes()->where('uuid', $studentUuid)->first() ?: throw new RuleViolation('not_found', 'Student not found.', 404);
        $c = Company::query()->findOrFail($s->company_id);
        $this->exams->company($c->uuid);
        $rows = $this->exams->scoped(ExamResult::query()->where(['student_id' => $s->id, 'is_current' => true]), 'edu_exam_results', 'exam_id')->orderByDesc('id')->get();
        $exams = Exam::query()->whereIn('id', $rows->pluck('exam_id'))->get()->keyBy('id');
        $courses = Course::withoutGlobalScopes()->whereIn('id', $exams->pluck('course_id'))->get()->keyBy('id');
        $batches = ClassBatch::withoutGlobalScopes()->whereIn('id', $exams->pluck('batch_id'))->get()->keyBy('id');
        $items = $rows->map(function ($r) use ($exams, $courses, $batches) {
            $e = $exams[$r->exam_id];

            return ['exam' => ['id' => $e->uuid, 'name' => $e->name, 'code' => $e->code, 'date' => $e->exam_date->toDateString()], 'course' => $courses[$e->course_id]->name ?? null, 'course_id' => $courses[$e->course_id]->uuid ?? null, 'batch' => $batches[$e->batch_id]->name ?? null,
                'attempt_type' => $e->attempt_type, 'attempt_no' => $e->attempt_no, 'root' => $e->retake_of_exam_id ?: $e->id, 'outcome' => $r->outcome, 'obtained' => $r->obtained, 'maximum' => $r->maximum, 'percent' => $r->percent, 'grade' => $r->grade, 'revision' => $r->revision,
                'reference' => $r->reference, 'published_at' => $r->published_at?->toIso8601String(), 'components' => $r->components];
        })->values();
        if (in_array($policy, ['best', 'latest'], true)) {
            $items = $items->groupBy('root')->map(fn ($g) => $policy === 'latest' ? $g->sortByDesc('attempt_no')->first() : $g->sort(fn ($a, $b) => (float) $b['percent'] <=> (float) $a['percent'] ?: $b['attempt_no'] <=> $a['attempt_no'])->first())->values();
        }
        $all = $rows;

        return ['policy' => $policy, 'summary' => ['attempts' => $all->count(), 'published' => $all->count(), 'passed' => $all->where('outcome', 'pass')->count(), 'failed' => $all->where('outcome', 'fail')->count(), 'absent' => $all->where('outcome', 'absent')->count(),
            'completed_exams' => $exams->whereIn('status', ['completed'])->count(), 'retakes' => $exams->where('attempt_type', '!=', 'regular')->count()], 'items' => $items->all()];
    }

    /** Data contract for the future Certificate module (read only; nothing here decides eligibility). */
    public function certificateContract(string $studentUuid): array
    {
        $r = $this->studentResults($studentUuid, 'separate');
        $s = Student::withoutGlobalScopes()->where('uuid', $studentUuid)->first();

        return ['student_id' => $s->uuid, 'student_code' => $s->student_code, 'course_status' => $s->status, 'eligibility' => 'not_determined (no approved certificate policy yet)',
            'results' => array_map(fn ($i) => ['course' => $i['course_id'], 'exam' => $i['exam']['id'], 'result_reference' => $i['reference'], 'revision' => $i['revision'], 'outcome' => $i['outcome'], 'grade' => $i['grade'], 'published_at' => $i['published_at']], $r['items'])];
    }

    // ------------------------------------------------------------ reports

    private function page($q, array $f): array
    {
        $per = max(5, min(200, (int) ($f['per_page'] ?? 25)));
        $total = (int) (clone $q)->count();
        $rows = $q->forPage(max(1, (int) ($f['page'] ?? 1)), $per)->get();

        return [$rows, ['total' => $total, 'page' => max(1, (int) ($f['page'] ?? 1)), 'last_page' => max(1, (int) ceil($total / $per))]];
    }

    /** One report. With $all = true (CSV) the pagination is lifted up to 5000 rows. */
    public function report(Company $c, string $type, array $f, bool $all = false): array
    {
        if (! in_array($type, self::REPORTS, true)) {
            throw new RuleViolation('invalid_report', 'Unknown report.', 422);
        }
        if ($all) {
            $f['page'] = 1;
            $f['per_page'] = 5000;
        }
        $f['per_page'] = min((int) ($f['per_page'] ?? 25), $all ? 5000 : 200);
        $examQ = fn () => tap($this->exams->scoped(Exam::query()->where('company_id', $c->id)), fn ($q) => $this->exams->filters($q, $c, $f));
        $cols = [];
        $summary = null;
        switch ($type) {
            case 'schedule':
            case 'register':
            case 'published':
            case 'retakes':
            case 'pending_marks':
                $q = $examQ();
                if ($type === 'schedule') {
                    $q->where('status', '!=', 'cancelled')->orderBy('exam_date')->orderBy('start_time');
                } elseif ($type === 'published') {
                    $q->where('result_status', 'published')->orderByDesc('published_at');
                } elseif ($type === 'retakes') {
                    $q->whereNotNull('retake_of_exam_id')->orderByDesc('exam_date');
                } elseif ($type === 'pending_marks') {
                    $q->whereIn('status', ['in_progress', 'completed'])->whereIn('result_status', ExamService::EDITABLE_RESULT)->orderBy('exam_date');
                } else {
                    $q->orderByDesc('exam_date');
                }
                foreach (['status', 'result_status'] as $k) {
                    if (! empty($f[$k]) && $type !== 'pending_marks') {
                        $q->where($k, (string) $f[$k]);
                    }
                }
                [$rows, $meta] = $this->page($q, $f);
                $cols = ['code', 'name', 'exam_date', 'time', 'course', 'batch', 'branch', 'examiner', 'venue', 'status', 'result_status', 'students', 'published_at'];
                $orig = $type === 'retakes' ? Exam::query()->whereIn('id', $rows->pluck('retake_of_exam_id'))->get()->keyBy('id') : collect();
                $data = $rows->map(function ($e) use ($orig, $type) {
                    $p = $this->exams->present($e);

                    return ['code' => $p['code'], 'name' => $p['name'].($type === 'retakes' ? ' ← '.($orig[$e->retake_of_exam_id]->code ?? '') : ''), 'exam_date' => $p['exam_date'], 'time' => trim(($p['start_time'] ?? '').($p['end_time'] ? '–'.$p['end_time'] : '')), 'course' => $p['course']['name'] ?? null, 'batch' => $p['batch']['name'] ?? null,
                        'branch' => $p['branch']['name'] ?? null, 'examiner' => $p['examiner']['name'] ?? null, 'venue' => $p['venue'], 'status' => $p['status'], 'result_status' => $p['result_status'], 'students' => $p['students'], 'published_at' => $p['published_at']];
                })->values()->all();
                break;
            case 'student_result':
            case 'passed':
            case 'failed':
            case 'absent':
                $q = $this->resultsQ($c, $f + ($type !== 'student_result' ? ['outcome' => ['passed' => 'pass', 'failed' => 'fail', 'absent' => 'absent'][$type]] : []));
                $summary = $this->tally($q);
                $q->orderBy('e.exam_date', 'desc')->orderBy('s.student_code')->select('r.*', 'e.name as exam_name', 'e.code as exam_code', 'e.course_id', 'e.batch_id', 's.student_code', 's.name as student_name');
                [$rows, $meta] = $this->page($q, $f);
                $co = Course::withoutGlobalScopes()->whereIn('id', $rows->pluck('course_id'))->get()->keyBy('id');
                $ba = ClassBatch::withoutGlobalScopes()->whereIn('id', $rows->pluck('batch_id'))->get()->keyBy('id');
                $cols = ['student_code', 'student_name', 'exam_name', 'course', 'batch', 'obtained', 'maximum', 'percent', 'grade', 'outcome', 'reference'];
                $data = $rows->map(fn ($r) => ['student_code' => $r->student_code, 'student_name' => $r->student_name, 'exam_name' => $r->exam_name, 'course' => $co[$r->course_id]->name ?? null, 'batch' => $ba[$r->batch_id]->name ?? null,
                    'obtained' => $r->obtained, 'maximum' => $r->maximum, 'percent' => $r->percent, 'grade' => $r->grade, 'outcome' => $r->outcome, 'reference' => $r->reference])->values()->all();
                break;
            case 'course':
            case 'batch':
            case 'branch':
                $col = ['course' => 'course_id', 'batch' => 'batch_id', 'branch' => 'branch_id'][$type];
                $model = ['course' => Course::class, 'batch' => ClassBatch::class, 'branch' => Branch::class][$type];
                $q = $this->resultsQ($c, $f);
                $summary = $this->tally($q);
                $g = (clone $q)->selectRaw("e.$col as gid, count(distinct e.id) exams, count(*) attempts, count(distinct r.student_id) students, sum(case when r.outcome='pass' then 1 else 0 end) pass, sum(case when r.outcome='fail' then 1 else 0 end) fail, sum(case when r.outcome='absent' then 1 else 0 end) absent")->groupBy('gid')->get();
                $names = $model::withoutGlobalScopes()->whereIn('id', $g->pluck('gid'))->get()->keyBy('id');
                $cols = ['name', 'exams', 'students', 'attempts', 'pass', 'fail', 'absent', 'pass_rate'];
                $data = $g->map(fn ($r) => ['name' => $names[$r->gid]->name ?? '—', 'exams' => (int) $r->exams, 'students' => (int) $r->students, 'attempts' => (int) $r->attempts, 'pass' => (int) $r->pass, 'fail' => (int) $r->fail, 'absent' => (int) $r->absent,
                    'pass_rate' => ($r->pass + $r->fail) > 0 ? round($r->pass / ($r->pass + $r->fail) * 100, 1) : null])->sortBy('name')->values()->all();
                $meta = ['total' => count($data), 'page' => 1, 'last_page' => 1];
                break;
            case 'instructor_submission':
                $rows = $examQ()->where('status', '!=', 'cancelled')->get();
                $emps = Employee::withoutGlobalScopes()->whereIn('id', $rows->pluck('examiner_employee_id')->filter())->get()->keyBy('id');
                $cols = ['examiner', 'exams', 'submitted', 'pending', 'returned', 'published'];
                $data = $rows->groupBy(fn ($e) => $e->examiner_employee_id ?: 0)->map(fn ($g, $id) => ['examiner' => $id ? ($emps[$id]->name ?? '—') : null, 'exams' => $g->count(),
                    'submitted' => $g->whereIn('result_status', ['submitted', 'review', 'approved', 'published'])->count(), 'pending' => $g->whereIn('result_status', ['not_started', 'entry'])->count(), 'returned' => $g->where('result_status', 'returned')->count(), 'published' => $g->where('result_status', 'published')->count()])->values()->all();
                $meta = ['total' => count($data), 'page' => 1, 'last_page' => 1];
                break;
            case 'merit':
                if (empty($f['exam'])) {
                    throw new RuleViolation('exam_required', 'Choose an exam for the merit list.', 422);
                }
                $m = $this->merit((string) $f['exam']);
                $cols = ['position', 'student_code', 'name', 'obtained', 'maximum', 'percent', 'grade', 'outcome'];
                $data = $m['rows'];
                $meta = ['total' => count($data), 'page' => 1, 'last_page' => 1];
                break;
            case 'corrections':
                $q = $this->exams->scoped(DB::table('edu_exam_corrections as k')->join('edu_exams as e', 'e.id', '=', 'k.exam_id')->join('edu_students as s', 's.id', '=', 'k.student_id')->where('k.company_id', $c->id), 'k', 'exam_id');
                $this->exams->filters($q, $c, $f, 'e');
                if (! empty($f['status'])) {
                    $q->where('k.status', (string) $f['status']);
                }
                $q->orderByDesc('k.id')->select('k.*', 'e.name as exam_name', 's.student_code', 's.name as student_name');
                [$rows, $meta] = $this->page($q, $f);
                $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('requested_by')->merge($rows->pluck('decided_by'))->filter())->get()->keyBy('id');
                $cols = ['exam_name', 'student_code', 'student_name', 'reason', 'status', 'requested_by', 'requested_at', 'decided_by', 'decided_at'];
                $data = $rows->map(fn ($r) => ['exam_name' => $r->exam_name, 'student_code' => $r->student_code, 'student_name' => $r->student_name, 'reason' => $r->reason, 'status' => $r->status, 'requested_by' => $users[$r->requested_by]->name ?? null,
                    'requested_at' => $r->created_at, 'decided_by' => $users[$r->decided_by]->name ?? null, 'decided_at' => $r->decided_at])->values()->all();
                break;
        }

        return ['type' => $type, 'columns' => $cols, 'rows' => $data, 'meta' => $meta, 'summary' => $summary];
    }

    /** CSV text for a report (all rows up to 5000). Every cell passes the formula-injection guard. */
    public function csv(Company $c, string $type, array $f): string
    {
        $r = $this->report($c, $type, $f, true);
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, $r['columns']);
        foreach ($r['rows'] as $row) {
            fputcsv($h, array_map(fn ($k) => CrmReportService::safeCell($row[$k] ?? null), $r['columns']));
        }
        rewind($h);

        return stream_get_contents($h);
    }

    // ------------------------------------------------------------ notifications

    /** Create the reminders that are due for this user now: upcoming exams, marks pending, results waiting for their review or approval. */
    public function syncFor(User $u, Company $c): void
    {
        $n = app(ExamNotifier::class);
        $today = CarbonImmutable::now('Asia/Dhaka');
        $own = $this->exams->ownExamIds();
        $mine = Exam::query()->where('company_id', $c->id)->whereIn('id', $own ?: [0])->get();
        foreach ($mine as $e) {
            $meta = ['exam' => $e->uuid, 'name' => $e->name, 'code' => $e->code];
            if ($e->status === 'scheduled' && $e->exam_date->toDateString() >= $today->toDateString() && $e->exam_date->toDateString() <= $today->addDays(3)->toDateString()) {
                $n->push($u->id, $c->id, 'exam_upcoming', 'eu:'.$e->id.':'.$e->exam_date->toDateString(), $meta);
            }
            if (in_array($e->status, ['in_progress', 'completed'], true) && in_array($e->result_status, ExamService::EDITABLE_RESULT, true)) {
                $n->push($u->id, $c->id, 'exam_marks_pending', 'emp:'.$e->id, $meta);
            }
        }
        $acc = app(\App\Support\Access\AccessService::class);
        $watch = ['education.exam.review' => ['submitted', 'exam_awaiting_review'], 'education.exam.approve' => ['review', 'exam_awaiting_approval'], 'education.exam.publish' => ['approved', 'exam_ready_publish']];
        foreach ($watch as $perm => [$st, $type]) {
            if (! $acc->can($perm, $c->id) && $acc->branchIds($perm) === []) {
                continue;
            }
            $q = $this->exams->scoped(Exam::query()->where(['company_id' => $c->id, 'result_status' => $st]));
            if ($type === 'exam_awaiting_approval') {
                $q = $this->exams->scoped(Exam::query()->where('company_id', $c->id)->whereIn('result_status', ['submitted', 'review']));
            }
            foreach ($q->limit(30)->get() as $e) {
                if ($acc->can($perm, $c->id, $e->branch_id)) {
                    $n->push($u->id, $c->id, $type, $type.':'.$e->id.':'.$e->version, ['exam' => $e->uuid, 'name' => $e->name, 'code' => $e->code]);
                }
            }
        }
        if ($acc->can('education.exam.correct_approve', $c->id) || $acc->branchIds('education.exam.correct_approve') !== []) {
            foreach ($this->exams->scoped(DB::table('edu_exam_corrections')->where(['company_id' => $c->id, 'status' => 'pending']), 'edu_exam_corrections', 'exam_id')->limit(30)->get() as $k) {
                $e = Exam::query()->find($k->exam_id);
                if ($e && $acc->can('education.exam.correct_approve', $c->id, $e->branch_id)) {
                    $n->push($u->id, $c->id, 'exam_correction_pending', 'ecp:'.$k->id, ['exam' => $e->uuid, 'name' => $e->name, 'code' => $e->code]);
                }
            }
        }
    }

    public function notifications(User $u, Company $c): array
    {
        $this->syncFor($u, $c);
        $rows = DB::table('crm_notifications')->where('user_id', $u->id)->where('company_id', $c->id)->where('type', 'like', 'exam\\_%')->orderByDesc('id')->limit(40)->get();
        $items = $rows->map(fn ($r) => ['id' => $r->uuid, 'type' => $r->type, 'meta' => json_decode($r->meta ?: '{}', true), 'read' => $r->read_at !== null, 'at' => CarbonImmutable::parse($r->created_at)->toIso8601String()])->values()->all();

        return ['items' => $items, 'unread' => count(array_filter($items, fn ($i) => ! $i['read']))];
    }

    public function markRead(User $u, Company $c): int
    {
        return DB::table('crm_notifications')->where('user_id', $u->id)->where('company_id', $c->id)->where('type', 'like', 'exam\\_%')->whereNull('read_at')->update(['read_at' => now()]);
    }
}
