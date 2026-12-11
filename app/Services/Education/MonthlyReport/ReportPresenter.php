<?php

namespace App\Services\Education\MonthlyReport;

use App\Models\Branch;
use App\Models\Company;
use App\Models\MrReport;
use App\Models\MrTemplate;
use App\Models\User;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read side of the monthly report: list rows, detail, the CEO inbox counts. Every list goes through MonthlyReportService::scoped. */
class ReportPresenter
{
    public function __construct(private MonthlyReportService $svc, private AccessService $access) {}

    private function names(array $ids): array
    {
        return $ids ? User::query()->whereIn('id', array_unique($ids))->pluck('name', 'id')->all() : [];
    }

    /** Income, expense and profit from the template's "totals" section (null when the template has none). */
    public function totals(MrReport $r): array
    {
        $row = $r->data['totals']['rows'][0]['cells'] ?? null;
        $row = $row ? (array) $row : [];

        return ['income' => $row['income'] ?? null, 'expense' => $row['expense'] ?? null, 'profit' => $row['profit'] ?? null];
    }

    public function summary(MrReport $r, array $co, array $br, array $users): array
    {
        $locked = $r->status !== 'draft';

        return ['id' => $r->uuid, 'reference' => $r->reference, 'company' => $co[$r->company_id] ?? null, 'branch' => $br[$r->branch_id] ?? null, 'year' => $r->year, 'month' => $r->month,
            'status' => $r->status, 'revision' => $r->revision, 'locked' => $locked, 'submitted_at' => $r->submitted_at?->toIso8601String(), 'approved_at' => $r->approved_at?->toIso8601String(),
            'responsible' => $users[$r->responsible_user_id] ?? null, 'prepared_by' => $users[$r->prepared_by] ?? null, 'totals' => $this->totals($r),
            'totals_source' => 'Management-declared figures from the report (system filled unless edited).', 'template_version' => (int) DB::table('mr_template_versions')->where('id', $r->template_version_id)->value('version'),
            'can_edit' => $this->svc->canEditDraft($r)];
    }

    private function lookups($rows): array
    {
        $co = Company::withoutGlobalScopes()->whereIn('id', $rows->pluck('company_id')->unique())->get()->mapWithKeys(fn ($c) => [$c->id => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn]])->all();
        $br = Branch::withoutGlobalScopes()->whereIn('id', $rows->pluck('branch_id')->unique())->get()->mapWithKeys(fn ($b) => [$b->id => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn, 'address' => $b->address]])->all();
        $us = $this->names($rows->pluck('responsible_user_id')->merge($rows->pluck('prepared_by'))->filter()->all());

        return [$co, $br, $us];
    }

    /** Filtered list (also used by the CEO inbox). Filters: company, branch, year, month, status, manager, per_page. */
    public function list(string $perm, array $f): array
    {
        $q = $this->svc->scoped(MrReport::query(), $perm);
        if (! empty($f['company'])) {
            $q->whereIn('company_id', Company::withoutGlobalScopes()->where('uuid', $f['company'])->pluck('id'));
        }
        if (! empty($f['branch'])) {
            $q->whereIn('branch_id', Branch::withoutGlobalScopes()->where('uuid', $f['branch'])->pluck('id'));
        }
        if (! empty($f['year'])) {
            $q->where('year', (int) $f['year']);
        }
        if (! empty($f['month'])) {
            $q->where('month', (int) $f['month']);
        }
        if (! empty($f['status']) && in_array($f['status'], ['draft', 'submitted', 'under_review', 'corrected', 'approved', 'archived'], true)) {
            $q->where('status', $f['status']);
        }
        if (! empty($f['manager'])) {
            $q->whereIn('responsible_user_id', User::query()->where('uuid', $f['manager'])->pluck('id'));
        }
        if (($f['scope'] ?? '') === 'submitted') {
            $q->where('status', '!=', 'draft');
        }
        $p = $q->orderByDesc('year')->orderByDesc('month')->orderByDesc('id')->paginate(min(100, max(5, (int) ($f['per_page'] ?? 25))));
        [$co, $br, $us] = $this->lookups($p->getCollection());

        return ['data' => $p->getCollection()->map(fn ($r) => $this->summary($r, $co, $br, $us))->all(), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]];
    }

    public function detail(MrReport $r): array
    {
        [$co, $br, $us] = $this->lookups(collect([$r]));
        $base = $this->summary($r, $co, $br, $us);
        $st = $r->status !== 'draft' && ($s = DB::table('mr_report_submissions')->where('report_id', $r->id)->value('structure')) ? json_decode($s, true) : \App\Models\MrTemplateVersion::query()->findOrFail($r->template_version_id)->structure;
        $sub = DB::table('mr_report_submissions')->where('report_id', $r->id)->first();
        $names = $this->names(array_filter([$sub?->submitted_by, $r->approved_by]));
        $events = DB::table('mr_report_events')->where('report_id', $r->id)->orderBy('id')->get();
        $evUsers = $this->names($events->pluck('user_id')->filter()->all());
        $isCeo = $this->access->can('ceo.monthly_report.view', $r->company_id, $r->branch_id);

        return $base + [
            'structure' => $st, 'data' => $r->data, 'sources' => $r->sources, 'lock_version' => $r->lock_version, 'period' => ['from' => $r->period_from->toDateString(), 'to' => $r->period_to->toDateString()],
            'refreshed_at' => $r->refreshed_at?->toIso8601String(), 'check' => $r->status === 'draft' ? $this->svc->check($r) : null,
            'submitted_by' => $names[$sub?->submitted_by] ?? null, 'approved_by' => $names[$r->approved_by] ?? null,
            'declarations_accepted' => $sub?->declarations ? json_decode($sub->declarations, true) : [],
            'original' => $sub ? ['data' => json_decode($sub->snapshot, true), 'sources' => json_decode($sub->sources, true), 'sha256' => $sub->sha256, 'submitted_at' => $sub->submitted_at] : null,
            'events' => $events->map(fn ($e) => ['action' => $e->action, 'by' => $evUsers[$e->user_id] ?? null, 'note' => $e->note, 'at' => CarbonImmutable::parse($e->created_at)->toIso8601String()])->all(),
            'revisions' => DB::table('mr_report_revisions')->where('report_id', $r->id)->orderBy('revision')->get()->map(fn ($v) => ['revision' => $v->revision, 'reason' => $v->reason, 'changes' => json_decode($v->changes, true), 'by' => $this->names([$v->user_id])[$v->user_id] ?? null, 'at' => CarbonImmutable::parse($v->created_at)->toIso8601String()])->all(),
            'comments' => DB::table('mr_report_comments')->where('report_id', $r->id)->orderBy('id')->get()->map(fn ($c) => ['body' => $c->body, 'by' => $this->names([$c->user_id])[$c->user_id] ?? null, 'at' => CarbonImmutable::parse($c->created_at)->toIso8601String()])->all(),
            'assignees' => DB::table('mr_report_assignees')->join('users', 'users.id', '=', 'mr_report_assignees.user_id')->where('report_id', $r->id)->get(['users.uuid', 'users.name'])->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name])->all(),
            'can' => ['edit' => $this->svc->canEditDraft($r), 'submit' => $r->status === 'draft' && $this->access->can('education.monthly_report.submit', $r->company_id, $r->branch_id) && $this->access->can('education.monthly_report.review', $r->company_id, $r->branch_id),
                'refresh' => $r->status === 'draft' && $this->access->can('education.monthly_report.refresh', $r->company_id, $r->branch_id), 'rows' => $r->status === 'draft' && $this->access->can('education.monthly_report.rows', $r->company_id, $r->branch_id),
                'assign' => $r->status === 'draft' && $this->access->can('education.monthly_report.assign', $r->company_id, $r->branch_id), 'download' => $this->access->can('education.monthly_report.download', $r->company_id, $r->branch_id) || $isCeo,
                'revise' => in_array($r->status, MonthlyReportService::CEO_EDITABLE, true) && $this->access->can('ceo.monthly_report.revise', $r->company_id, $r->branch_id),
                'approve' => in_array($r->status, ['submitted', 'under_review', 'corrected'], true) && $this->access->can('ceo.monthly_report.approve', $r->company_id, $r->branch_id), 'ceo' => $isCeo],
        ];
    }

    /** CEO center numbers for one month: expected = active branches of companies with the education workspace. */
    public function ceoOverview(array $f): array
    {
        $n = CarbonImmutable::now('Asia/Dhaka');
        $y = (int) ($f['year'] ?? $n->year);
        $m = (int) ($f['month'] ?? $n->month);
        $branches = Branch::withoutGlobalScopes()->where('status', 'active')->whereIn('company_id', function ($q) {
            $q->select('company_modules.company_id')->from('company_modules')->join('modules', 'modules.id', '=', 'company_modules.module_id')->where('modules.key', 'education')->where('company_modules.is_enabled', true);
        });
        if (! empty($f['company'])) {
            $branches->whereIn('company_id', Company::withoutGlobalScopes()->where('uuid', $f['company'])->pluck('id'));
        }
        $branches = $branches->get()->filter(fn ($b) => $this->access->can('ceo.monthly_report.view', $b->company_id, $b->id))->values();
        $reports = $this->svc->scoped(MrReport::query(), 'ceo.monthly_report.view')->where(['year' => $y, 'month' => $m])->whereIn('branch_id', $branches->pluck('id'))->get()->keyBy('branch_id');
        $co = Company::withoutGlobalScopes()->whereIn('id', $branches->pluck('company_id'))->get()->keyBy('id');
        $dl = MrTemplate::query()->whereIn('company_id', $branches->pluck('company_id'))->pluck('deadline_day', 'company_id');
        $today = $n->startOfDay();
        $rows = $branches->map(function ($b) use ($reports, $co, $dl, $y, $m, $today) {
            $r = $reports[$b->id] ?? null;
            $due = ($dl[$b->company_id] ?? null) ? CarbonImmutable::create($y, $m, 1, 0, 0, 0, 'Asia/Dhaka')->addMonthNoOverflow()->startOfMonth()->addDays($dl[$b->company_id] - 1) : null;
            $state = $r ? $r->status : ($due && $today->greaterThan($due) ? 'missing' : 'not_started');

            return ['branch' => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn], 'company' => ['id' => $co[$b->company_id]->uuid, 'name' => $co[$b->company_id]->name], 'report' => $r?->uuid, 'state' => $state, 'deadline' => $due?->toDateString()];
        })->all();
        $c = fn (array $s) => count(array_filter($rows, fn ($x) => in_array($x['state'], $s, true)));

        return ['year' => $y, 'month' => $m, 'expected' => count($rows), 'submitted' => $c(['submitted', 'under_review', 'corrected', 'approved', 'archived']), 'not_submitted' => $c(['draft', 'missing', 'not_started']),
            'missing' => $c(['missing']), 'awaiting_review' => $c(['submitted', 'under_review', 'corrected']), 'approved' => $c(['approved']), 'branches' => $rows];
    }
}
