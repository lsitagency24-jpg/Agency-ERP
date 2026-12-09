<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ClassBatch;
use App\Models\Company;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\CrmActivity;
use App\Models\CrmSource;
use App\Models\CrmVisit;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Crm\CrmQuery;
use App\Services\Crm\CrmService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Phase 10B CRM API. Route middleware is the first gate; CrmService re-checks company, branch and own-record scope. */
class CrmController extends Controller
{
    public function __construct(private CrmService $crm, private CrmQuery $q, private AccessService $access) {}

    private function page(Request $r, $query, callable $map): JsonResponse
    {
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $p = $query->paginate($per, ['*'], 'page', max(1, (int) $r->query('page', 1)));

        return response()->json(['data' => collect($p->items())->map($map)->values(), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $per]]);
    }

    private function companyIds(): ?array
    {
        return $this->access->companyIds('crm.lead.view_assigned');
    }

    /** Companies with the CRM on that the user may enter, with branches, sources, courses and the staff they may assign to. */
    public function options(): JsonResponse
    {
        $ids = $this->companyIds();
        $out = [];
        foreach (Company::query()->where('status', '!=', 'archived')->orderBy('name')->get() as $c) {
            if ($ids !== null && ! in_array($c->id, $ids, true)) {
                continue;
            }
            if (! $this->crm->crmEnabled($c)) {
                continue;
            }
            $branchIds = $this->access->branchIds('crm.lead.view_assigned');
            $branches = Branch::query()->where('company_id', $c->id)->where('status', 'active')->when($branchIds !== null, fn ($x) => $x->whereIn('id', $branchIds ?: [0]))->orderBy('name')->get();
            $canAssign = $branches->contains(fn ($b) => $this->access->can('crm.lead.assign', $c->id, $b->id));
            $staff = [];
            if ($canAssign) {
                $uids = UserRoleAssignment::query()->where(fn ($w) => $w->where(fn ($x) => $x->where('scope_type', AccessService::COMPANY)->where('company_id', $c->id))
                    ->orWhere(fn ($x) => $x->where('scope_type', AccessService::BRANCH)->whereIn('branch_id', Branch::query()->where('company_id', $c->id)->pluck('id'))))->pluck('user_id')->unique();
                foreach (User::query()->whereIn('id', $uids)->orderBy('name')->get() as $u) {
                    $bs = $branches->filter(fn ($b) => $this->crm->eligible($u, $c, $b))->map(fn ($b) => $b->uuid)->values();
                    if ($bs->isNotEmpty()) {
                        $staff[] = ['id' => $u->uuid, 'name' => $u->name, 'branches' => $bs];
                    }
                }
            }
            $can = fn (string $p) => $branches->contains(fn ($b) => $this->access->can($p, $c->id, $b->id)) || $this->access->can($p, $c->id);
            $out[] = ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn,
                'can' => ['create' => $can('crm.lead.create'), 'edit' => $can('crm.lead.edit'), 'assign' => $canAssign, 'followup' => $can('crm.followup.manage'), 'archive' => $can('crm.lead.archive'),
                    'sources' => $this->access->can('crm.source.manage', $c->id), 'campaigns' => $this->access->can('crm.campaign.manage', $c->id), 'reports' => $can('crm.report.view'), 'export' => $can('crm.report.export'), 'review' => $can('crm.review.manage'), 'course' => $this->access->can('education.course.manage', $c->id)],
                'branches' => $branches->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])->values(),
                'sources' => CrmSource::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('sort_order')->get()->map(fn ($s) => ['id' => $s->uuid, 'name' => $s->name, 'name_bn' => $s->name_bn, 'color' => $s->color, 'canonical' => $s->canonical])->values(),
                'categories' => CourseCategory::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('sort_order')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn])->values(),
                'courses' => Course::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'code' => $x->code, 'category_id' => CourseCategory::query()->whereKey($x->category_id)->value('uuid'), 'all_branches' => (bool) $x->all_branches,
                    'branches' => $x->all_branches ? [] : Branch::query()->whereIn('id', DB::table('course_branches')->where('course_id', $x->id)->pluck('branch_id'))->pluck('uuid')->values()])->values(),
                'batches' => ClassBatch::query()->where('company_id', $c->id)->whereNotIn('status', ['cancelled', 'archived'])->orderBy('name')->get()->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'branch_id' => Branch::query()->whereKey($x->branch_id)->value('uuid'), 'course_id' => Course::query()->whereKey($x->course_id)->value('uuid')])->values(),
                'campaigns' => \App\Models\CrmCampaign::query()->withoutGlobalScopes()->where('company_id', $c->id)->whereIn('status', ['draft', 'active', 'paused'])->orderByDesc('id')->limit(200)->get()->map(fn ($x) => ['id' => $x->uuid, 'campaign_no' => $x->campaign_no, 'name' => $x->name])->values(),
                'staff' => $staff];
        }

        return response()->json(['data' => $out, 'meta' => ['methods' => CrmService::METHODS, 'priorities' => \App\Models\CrmLead::PRIORITIES, 'statuses' => \App\Models\CrmLead::STATUSES, 'manual_statuses' => \App\Models\CrmLead::MANUAL, 'tabs' => CrmQuery::TABS]]);
    }

    // ---------------------------------------------------------------- leads

    public function leads(Request $r): JsonResponse
    {
        return $this->page($r, $this->q->listLeads($r->query()), fn ($l) => $this->q->lead($l));
    }

    public function leadStore(Request $r): JsonResponse
    {
        $res = $this->crm->createLead($r->user(), $r->all());

        return response()->json(['data' => $this->q->lead($res['lead'], true), 'created' => $res['created']], $res['created'] ? 201 : 200);
    }

    public function leadShow(string $uuid): JsonResponse
    {
        $l = $this->crm->lead($uuid);
        $acts = CrmActivity::query()->where('lead_id', $l->id)->orderByDesc('occurred_at')->orderByDesc('id')->limit(200)->get();
        $fus = \App\Models\CrmFollowup::query()->where('lead_id', $l->id)->orderByDesc('due_at')->limit(100)->get();
        $assign = DB::table('crm_assignments')->where('lead_id', $l->id)->orderByDesc('id')->get()->map(fn ($a) => ['at' => $a->created_at, 'from' => $a->from_user_id ? User::query()->whereKey($a->from_user_id)->value('name') : null,
            'to' => $a->to_user_id ? User::query()->whereKey($a->to_user_id)->value('name') : null, 'by' => User::query()->whereKey($a->assigned_by)->value('name'), 'note' => $a->note]);
        $hist = DB::table('crm_status_history')->where('lead_id', $l->id)->orderByDesc('id')->get()->map(fn ($h) => ['at' => $h->created_at, 'from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason, 'by' => $h->actor_user_id ? User::query()->whereKey($h->actor_user_id)->value('name') : null]);

        return response()->json(['data' => $this->q->lead($l, true), 'timeline' => $acts->map(fn ($a) => $this->q->activityRow($a))->values(), 'followups' => $fus->map(fn ($f) => $this->q->followupRow($f))->values(),
            'assignments' => $assign->values(), 'status_history' => $hist->values(), 'reviews' => app(\App\Services\Crm\CrmReviewService::class)->history($l),
            'visits' => CrmVisit::query()->where('lead_id', $l->id)->orderByDesc('visited_at')->limit(50)->get()->map(fn ($v) => ['id' => $v->uuid, 'visited_at' => $v->visited_at->setTimezone(CrmService::TZ)->toIso8601String(), 'purpose' => $v->purpose, 'contact_person' => $v->contact_person])->values()]);
    }

    public function leadUpdate(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->q->lead($this->crm->updateLead($r->user(), $this->crm->lead($uuid), $r->all()), true)]);
    }

    public function leadAssign(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->q->lead($this->crm->assign($r->user(), $this->crm->lead($uuid), $r->input('user'), $r->input('note')), true)]);
    }

    public function leadBulkAssign(Request $r): JsonResponse
    {
        $ids = array_slice((array) $r->input('leads', []), 0, 100);
        $done = 0;
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->crm->assign($r->user(), $this->crm->lead((string) $id), $r->input('user'), $r->input('note'));
                $done++;
            } catch (RuleViolation $e) {
                $failed[] = ['id' => $id, 'code' => $e->errorCode];
            }
        }

        return response()->json(['assigned' => $done, 'failed' => $failed]);
    }

    public function leadStatus(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->q->lead($this->crm->setStatus($r->user(), $this->crm->lead($uuid), (string) $r->input('status'), $r->input('reason')), true)]);
    }

    public function leadAction(Request $r, string $uuid, string $to): JsonResponse
    {
        $l = $this->crm->lead($uuid);
        $l = match ($to) {
            'reopen' => $this->crm->reopen($r->user(), $l, (string) $r->input('reason')),
            'archive' => $this->crm->archive($r->user(), $l),
            'restore' => $this->crm->restore($r->user(), $l),
            'lost' => $this->crm->setStatus($r->user(), $l, 'lost', $r->input('reason')),
            'ready' => $this->crm->setStatus($r->user(), $l, 'admission_pending'),
        };

        return response()->json(['data' => $this->q->lead($l, true)]);
    }

    public function activityStore(Request $r, string $uuid): JsonResponse
    {
        $a = $this->crm->recordActivity($r->user(), $this->crm->lead($uuid), $r->all());

        return response()->json(['data' => $this->q->activityRow($a)], 201);
    }

    // ---------------------------------------------------------------- visitors

    public function visitors(Request $r): JsonResponse
    {
        $q = CrmVisit::query()->whereIn('crm_visits.lead_id', $this->q->filters($this->q->leads(), $r->query())->select('crm_leads.id'))->orderByDesc('visited_at');
        if ($r->query('from')) {
            $q->where('visited_at', '>=', $this->q->day((string) $r->query('from'))[0]);
        }
        if ($r->query('to')) {
            $q->where('visited_at', '<=', $this->q->day((string) $r->query('to'))[1]);
        }

        return $this->page($r, $q, function ($v) {
            $l = \App\Models\CrmLead::query()->with(['branch', 'source'])->find($v->lead_id);

            return ['id' => $v->uuid, 'visited_at' => $v->visited_at->setTimezone(CrmService::TZ)->toIso8601String(), 'purpose' => $v->purpose, 'contact_person' => $v->contact_person, 'notes' => $v->notes,
                'lead' => ['id' => $l?->uuid, 'lead_no' => $l?->lead_no, 'name' => $l?->name, 'phone' => $l?->phone, 'status' => $l?->status], 'branch' => $l?->branch?->name, 'source' => $l?->source?->name,
                'recorded_by' => User::query()->whereKey($v->recorded_by)->value('name')];
        });
    }

    public function visitorStore(Request $r): JsonResponse
    {
        $res = $this->crm->recordVisitor($r->user(), $r->all());

        return response()->json(['data' => $this->q->lead($res['lead'], true), 'lead_created' => $res['created'], 'visit_id' => $res['visit']->uuid], $res['created'] ? 201 : 200);
    }

    // ---------------------------------------------------------------- sources

    public function sources(Request $r): JsonResponse
    {
        $company = Company::query()->where('uuid', (string) $r->query('company'))->first();
        $q = CrmSource::query()->when($company, fn ($x) => $x->where('company_id', $company->id))->when($r->query('status'), fn ($x, $s) => $x->where('status', $s))->orderBy('sort_order')->orderBy('name');

        return response()->json(['data' => $q->get()->map(fn ($s) => ['id' => $s->uuid, 'code' => $s->code, 'name' => $s->name, 'name_bn' => $s->name_bn, 'description' => $s->description, 'color' => $s->color, 'canonical' => $s->canonical,
            'sort_order' => $s->sort_order, 'status' => $s->status, 'leads' => \App\Models\CrmLead::query()->where('source_id', $s->id)->count()])->values(), 'meta' => ['canonical' => CrmService::CANONICAL]]);
    }

    private function source(string $uuid): CrmSource
    {
        $s = CrmSource::query()->where('uuid', $uuid)->first();
        if (! $s) {
            throw new RuleViolation('not_found', 'Source not found.', 404);
        }

        return $s;
    }

    public function sourceStore(Request $r): JsonResponse
    {
        $s = $this->crm->saveSource($r->user(), $r->all());

        return response()->json(['data' => ['id' => $s->uuid, 'name' => $s->name]], 201);
    }

    public function sourceUpdate(Request $r, string $uuid): JsonResponse
    {
        $s = $this->crm->saveSource($r->user(), $r->all(), $this->source($uuid));

        return response()->json(['data' => ['id' => $s->uuid, 'name' => $s->name]]);
    }

    public function sourceStatus(string $uuid, string $to): JsonResponse
    {
        $s = $this->crm->setSourceStatus($this->source($uuid), $to === 'archive' ? 'archived' : 'active');

        return response()->json(['data' => ['id' => $s->uuid, 'status' => $s->status]]);
    }

    // ---------------------------------------------------------------- follow-ups

    public function followups(Request $r): JsonResponse
    {
        return $this->page($r, $this->q->followups($r->query()), fn ($f) => $this->q->followupRow($f));
    }

    public function followupStore(Request $r): JsonResponse
    {
        $f = $this->crm->createFollowup($r->user(), $this->crm->lead((string) $r->input('lead')), $r->all());

        return response()->json(['data' => $this->q->followupRow($f)], 201);
    }

    public function followupAction(Request $r, string $uuid, string $to): JsonResponse
    {
        $f = $this->crm->followup($uuid);
        $f = match ($to) {
            'complete' => $this->crm->completeFollowup($r->user(), $f, $r->all()),
            'reschedule' => $this->crm->rescheduleFollowup($r->user(), $f, $r->all()),
            'cancel' => $this->crm->cancelFollowup($r->user(), $f, (string) $r->input('reason')),
        };

        return response()->json(['data' => $this->q->followupRow($f)]);
    }

    // ---------------------------------------------------------------- overview

    public function overview(Request $r): JsonResponse
    {
        $base = $this->q->filters($this->q->leads(), $r->query());
        if ($r->query('mine')) {
            $base->where(fn ($w) => $w->where('crm_leads.assigned_user_id', $r->user()->id)->orWhere('crm_leads.created_by', $r->user()->id));
        }

        // Every active source of the company is listed, also with 0 leads, so the owner sees which channels bring nothing.
        $counted = collect($this->q->bySource($base))->map(fn ($x) => (array) $x);
        $zero = \App\Models\CrmSource::query()
            ->when($r->query('company'), fn ($q, $c) => $q->where('company_id', \App\Models\Company::query()->where('uuid', (string) $c)->value('id') ?: 0))
            ->where('status', 'active')->where('canonical', '!=', 'unknown')->whereNotIn('uuid', $counted->pluck('id')->all())->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'canonical' => $x->canonical, 'color' => $x->color, 'leads' => 0]);

        return response()->json(['data' => $this->q->metrics($base), 'sources' => $counted->concat($zero)->values()]);
    }
}
