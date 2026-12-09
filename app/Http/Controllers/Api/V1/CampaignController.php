<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Services\Crm\CampaignService;
use App\Services\Crm\CrmService;
use App\Services\Crm\MarketingOverview;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 10B step 3: marketing campaigns. Route middleware is the first gate; CampaignService re-checks company and branch scope. */
class CampaignController extends Controller
{
    public function __construct(private CampaignService $svc, private CrmService $crm, private AccessService $access, private MarketingOverview $mk) {}

    public function index(Request $r): JsonResponse
    {
        $q = CrmCampaign::query()->orderByDesc('starts_on')->orderByDesc('id');
        if ($r->filled('company')) {
            $q->where('company_id', Company::query()->where('uuid', $r->query('company'))->value('id') ?: 0);
        }
        if ($r->filled('status')) {
            $q->where('status', (string) $r->query('status'));
        }
        if ($r->filled('q')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $r->query('q')).'%';
            $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('campaign_no', 'like', $term));
        }
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $p = $q->paginate($per, ['*'], 'page', max(1, (int) $r->query('page', 1)));
        $ids = collect($p->items())->pluck('id')->all();
        $spend = $this->svc->spend($ids);
        $leads = $this->svc->leadStats($ids);

        return response()->json(['data' => collect($p->items())->map(fn ($c) => $this->svc->present($c, $spend[$c->id] ?? [], $leads[$c->id] ?? ['leads' => 0, 'enrolled' => 0, 'ready' => 0]))->values(),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $per, 'statuses' => CrmCampaign::STATUSES]]);
    }

    /** Totals for the filtered scope. Cost per lead is shown only when recorded spend and attributed leads both exist. */
    public function analytics(Request $r): JsonResponse
    {
        $q = CrmCampaign::query();
        if ($r->filled('company')) {
            $q->where('company_id', Company::query()->where('uuid', $r->query('company'))->value('id') ?: 0);
        }
        $all = $q->get();
        $ids = $all->pluck('id')->all();
        $spend = $this->svc->spend($ids);
        $leads = $this->svc->leadStats($ids);
        $budget = (int) $all->whereIn('status', ['active', 'paused', 'completed', 'draft'])->sum('budget_minor');
        $spent = (int) collect($spend)->sum(fn ($s) => $s['spent'] ?? 0);
        $pending = (int) collect($spend)->sum(fn ($s) => $s['pending'] ?? 0);
        $n = (int) collect($leads)->sum('leads');
        $cpl = $spent > 0 && $n > 0 ? intdiv($spent + intdiv($n, 2), $n) : null;
        $rows = $all->map(fn ($c) => $this->svc->present($c, $spend[$c->id] ?? [], $leads[$c->id] ?? ['leads' => 0, 'enrolled' => 0, 'ready' => 0]))->sortByDesc('leads')->take(5)->values();

        return response()->json(['data' => ['campaigns' => $all->count(), 'active' => $all->where('status', 'active')->count(), 'budget' => Money::format($budget), 'spent' => Money::format($spent), 'pending' => Money::format($pending),
            'leads' => $n, 'enrolled' => (int) collect($leads)->sum('enrolled'), 'cost_per_lead' => $cpl === null ? null : Money::format($cpl), 'cost_per_lead_note' => $cpl === null ? ($n === 0 ? 'no_leads' : 'no_recorded_spend') : null, 'top' => $rows]]);
    }

    /** Marketing dashboard: today, this month, all time and a monthly series. */
    public function marketing(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->mk->build($this->crm->company((string) $r->query('company')))]);
    }

    public function messages(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->mk->messages($this->crm->company((string) $r->query('company')))]);
    }

    public function messageStore(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'sent_on' => ['required', 'string', 'max:10'], 'messages' => ['required'], 'campaign' => ['nullable', 'string', 'size:26'], 'note' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => $this->mk->addMessages($r->user(), $this->crm->company($in['company']), $in)], 201);
    }

    public function messageDelete(Request $r, string $uuid): JsonResponse
    {
        $this->mk->removeMessages($r->user(), $uuid);

        return response()->json(['data' => ['removed' => true]]);
    }

    public function options(Request $r): JsonResponse
    {
        $c = $this->crm->company((string) $r->query('company'));
        $this->crm->need('crm.campaign.view', $c);
        $cats = SimpleCategory::query()->where(['company_id' => $c->id, 'kind' => 'expense', 'status' => 'active'])->whereNull('parent_id')->orderByRaw("CASE WHEN name IN ('Marketing','Advertising') THEN 0 ELSE 1 END")->orderBy('name')->get(['uuid', 'name', 'name_bn']);
        $accs = SimpleAccount::query()->where(['company_id' => $c->id, 'status' => 'active'])->orderBy('name')->get(['uuid', 'name', 'name_bn', 'type', 'branch_id']);
        $branchUuid = fn ($id) => $id ? Branch::query()->whereKey($id)->value('uuid') : null;

        return response()->json(['data' => ['categories' => $cats->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn]), 'accounts' => $accs->map(fn ($x) => ['id' => $x->uuid, 'name' => $x->name, 'name_bn' => $x->name_bn, 'branch' => $branchUuid($x->branch_id)]),
            'methods' => \App\Services\SimpleAccounts\FinanceService::METHODS, 'statuses' => CrmCampaign::STATUSES]]);
    }

    public function show(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->present($this->svc->find($uuid), null, null, true)]);
    }

    public function store(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->svc->present($this->svc->save($r->user(), $r->all()))], 201);
    }

    public function update(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->present($this->svc->save($r->user(), $r->all(), $this->svc->find($uuid)))]);
    }

    public function status(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->present($this->svc->setStatus($r->user(), $this->svc->find($uuid), (string) $r->input('status')))]);
    }

    public function expenseStore(Request $r, string $uuid): JsonResponse
    {
        $res = $this->svc->addExpense($r->user(), $this->svc->find($uuid), $r->all());

        return response()->json(['data' => ['id' => $res['entry']->uuid, 'txn_no' => $res['entry']->txn_no, 'status' => $res['entry']->status, 'duplicate' => $res['duplicate']]], $res['duplicate'] ? 200 : 201);
    }

    public function expenseLink(Request $r, string $uuid): JsonResponse
    {
        $e = $this->svc->linkExpense($r->user(), $this->svc->find($uuid), (string) $r->input('entry'));

        return response()->json(['data' => ['id' => $e->uuid, 'txn_no' => $e->txn_no, 'status' => $e->status]]);
    }

    public function expenseUnlink(Request $r, string $uuid, string $entry): JsonResponse
    {
        $this->svc->unlinkExpense($r->user(), $this->svc->find($uuid), $entry);

        return response()->json(['data' => ['unlinked' => true]]);
    }
}
