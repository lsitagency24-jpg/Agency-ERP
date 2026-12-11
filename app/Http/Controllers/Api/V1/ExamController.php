<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Education\ExamInsights;
use App\Services\Education\ExamService;
use App\Services\Education\ExamSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** LSIT-010F-01 exams and results. Thin: every rule lives in ExamService, ExamInsights and ExamSettings. */
class ExamController extends Controller
{
    public function __construct(private ExamService $exams, private ExamInsights $insights, private ExamSettings $settings) {}

    private function company(Request $r, string $perm = 'education.exam.view')
    {
        return $this->exams->company((string) $r->query('company', $r->input('company', '')), $perm);
    }

    private function ok($d, int $s = 200): JsonResponse
    {
        return response()->json(['data' => $d], $s);
    }

    public function options(Request $r): JsonResponse
    {
        return $this->ok($this->exams->options($this->company($r)));
    }

    public function overview(Request $r): JsonResponse
    {
        return $this->ok($this->insights->overview($this->company($r), $r->query('branch')));
    }

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->exams->list($this->company($r), $r->query()));
    }

    public function store(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26'], 'batch' => ['required', 'string', 'size:26'], 'course' => ['nullable', 'string', 'size:26'], 'category' => ['nullable', 'string', 'size:26'],
            'grading_policy' => ['nullable', 'string', 'size:26'], 'code' => ['nullable', 'string', 'max:40'], 'name' => ['required', 'string', 'max:160'], 'exam_date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['nullable', 'string', 'max:5'],
            'end_time' => ['nullable', 'string', 'max:5'], 'venue' => ['nullable', 'string', 'max:120'], 'examiner' => ['nullable', 'string', 'size:26'], 'pass_percent' => ['nullable', 'numeric'], 'instructions' => ['nullable', 'string', 'max:3000'],
            'notes' => ['nullable', 'string', 'max:3000'], 'schedule' => ['nullable', 'boolean'], 'components' => ['required', 'array', 'min:1', 'max:12'], 'components.*.name' => ['required', 'string', 'max:80'], 'components.*.kind' => ['nullable', 'string', 'max:12'],
            'components.*.max_marks' => ['required'], 'components.*.pass_marks' => ['nullable'], 'components.*.required' => ['nullable', 'boolean'], 'components.*.examiner' => ['nullable', 'string', 'size:26']]);

        return $this->ok($this->exams->present($this->exams->create($r->user(), $in), true), 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['branch' => ['nullable', 'string', 'size:26'], 'batch' => ['nullable', 'string', 'size:26'], 'category' => ['nullable', 'string', 'size:26'], 'grading_policy' => ['nullable', 'string', 'size:26'], 'code' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:160'], 'exam_date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['nullable', 'string', 'max:5'], 'end_time' => ['nullable', 'string', 'max:5'], 'venue' => ['nullable', 'string', 'max:120'],
            'examiner' => ['nullable', 'string', 'size:26'], 'pass_percent' => ['nullable', 'numeric'], 'instructions' => ['nullable', 'string', 'max:3000'], 'notes' => ['nullable', 'string', 'max:3000'], 'version' => ['nullable', 'integer'],
            'components' => ['nullable', 'array', 'max:12'], 'components.*.name' => ['required', 'string', 'max:80'], 'components.*.kind' => ['nullable', 'string', 'max:12'], 'components.*.max_marks' => ['required'], 'components.*.pass_marks' => ['nullable'],
            'components.*.required' => ['nullable', 'boolean'], 'components.*.examiner' => ['nullable', 'string', 'size:26']]);

        return $this->ok($this->exams->present($this->exams->update($r->user(), $id, $in), true));
    }

    public function show(string $id): JsonResponse
    {
        return $this->ok($this->exams->show($id));
    }

    public function roster(string $id): JsonResponse
    {
        return $this->ok($this->exams->roster($id));
    }

    public function rosterChange(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['student' => ['required', 'string', 'size:26'], 'action' => ['required', 'string', 'max:8'], 'reason' => ['required', 'string', 'max:255']]);

        return $this->ok($this->exams->present($this->exams->rosterChange($r->user(), $id, $in['student'], $in['action'], $in['reason']), true));
    }

    public function schedule(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->exams->present($this->exams->scheduleById($r->user(), $id), true));
    }

    public function reschedule(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['exam_date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['nullable', 'string', 'max:5'], 'end_time' => ['nullable', 'string', 'max:5'], 'reason' => ['required', 'string', 'max:255']]);

        return $this->ok($this->exams->present($this->exams->reschedule($r->user(), $id, $in), true));
    }

    public function cancel(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->ok($this->exams->present($this->exams->cancel($r->user(), $id, $in['reason']), true));
    }

    public function start(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->exams->present($this->exams->start($r->user(), $id), true));
    }

    public function sheet(string $id): JsonResponse
    {
        return $this->ok($this->exams->sheet($id));
    }

    public function saveMarks(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['version' => ['nullable', 'integer'], 'submit' => ['nullable', 'boolean'], 'rows' => ['required', 'array', 'max:500'], 'rows.*.student' => ['required', 'string', 'size:26'], 'rows.*.attendance' => ['nullable', 'string', 'max:10'],
            'rows.*.remarks' => ['nullable', 'string', 'max:255'], 'rows.*.components' => ['nullable', 'array', 'max:12'], 'rows.*.components.*.id' => ['required', 'integer'], 'rows.*.components.*.attendance' => ['nullable', 'string', 'max:10'], 'rows.*.components.*.marks' => ['nullable']]);
        $e = $this->exams->saveMarks($r->user(), $id, $in, (bool) ($in['submit'] ?? false));

        return $this->ok($this->exams->present($e, true));
    }

    public function submit(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->exams->present($this->exams->submit($r->user(), $id), true));
    }

    public function workflow(Request $r, string $id, string $action): JsonResponse
    {
        $in = $r->validate(['note' => ['nullable', 'string', 'max:255']]);

        return $this->ok($this->exams->present($this->exams->workflow($r->user(), $id, $action, $in['note'] ?? null), true));
    }

    public function results(string $id): JsonResponse
    {
        $e = $this->exams->exam($id);
        $s = $this->exams->sheet($id);
        $published = $e->result_status === 'published';

        return $this->ok(['exam' => $s['exam'], 'published' => $published, 'rows' => $s['rows'], 'can' => $s['can']]);
    }

    public function merit(string $id): JsonResponse
    {
        return $this->ok($this->insights->merit($id));
    }

    public function marksheet(string $id, string $student): JsonResponse
    {
        return $this->ok($this->insights->marksheet($id, $student));
    }

    public function retake(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['type' => ['nullable', 'string', 'max:12'], 'exam_date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['nullable', 'string', 'max:5'], 'end_time' => ['nullable', 'string', 'max:5'], 'students' => ['nullable', 'array', 'max:500'], 'students.*' => ['string', 'size:26']]);

        return $this->ok($this->exams->present($this->exams->createRetake($r->user(), $id, $in), true), 201);
    }

    public function correctionStore(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['student' => ['required', 'string', 'size:26'], 'reason' => ['required', 'string', 'max:255'], 'changes' => ['required', 'array', 'min:1', 'max:12'], 'changes.*.component' => ['required', 'integer'], 'changes.*.marks' => ['required']]);
        $c = $this->exams->requestCorrection($r->user(), $id, $in['student'], $in['reason'], $in['changes']);

        return $this->ok(['id' => $c->uuid, 'status' => $c->status], 201);
    }

    public function corrections(Request $r): JsonResponse
    {
        $c = $this->company($r);

        return $this->ok($this->insights->report($c, 'corrections', $r->query())['rows']);
    }

    public function correctionDecide(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['decision' => ['required', 'string', 'max:8'], 'note' => ['nullable', 'string', 'max:255']]);
        $c = $this->exams->decideCorrection($r->user(), $id, $in['decision'], $in['note'] ?? null);

        return $this->ok(['id' => $c->uuid, 'status' => $c->status]);
    }

    public function correctionList(Request $r): JsonResponse
    {
        $c = $this->company($r);
        $q = \App\Models\ExamCorrection::query()->where('company_id', $c->id);
        $this->exams->scoped($q, 'edu_exam_corrections', 'exam_id');
        if ($r->query('status')) {
            $q->where('status', (string) $r->query('status'));
        }
        $rows = $q->orderByDesc('id')->limit(100)->get();
        $exams = \App\Models\Exam::query()->whereIn('id', $rows->pluck('exam_id'))->get()->keyBy('id');
        $st = \App\Models\Student::withoutGlobalScopes()->whereIn('id', $rows->pluck('student_id'))->get()->keyBy('id');
        $us = \App\Models\User::withoutGlobalScopes()->whereIn('id', $rows->pluck('requested_by'))->get()->keyBy('id');

        return $this->ok($rows->map(fn ($k) => ['id' => $k->uuid, 'exam' => ['id' => $exams[$k->exam_id]->uuid, 'name' => $exams[$k->exam_id]->name, 'code' => $exams[$k->exam_id]->code], 'student' => ['code' => $st[$k->student_id]->student_code, 'name' => $st[$k->student_id]->name],
            'reason' => $k->reason, 'changes' => $k->changes, 'status' => $k->status, 'requested_by' => $us[$k->requested_by]->name ?? null, 'decision_note' => $k->decision_note, 'created_at' => $k->created_at?->toIso8601String(),
            'can_decide' => $k->status === 'pending' && app(\App\Support\Access\AccessService::class)->can('education.exam.correct_approve', $k->company_id, $k->branch_id) && $k->requested_by !== $r->user()->id])->values());
    }

    public function report(Request $r, string $type): Response
    {
        $c = $this->company($r);
        if ($r->query('format') === 'csv') {
            $this->company($r, 'education.exam.export');
            $csv = $this->insights->csv($c, $type, $r->query());
            app(\App\Services\AuditLogger::class)->record('education.exam.report_exported', ['company_id' => $c->id, 'subject_type' => 'exam_report', 'subject_id' => $type, 'new' => ['filters' => array_keys($r->query())]]);

            return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="exam-'.$type.'.csv"']);
        }

        return $this->ok($this->insights->report($c, $type, $r->query()));
    }

    public function studentResults(Request $r, string $id): JsonResponse
    {
        return $this->ok($this->insights->studentResults($id, (string) $r->query('policy', 'separate')));
    }

    public function certificateContract(string $id): JsonResponse
    {
        return $this->ok($this->insights->certificateContract($id));
    }

    public function notifications(Request $r): JsonResponse
    {
        return $this->ok($this->insights->notifications($r->user(), $this->company($r)));
    }

    public function notificationsRead(Request $r): JsonResponse
    {
        return $this->ok(['marked' => $this->insights->markRead($r->user(), $this->company($r))]);
    }

    // settings
    public function categories(Request $r): JsonResponse
    {
        return $this->ok($this->settings->categories($this->company($r)));
    }

    public function categorySave(Request $r, ?string $id = null): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'name' => ['required', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:30'], 'sort_order' => ['nullable', 'integer'],
            'courses' => ['nullable', 'array'], 'courses.*' => ['string', 'size:26'], 'defaults' => ['nullable', 'array']]);

        return $this->ok($this->settings->saveCategory($in['company'], $id, $in), $id ? 200 : 201);
    }

    public function categoryArchive(Request $r, string $id, string $mode): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26']]);

        return $this->ok($this->settings->archiveCategory($in['company'], $id, $mode === 'archive'));
    }

    public function policies(Request $r): JsonResponse
    {
        return $this->ok($this->settings->policies($this->company($r)));
    }

    public function policySave(Request $r, ?string $id = null): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'name' => ['required', 'string', 'max:120'], 'effective_from' => ['nullable', 'date_format:Y-m-d'], 'is_default' => ['nullable', 'boolean'], 'courses' => ['nullable', 'array'], 'courses.*' => ['string', 'size:26'],
            'ranges' => ['required', 'array', 'min:1', 'max:20'], 'ranges.*.min' => ['required'], 'ranges.*.max' => ['required'], 'ranges.*.grade' => ['required', 'string', 'max:12'], 'ranges.*.point' => ['nullable'], 'ranges.*.is_pass' => ['nullable', 'boolean']]);

        return $this->ok($this->settings->savePolicy($in['company'], $id, $in), $id ? 200 : 201);
    }

    public function policyArchive(Request $r, string $id, string $mode): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26']]);

        return $this->ok($this->settings->archivePolicy($in['company'], $id, $mode === 'archive'));
    }
}
