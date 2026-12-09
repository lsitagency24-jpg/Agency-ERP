<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\CrmCampaign;
use App\Models\CrmLead;
use App\Services\Crm\CampaignService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10B CRM reports. Every report reads the scoped lead query (company, branch and own-record rules apply) and returns
 * plain columns and rows, so the screen, print and CSV all show the same numbers. Money is formatted from minor units only.
 */
class CrmReportService
{
    public const KEYS = ['leads', 'source_summary', 'branch_summary', 'course_interest', 'priority_status', 'followup_performance', 'staff_activity', 'lost_reasons', 'unassigned', 'campaign_performance', 'daily_leads'];

    public function __construct(private CrmQuery $q, private CampaignService $campaigns) {}

    private function base(array $f)
    {
        return $this->q->filters($this->q->leads(), array_intersect_key($f, array_flip(['company', 'branch', 'source', 'category', 'course', 'priority', 'status', 'from', 'to'])))->where('crm_leads.status', '!=', 'archived');
    }

    private function pct(int $part, int $whole): ?string
    {
        return $whole > 0 ? number_format($part / $whole * 100, 1, '.', '') : null;
    }

    public function run(string $key, array $f): array
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new RuleViolation('not_found', 'Unknown report.', 404);
        }

        return ['key' => $key] + $this->{'r_'.$key}($f);
    }

    private function r_leads(array $f): array
    {
        $rows = $this->base($f)->with(['source', 'branch', 'course', 'assignee'])->orderByDesc('crm_leads.id')->limit(5000)->get()->map(fn (CrmLead $l) => [$l->lead_no, $l->name, $l->phone, $l->branch?->name, $l->source?->name, $l->course?->name, $l->priority, $l->status, $l->assignee?->name, $l->created_at?->setTimezone('Asia/Dhaka')->format('Y-m-d H:i')])->all();

        return ['columns' => ['lead_no', 'name', 'phone', 'branch', 'source', 'course', 'priority', 'status', 'assigned_to', 'created'], 'rows' => $rows, 'truncated' => count($rows) >= 5000];
    }

    private function r_source_summary(array $f): array
    {
        $rows = $this->base($f)->join('crm_sources', 'crm_sources.id', '=', 'crm_leads.source_id')->groupBy('crm_sources.name')
            ->selectRaw("crm_sources.name as n, count(*) as total, sum(case when crm_leads.status='enrolled' then 1 else 0 end) as enrolled, sum(case when crm_leads.status='lost' then 1 else 0 end) as lost")->orderByDesc('total')->get()
            ->map(fn ($r) => [$r->n, (int) $r->total, (int) $r->enrolled, (int) $r->lost, $this->pct((int) $r->enrolled, (int) $r->total)])->all();

        return ['columns' => ['source', 'leads', 'enrolled', 'lost', 'conversion_percent'], 'rows' => $rows];
    }

    private function r_branch_summary(array $f): array
    {
        $rows = $this->base($f)->join('branches', 'branches.id', '=', 'crm_leads.branch_id')->groupBy('branches.name')
            ->selectRaw("branches.name as n, count(*) as total, sum(case when crm_leads.status in ('new','contacted','interested','follow_up_required','admission_pending') then 1 else 0 end) as active, sum(case when crm_leads.status='enrolled' then 1 else 0 end) as enrolled, sum(case when crm_leads.status='lost' then 1 else 0 end) as lost")->orderBy('n')->get()
            ->map(fn ($r) => [$r->n, (int) $r->total, (int) $r->active, (int) $r->enrolled, (int) $r->lost, $this->pct((int) $r->enrolled, (int) $r->total)])->all();

        return ['columns' => ['branch', 'leads', 'active', 'enrolled', 'lost', 'conversion_percent'], 'rows' => $rows];
    }

    private function r_course_interest(array $f): array
    {
        $rows = $this->base($f)->leftJoin('courses', 'courses.id', '=', 'crm_leads.course_id')->groupBy('courses.name')
            ->selectRaw("courses.name as n, count(*) as total, sum(case when crm_leads.status='enrolled' then 1 else 0 end) as enrolled")->orderByDesc('total')->get()
            ->map(fn ($r) => [$r->n ?? 'No course chosen', (int) $r->total, (int) $r->enrolled])->all();

        return ['columns' => ['course', 'leads', 'enrolled'], 'rows' => $rows];
    }

    private function r_priority_status(array $f): array
    {
        $rows = $this->base($f)->groupBy('crm_leads.status', 'crm_leads.priority')->selectRaw('crm_leads.status as s, crm_leads.priority as p, count(*) as n')->orderBy('s')->orderBy('p')->get()->map(fn ($r) => [$r->s, $r->p, (int) $r->n])->all();

        return ['columns' => ['status', 'priority', 'leads'], 'rows' => $rows];
    }

    private function r_followup_performance(array $f): array
    {
        $ids = $this->base($f)->select('crm_leads.id');
        $now = now();
        $rows = DB::table('crm_followups as x')->leftJoin('users', 'users.id', '=', 'x.assigned_user_id')->whereIn('x.lead_id', $ids)->groupBy('users.name')
            ->selectRaw("users.name as n, sum(case when x.status='scheduled' then 1 else 0 end) as open, sum(case when x.status='scheduled' and x.due_at < ? then 1 else 0 end) as overdue, sum(case when x.status='completed' then 1 else 0 end) as done, sum(case when x.status='cancelled' then 1 else 0 end) as cancelled", [$now])
            ->orderBy('n')->get()->map(fn ($r) => [$r->n ?? 'Unassigned', (int) $r->open, (int) $r->overdue, (int) $r->done, (int) $r->cancelled])->all();

        return ['columns' => ['staff', 'open', 'overdue', 'completed', 'cancelled'], 'rows' => $rows];
    }

    private function r_staff_activity(array $f): array
    {
        $ids = $this->base($f)->select('crm_leads.id');
        $acts = DB::table('crm_activities as a')->join('users', 'users.id', '=', 'a.actor_user_id')->whereIn('a.lead_id', $ids)->groupBy('users.id', 'users.name')
            ->selectRaw('users.id as uid, users.name as n, count(*) as total, sum(case when a.is_communication = 1 then 1 else 0 end) as comm')->get()->keyBy('uid');
        $assigned = $this->base($f)->whereNotNull('crm_leads.assigned_user_id')->groupBy('crm_leads.assigned_user_id')->selectRaw('crm_leads.assigned_user_id as uid, count(*) as n')->pluck('n', 'uid');
        $names = DB::table('users')->whereIn('id', array_unique(array_merge($acts->keys()->all(), $assigned->keys()->all())) ?: [0])->pluck('name', 'id');
        $rows = [];
        foreach ($names as $uid => $name) {
            $rows[] = [$name, (int) ($assigned[$uid] ?? 0), (int) ($acts[$uid]->total ?? 0), (int) ($acts[$uid]->comm ?? 0)];
        }
        usort($rows, fn ($a, $b) => $b[2] <=> $a[2]);

        return ['columns' => ['staff', 'assigned_leads', 'activities', 'recorded_contacts'], 'rows' => $rows];
    }

    private function r_lost_reasons(array $f): array
    {
        $rows = $this->base($f)->where('crm_leads.status', 'lost')->groupBy('crm_leads.lost_reason')->selectRaw('crm_leads.lost_reason as r, count(*) as n')->orderByDesc('n')->get()->map(fn ($r) => [$r->r ?: 'No reason recorded', (int) $r->n])->all();

        return ['columns' => ['reason', 'leads'], 'rows' => $rows];
    }

    private function r_unassigned(array $f): array
    {
        $rows = $this->base($f)->whereIn('crm_leads.status', CrmLead::OPEN)->whereNull('crm_leads.assigned_user_id')->with(['source', 'branch'])->orderBy('crm_leads.created_at')->limit(5000)->get()
            ->map(fn (CrmLead $l) => [$l->lead_no, $l->name, $l->phone, $l->branch?->name, $l->source?->name, $l->priority, $l->created_at?->setTimezone('Asia/Dhaka')->format('Y-m-d H:i')])->all();

        return ['columns' => ['lead_no', 'name', 'phone', 'branch', 'source', 'priority', 'created'], 'rows' => $rows];
    }

    private function r_campaign_performance(array $f): array
    {
        $q = CrmCampaign::query()->orderByDesc('id');
        if (! empty($f['company'])) {
            $q->where('company_id', DB::table('companies')->where('uuid', $f['company'])->value('id') ?: 0);
        }
        $all = $q->get();
        $spend = $this->campaigns->spend($all->pluck('id')->all());
        $leads = $this->campaigns->leadStats($all->pluck('id')->all());
        $rows = $all->map(function ($c) use ($spend, $leads) {
            $s = (int) ($spend[$c->id]['spent'] ?? 0);
            $n = (int) ($leads[$c->id]['leads'] ?? 0);

            return [$c->campaign_no, $c->name, $c->status, Money::format((int) $c->budget_minor), Money::format($s), Money::format((int) ($spend[$c->id]['pending'] ?? 0)), $n, (int) ($leads[$c->id]['enrolled'] ?? 0), $s > 0 && $n > 0 ? Money::format(intdiv($s + intdiv($n, 2), $n)) : null];
        })->all();

        return ['columns' => ['campaign_no', 'campaign', 'status', 'budget', 'spent_approved', 'waiting_approval', 'leads', 'enrolled', 'cost_per_lead'], 'rows' => $rows];
    }

    private function r_daily_leads(array $f): array
    {
        $rows = [];
        foreach ($this->base($f)->get(['crm_leads.created_at']) as $l) {
            $d = $l->created_at->setTimezone('Asia/Dhaka')->toDateString();
            $rows[$d] = ($rows[$d] ?? 0) + 1;
        }
        ksort($rows);

        return ['columns' => ['date', 'leads'], 'rows' => array_map(fn ($d, $n) => [$d, $n], array_keys($rows), $rows)];
    }

    /** CSV-injection protection: text that a spreadsheet could read as a formula is stored with a leading apostrophe. */
    public static function safeCell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $s = (string) $v;
        if (preg_match('/^[=+\-@\t\r]/', $s) && ! preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return "'".$s;
        }

        return $s;
    }

    public function csv(array $report): string
    {
        $h = fopen('php://temp', 'w+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, array_map([self::class, 'safeCell'], $report['columns']));
        foreach ($report['rows'] as $row) {
            fputcsv($h, array_map([self::class, 'safeCell'], $row));
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return $out;
    }
}
