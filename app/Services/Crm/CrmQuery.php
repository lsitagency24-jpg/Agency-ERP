<?php

namespace App\Services\Crm;

use App\Exceptions\RuleViolation;
use App\Models\CrmFollowup;
use App\Models\CrmLead;
use App\Support\Access\AccessService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * CRM reads, serialisation and the ONE definition of every metric. Staff, branch manager, company manager, education and CEO
 * dashboards all call metrics() so matching scopes reconcile. Business dates use Asia/Dhaka; storage is UTC.
 */
class CrmQuery
{
    public const TABS = ['all', 'new', 'today', 'upcoming', 'overdue', 'unassigned', 'converted', 'lost', 'archived', 'mine', 'ready'];

    public function __construct(private AccessService $access) {}

    /** Leads the current user may see: the company/branch scope of the model, then "all in scope" or only own records. */
    public function leads(): Builder
    {
        $q = CrmLead::query();
        if (AccessService::isSystem()) {
            return $q;
        }
        $uid = (int) Auth::id();
        $full = $this->access->branchIds('crm.lead.view');
        if ($full !== null) {
            $q->where(fn ($w) => $w->whereIn('crm_leads.branch_id', $full ?: [0])->orWhere('crm_leads.assigned_user_id', $uid)->orWhere('crm_leads.created_by', $uid));
        }

        return $q;
    }

    public function leadUuid(int $leadId): string
    {
        $u = $this->leads()->whereKey($leadId)->value('uuid');
        if (! $u) {
            throw new RuleViolation('not_found', 'Record not found.', 404);
        }

        return $u;
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable} UTC bounds of a Dhaka calendar day */
    public function day(?string $date = null, int $offset = 0): array
    {
        $d = ($date ? CarbonImmutable::parse($date, CrmService::TZ) : CarbonImmutable::now(CrmService::TZ))->addDays($offset)->startOfDay();

        return [$d->utc(), $d->endOfDay()->utc()];
    }

    private function nextFollowup(): Builder
    {
        return CrmFollowup::withoutGlobalScopes()->selectRaw('min(due_at)')->whereColumn('crm_followups.lead_id', 'crm_leads.id')->where('crm_followups.status', 'scheduled');
    }

    private function hasFollowup(Builder $q, callable $cond): Builder
    {
        return $q->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_followups')->whereColumn('crm_followups.lead_id', 'crm_leads.id')->where('crm_followups.status', 'scheduled')->where($cond));
    }

    public function applyTab(Builder $q, string $tab): Builder
    {
        [$s, $e] = $this->day();
        $now = CarbonImmutable::now();

        return match ($tab) {
            'new' => $q->where('crm_leads.status', 'new'),
            'today' => $this->hasFollowup($q->whereNotIn('crm_leads.status', ['archived', 'lost', 'enrolled']), fn ($x) => $x->whereBetween('crm_followups.due_at', [$s, $e])),
            'upcoming' => $this->hasFollowup($q->whereNotIn('crm_leads.status', ['archived', 'lost', 'enrolled']), fn ($x) => $x->where('crm_followups.due_at', '>', $e)),
            'overdue' => $this->hasFollowup($q->whereNotIn('crm_leads.status', ['archived', 'lost', 'enrolled']), fn ($x) => $x->where('crm_followups.due_at', '<', $now)),
            'unassigned' => $q->whereNull('crm_leads.assigned_user_id')->whereIn('crm_leads.status', CrmLead::OPEN),
            'converted' => $q->where('crm_leads.status', 'enrolled'),
            'lost' => $q->where('crm_leads.status', 'lost'),
            'archived' => $q->where('crm_leads.status', 'archived'),
            'mine' => $q->where('crm_leads.assigned_user_id', (int) Auth::id())->whereIn('crm_leads.status', CrmLead::OPEN),
            'ready' => $q->where('crm_leads.status', 'admission_pending'),
            default => $q->where('crm_leads.status', '!=', 'archived'),
        };
    }

    /** Filtered, tabbed lead list. Filters: company, branch, source, priority, status, assigned (uuid|none), category, course, q, from, to (created, Dhaka dates), visitors. */
    public function listLeads(array $f): Builder
    {
        $q = $this->leads()->select('crm_leads.*')->addSelect(['next_followup_at' => $this->nextFollowup()])->with(['source', 'branch', 'course', 'category', 'assignee', 'creator']);
        $q = $this->applyTab($q, in_array($f['tab'] ?? 'all', self::TABS, true) ? (string) ($f['tab'] ?? 'all') : 'all');
        $this->filters($q, $f);
        $sort = (string) ($f['sort'] ?? '-created');
        $col = ltrim($sort, '-');
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $cols = ['created' => 'crm_leads.created_at', 'name' => 'crm_leads.name', 'priority' => 'crm_leads.priority', 'status' => 'crm_leads.status', 'activity' => 'crm_leads.last_activity_at', 'followup' => 'next_followup_at', 'number' => 'crm_leads.lead_no'];

        return $q->orderBy($cols[$col] ?? 'crm_leads.created_at', $dir)->orderBy('crm_leads.id', $dir);
    }

    public function filters(Builder $q, array $f): Builder
    {
        $id = fn (string $table, ?string $uuid) => $uuid ? \Illuminate\Support\Facades\DB::table($table)->where('uuid', $uuid)->value('id') : null;
        if (! empty($f['company'])) {
            $q->where('crm_leads.company_id', $id('companies', $f['company']) ?: 0);
        }
        if (! empty($f['branch'])) {
            $q->where('crm_leads.branch_id', $id('branches', $f['branch']) ?: 0);
        }
        if (! empty($f['source'])) {
            $q->where('crm_leads.source_id', $id('crm_sources', $f['source']) ?: 0);
        }
        if (! empty($f['category'])) {
            $q->where('crm_leads.category_id', $id('course_categories', $f['category']) ?: 0);
        }
        if (! empty($f['course'])) {
            $q->where('crm_leads.course_id', $id('courses', $f['course']) ?: 0);
        }
        if (! empty($f['priority']) && in_array($f['priority'], CrmLead::PRIORITIES, true)) {
            $q->where('crm_leads.priority', $f['priority']);
        }
        if (! empty($f['status']) && in_array($f['status'], CrmLead::STATUSES, true)) {
            $q->where('crm_leads.status', $f['status']);
        }
        if (! empty($f['assigned'])) {
            $f['assigned'] === 'none' ? $q->whereNull('crm_leads.assigned_user_id') : $q->where('crm_leads.assigned_user_id', $id('users', $f['assigned']) ?: 0);
        }
        if (! empty($f['from'])) {
            $q->where('crm_leads.created_at', '>=', $this->day($f['from'])[0]);
        }
        if (! empty($f['to'])) {
            $q->where('crm_leads.created_at', '<=', $this->day($f['to'])[1]);
        }
        if (! empty($f['q'])) {
            $s = trim((string) $f['q']);
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $s).'%';
            $digits = preg_replace('/\D+/', '', $s);
            $q->where(function ($w) use ($like, $digits) {
                $w->where('crm_leads.name', 'like', $like)->orWhere('crm_leads.lead_no', 'like', $like)->orWhere('crm_leads.name_bn', 'like', $like);
                if (strlen($digits) >= 4) {
                    $w->orWhere('crm_leads.phone_norm', 'like', '%'.ltrim($digits, '0').'%')->orWhere('crm_leads.alt_phone_norm', 'like', '%'.ltrim($digits, '0').'%');
                }
            });
        }

        return $q;
    }

    // ---------------------------------------------------------------- serialisation

    private function dhaka($v): ?string
    {
        return $v ? CarbonImmutable::parse($v)->setTimezone(CrmService::TZ)->toIso8601String() : null;
    }

    public function lead(CrmLead $l, bool $detail = false): array
    {
        $l->loadMissing(['source', 'branch', 'course', 'category', 'assignee', 'creator']);
        $next = $l->next_followup_at ?? CrmFollowup::query()->where('lead_id', $l->id)->where('status', 'scheduled')->min('due_at');
        $out = [
            'id' => $l->uuid, 'lead_no' => $l->lead_no, 'name' => $l->name, 'name_bn' => $l->name_bn, 'phone' => $l->phone, 'phone_tel' => '+'.$l->phone_norm,
            'whatsapp_url' => Phone::whatsappUrl($l->phone_norm), 'alt_phone' => $l->alt_phone, 'email' => $l->email, 'area' => $l->area,
            'company_id' => \App\Models\Company::query()->whereKey($l->company_id)->value('uuid'),
            'branch' => ['id' => $l->branch?->uuid, 'name' => $l->branch?->name, 'name_bn' => $l->branch?->name_bn],
            'source' => ['id' => $l->source?->uuid, 'name' => $l->source?->name, 'name_bn' => $l->source?->name_bn, 'color' => $l->source?->color, 'canonical' => $l->source?->canonical],
            'campaign' => $l->campaign_id ? (($cp = \App\Models\CrmCampaign::query()->withoutGlobalScopes()->find($l->campaign_id)) ? ['id' => $cp->uuid, 'campaign_no' => $cp->campaign_no, 'name' => $cp->name] : null) : null,
            'channel' => $l->channel, 'priority' => $l->priority, 'status' => $l->status, 'review_status' => $l->review_status,
            'category' => $l->category ? ['id' => $l->category->uuid, 'name' => $l->category->name, 'name_bn' => $l->category->name_bn] : null,
            'course' => $l->course ? ['id' => $l->course->uuid, 'name' => $l->course->name, 'name_bn' => $l->course->name_bn, 'code' => $l->course->code] : null,
            'assigned_to' => $l->assignee ? ['id' => $l->assignee->uuid, 'name' => $l->assignee->name] : null,
            'created_by' => $l->creator ? ['id' => $l->creator->uuid, 'name' => $l->creator->name] : null,
            'next_followup_at' => $this->dhaka($next), 'overdue' => $next && CarbonImmutable::parse($next, 'UTC')->lessThan(CarbonImmutable::now()),
            'last_activity_at' => $this->dhaka($l->last_activity_at), 'created_at' => $this->dhaka($l->created_at), 'lost_reason' => $l->lost_reason,
            'ready_for_admission' => $l->status === 'admission_pending', 'conversion_ref' => $l->conversion_ref,
        ];
        if ($detail) {
            $out += ['name_bn' => $l->name_bn, 'notes' => $l->notes, 'whatsapp' => $l->whatsapp,
                'courses' => \App\Models\Course::query()->whereIn('id', \Illuminate\Support\Facades\DB::table('crm_lead_courses')->where('lead_id', $l->id)->pluck('course_id'))->get()->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->name])->values()->all(),
                'preferred_batch' => $l->preferred_batch_id ? \App\Models\ClassBatch::query()->whereKey($l->preferred_batch_id)->get(['uuid', 'name'])->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name])->first() : null];
        }

        return $out;
    }

    public function followupRow(CrmFollowup $f): array
    {
        $lead = CrmLead::query()->with('branch')->find($f->lead_id);

        return ['id' => $f->uuid, 'lead' => $lead ? ['id' => $lead->uuid, 'lead_no' => $lead->lead_no, 'name' => $lead->name, 'phone' => $lead->phone, 'status' => $lead->status] : null,
            'branch' => $lead?->branch?->name, 'due_at' => $this->dhaka($f->due_at), 'method' => $f->method, 'purpose' => $f->purpose, 'priority' => $f->priority, 'notes' => $f->notes,
            'expected_next_action' => $f->expected_next_action, 'status' => $f->status, 'overdue' => $f->status === 'scheduled' && $f->due_at->lessThan(CarbonImmutable::now()),
            'assigned_to' => $f->assigned_user_id ? \App\Models\User::query()->whereKey($f->assigned_user_id)->get(['uuid', 'name'])->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name])->first() : null,
            'completed_at' => $this->dhaka($f->completed_at), 'outcome' => $f->outcome, 'cancel_reason' => $f->cancel_reason];
    }

    public function activityRow(\App\Models\CrmActivity $a): array
    {
        return ['id' => $a->uuid, 'type' => $a->type, 'is_communication' => (bool) $a->is_communication, 'description' => $a->description, 'occurred_at' => $this->dhaka($a->occurred_at),
            'by' => $a->actor_user_id ? \App\Models\User::query()->whereKey($a->actor_user_id)->value('name') : null];
    }

    // ---------------------------------------------------------------- follow-up lists

    /** Follow-ups visible through the lead scope. view: today|tomorrow|week|upcoming|overdue|completed|range|all. Optional: assigned, priority, source, category, branch, status. */
    public function followups(array $f): Builder
    {
        $q = CrmFollowup::query()->whereIn('crm_followups.lead_id', $this->filters($this->leads(), array_intersect_key($f, array_flip(['company', 'branch', 'source', 'category'])))->select('crm_leads.id'));
        $now = CarbonImmutable::now();
        [$ts, $te] = $this->day();
        [$ms, $me] = $this->day(null, 1);
        $view = (string) ($f['view'] ?? 'upcoming');
        match ($view) {
            'today' => $q->where('crm_followups.status', 'scheduled')->whereBetween('crm_followups.due_at', [$ts, $te]),
            'tomorrow' => $q->where('crm_followups.status', 'scheduled')->whereBetween('crm_followups.due_at', [$ms, $me]),
            'week' => $q->where('crm_followups.status', 'scheduled')->whereBetween('crm_followups.due_at', [$ts, CarbonImmutable::now(CrmService::TZ)->endOfWeek()->utc()]),
            'overdue' => $q->where('crm_followups.status', 'scheduled')->where('crm_followups.due_at', '<', $now),
            'completed' => $q->where('crm_followups.status', 'completed'),
            'range' => $q->when(! empty($f['from']), fn ($x) => $x->where('crm_followups.due_at', '>=', $this->day($f['from'])[0]))->when(! empty($f['to']), fn ($x) => $x->where('crm_followups.due_at', '<=', $this->day($f['to'])[1])),
            'all' => $q,
            default => $q->where('crm_followups.status', 'scheduled')->where('crm_followups.due_at', '>', $te),
        };
        if (! empty($f['assigned'])) {
            $q->where('crm_followups.assigned_user_id', \Illuminate\Support\Facades\DB::table('users')->where('uuid', $f['assigned'])->value('id') ?: 0);
        }
        if (! empty($f['priority']) && in_array($f['priority'], CrmLead::PRIORITIES, true)) {
            $q->where('crm_followups.priority', $f['priority']);
        }
        if (! empty($f['status']) && in_array($f['status'], ['scheduled', 'completed', 'rescheduled', 'cancelled'], true)) {
            $q->where('crm_followups.status', $f['status']);
        }

        return $q->orderBy('crm_followups.due_at', in_array($view, ['completed'], true) ? 'desc' : 'asc');
    }

    // ---------------------------------------------------------------- metrics (single definition)

    /**
     * @param Builder $base a lead query already limited to the wanted company/branch/filters (use leads() + filters()).
     * total = every lead that is not archived. pipeline = hot + warm + cool (open leads) + enrolled + lost, so the groups add up to total.
     * Follow-up figures count follow-up records; *_leads count distinct leads.
     */
    public function metrics(Builder $base): array
    {
        $b = fn () => (clone $base)->toBase();
        [$s, $e] = $this->day();
        $now = CarbonImmutable::now();
        $live = fn () => (clone $base)->where('crm_leads.status', '!=', 'archived');
        $open = fn () => (clone $base)->whereIn('crm_leads.status', CrmLead::OPEN);
        $fu = function (callable $cond) use ($base) {
            return CrmFollowup::withoutGlobalScopes()->whereIn('crm_followups.lead_id', (clone $base)->whereNotIn('crm_leads.status', ['archived', 'lost', 'enrolled'])->select('crm_leads.id'))->where($cond);
        };
        $overdue = fn () => $fu(fn ($x) => $x->where('crm_followups.status', 'scheduled')->where('crm_followups.due_at', '<', $now));

        $m = [
            'total' => $live()->count(),
            'new' => (clone $base)->where('crm_leads.status', 'new')->count(),
            'today' => $live()->whereBetween('crm_leads.created_at', [$s, $e])->count(),
            'active' => $open()->count(),
            'hot' => $open()->where('crm_leads.priority', 'hot')->count(),
            'warm' => $open()->where('crm_leads.priority', 'warm')->count(),
            'cool' => $open()->where('crm_leads.priority', 'cool')->count(),
            'enrolled' => (clone $base)->where('crm_leads.status', 'enrolled')->count(),
            'lost' => (clone $base)->where('crm_leads.status', 'lost')->count(),
            'archived' => (clone $base)->where('crm_leads.status', 'archived')->count(),
            // Open leads nobody has talked to yet (no call, message or visit recorded).
            'awaiting_first_contact' => $open()->whereNotExists(fn ($x) => $x->select(\Illuminate\Support\Facades\DB::raw(1))->from('crm_activities')->whereColumn('crm_activities.lead_id', 'crm_leads.id')->where('crm_activities.is_communication', true))->count(),
            'unassigned' => $open()->whereNull('crm_leads.assigned_user_id')->count(),
            'ready_for_admission' => (clone $base)->where('crm_leads.status', 'admission_pending')->count(),
            'followups_today' => $fu(fn ($x) => $x->where('crm_followups.status', 'scheduled')->whereBetween('crm_followups.due_at', [$s, $e]))->count(),
            'followups_upcoming' => $fu(fn ($x) => $x->where('crm_followups.status', 'scheduled')->where('crm_followups.due_at', '>', $e))->count(),
            'followups_overdue' => $overdue()->count(),
            'followups_overdue_leads' => $overdue()->distinct()->count('crm_followups.lead_id'),
            'followups_completed' => CrmFollowup::withoutGlobalScopes()->whereIn('crm_followups.lead_id', (clone $base)->select('crm_leads.id'))->where('crm_followups.status', 'completed')->count(),
        ];
        $m['pipeline'] = ['hot' => $m['hot'], 'warm' => $m['warm'], 'cool' => $m['cool'], 'enrolled' => $m['enrolled'], 'lost' => $m['lost']];
        $m['conversion_rate'] = ($m['enrolled'] + $m['lost'] + $m['active']) > 0 && $m['total'] > 0 ? round($m['enrolled'] / $m['total'] * 100, 1) : null; // cohort: all non-archived leads created in the filtered scope

        return $m;
    }

    /** Primary-source distribution (each lead counted once) of non-archived leads. */
    public function bySource(Builder $base): array
    {
        return (clone $base)->where('crm_leads.status', '!=', 'archived')->join('crm_sources', 'crm_sources.id', '=', 'crm_leads.source_id')
            ->groupBy('crm_sources.id', 'crm_sources.uuid', 'crm_sources.name', 'crm_sources.name_bn', 'crm_sources.canonical', 'crm_sources.color')
            ->selectRaw('crm_sources.uuid as id, crm_sources.name, crm_sources.name_bn, crm_sources.canonical, crm_sources.color, count(*) as leads')->orderByDesc('leads')->toBase()->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'name_bn' => $r->name_bn, 'canonical' => $r->canonical, 'color' => $r->color, 'leads' => (int) $r->leads])->all();
    }
}
