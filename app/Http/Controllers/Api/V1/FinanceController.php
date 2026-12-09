<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SimpleAccount;
use App\Models\SimpleAttachment;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Models\SimpleRecurring;
use App\Services\Overview\OverviewFilters;
use App\Services\SimpleAccounts\FinanceReports;
use App\Services\SimpleAccounts\FinanceService;
use App\Services\SimpleAccounts\SimpleAccountsService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Phase 05 income / expense management. Route middleware is the first gate; the services re-check company and branch. */
class FinanceController extends Controller
{
    public function __construct(private FinanceService $fin, private FinanceReports $reports, private SimpleAccountsService $simple, private AccessService $access) {}

    private function filters(Request $request): OverviewFilters
    {
        $request->validate(['range' => ['nullable', 'string', 'max:20'], 'from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10'], 'company' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26']]);

        return OverviewFilters::fromArray($request->query() + ['range' => 'all_time']);
    }

    private function entry(string $uuid): SimpleEntry
    {
        $e = SimpleEntry::query()->with(SimpleAccountsService::WITH)->where('uuid', $uuid)->first();
        $visible = $e ? $this->simple->visible(SimpleEntry::query()->whereKey($e->id))->exists() : false;
        if (! $e || ! $visible) {
            throw new RuleViolation('not_found', 'Entry not found.', 404);
        }

        return $e;
    }

    private function out(SimpleEntry $e, int $status = 200, array $extra = []): JsonResponse
    {
        return response()->json(['data' => $this->simple->present($e)] + $extra, $status);
    }

    // ---------------------------------------------------------------- lookups

    public function options(Request $request): JsonResponse
    {
        $companies = Company::query()->where('status', '!=', 'archived')->orderBy('name')->get();
        $recordIds = $this->access->companyIds('simple.entry.record');
        $branches = Branch::query()->where('status', '!=', 'archived')->whereIn('company_id', $companies->pluck('id'))->orderBy('name')->get();
        $byId = $companies->keyBy('id');
        $cats = SimpleCategory::query()->orderBy('sort_order')->orderBy('name')->get();
        $catUuid = $cats->pluck('uuid', 'id');
        $user = $request->user();

        return response()->json(['data' => [
            'companies' => $companies->map(function ($c) use ($recordIds, $user) {
                $can = $recordIds === null || in_array($c->id, $recordIds, true);
                $lim = $this->fin->limitFor($user, $c, null);

                return ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn, 'can_record' => $can, 'branch_required' => $can && ! $this->access->can('simple.entry.record', $c->id),
                    'can_manage_categories' => $this->access->can('simple.category.manage', $c->id), 'can_manage_accounts' => $this->access->can('simple.account.manage', $c->id),
                    'can_manage_recurring' => $this->access->can('simple.recurring.manage', $c->id), 'can_approve' => $this->access->can('simple.entry.approve', $c->id),
                    'expense_limit' => Money::format((int) $lim['amount_minor']), 'limit_source' => $lim['source']];
            })->values(),
            'branches' => $branches->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn, 'company' => $byId[$b->company_id]->uuid])->values(),
            'categories' => $cats->map(fn ($c) => ['id' => $c->uuid, 'company' => $byId[$c->company_id]->uuid ?? null, 'branch' => $c->branch_id ? ($branches->firstWhere('id', $c->branch_id)?->uuid) : null,
                'kind' => $c->kind, 'parent' => $c->parent_id ? ($catUuid[$c->parent_id] ?? null) : null, 'name' => $c->name, 'name_bn' => $c->name_bn, 'description' => $c->description,
                'reporting_group' => $c->reporting_group, 'sort_order' => $c->sort_order, 'status' => $c->status])->values(),
            'accounts' => $this->reports->accounts(),
            'methods' => FinanceService::METHODS, 'income_natures' => FinanceService::INCOME_NATURES, 'account_types' => SimpleAccount::TYPES, 'frequencies' => FinanceService::FREQUENCIES,
        ]]);
    }

    public function dashboard(): JsonResponse
    {
        return response()->json(['data' => $this->reports->dashboard()]);
    }

    public function report(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $request->validate(['group' => ['required', Rule::in(['category', 'branch', 'manager', 'account', 'company'])]]);

        return response()->json(['meta' => ['range' => $f->range, 'from' => $f->from, 'to' => $f->to]] + $this->reports->report($request->query('group'), $f));
    }

    // ----------------------------------------------------------- transactions

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $request->validate(['kind' => ['nullable', Rule::in(['income', 'expense'])], 'status' => ['nullable', 'string', 'max:20'], 'approval' => ['nullable', 'string', 'max:12'], 'category' => ['nullable', 'string', 'size:26'],
            'account' => ['nullable', 'string', 'size:26'], 'manager' => ['nullable', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:80'], 'sort' => ['nullable', Rule::in(['entry_date', 'amount', 'txn_no', 'created_at'])], 'dir' => ['nullable', Rule::in(['asc', 'desc'])], 'page' => ['nullable', 'integer', 'min:1']]);
        $q = SimpleEntry::query()->with(SimpleAccountsService::WITH)
            ->when($f->company, fn ($x) => $x->where('company_id', $f->company->id))->when($f->branch, fn ($x) => $x->where('branch_id', $f->branch->id))
            ->when($f->from, fn ($x) => $x->where('entry_date', '>=', $f->from))->where('entry_date', '<=', $f->to)
            ->when($request->query('kind'), fn ($x, $k) => $x->where('kind', $k))
            ->when($request->query('status'), fn ($x, $s) => $x->where('status', $s))
            ->when($request->query('approval'), fn ($x, $s) => $x->where('approval', $s))
            ->when($request->query('category'), fn ($x, $c) => $x->whereIn('category_id', SimpleCategory::query()->where('uuid', $c)->pluck('id')))
            ->when($request->query('account'), fn ($x, $c) => $x->whereIn('account_id', SimpleAccount::query()->where('uuid', $c)->pluck('id')))
            ->when($request->query('manager'), fn ($x, $c) => $x->whereIn('created_by', \App\Models\User::query()->where('uuid', $c)->pluck('id')))
            ->when($request->query('q'), fn ($x, $s) => $x->where(fn ($y) => $y->where('party', 'like', '%'.$s.'%')->orWhere('description', 'like', '%'.$s.'%')->orWhere('category', 'like', '%'.$s.'%')->orWhere('txn_no', 'like', '%'.$s.'%')->orWhere('reference', 'like', '%'.$s.'%')));
        $this->simple->visible($q);
        $sort = $request->query('sort', 'entry_date');
        $page = $q->orderBy($sort, $request->query('dir', 'desc'))->orderByDesc('id')->paginate(25);
        $rows = collect($page->items())->map(fn (SimpleEntry $e) => $this->simple->present($e))->values();

        return response()->json(['data' => $rows, 'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()]]);
    }

    public function show(string $uuid): JsonResponse
    {
        $e = $this->entry($uuid);
        $history = DB::table('simple_status_history')->where('simple_entry_id', $e->id)->orderBy('id')->get()->map(fn ($h) => ['from' => $h->from_status, 'to' => $h->to_status, 'note' => $h->note, 'at' => $h->created_at,
            'by' => $h->actor_id ? \App\Models\User::query()->whereKey($h->actor_id)->value('name') : null]);
        $files = SimpleAttachment::query()->where('simple_entry_id', $e->id)->whereNull('removed_at')->get()->map(fn ($a) => ['id' => $a->uuid, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => $a->size_bytes]);
        $pays = $e->payments()->orderBy('paid_on')->get()->map(fn ($p) => ['amount' => Money::format((int) $p->amount_minor), 'paid_on' => $p->paid_on->toDateString(), 'note' => $p->note]);
        $policy = $e->policy_snapshot ? ['limit' => isset($e->policy_snapshot['limit_minor']) ? Money::format((int) $e->policy_snapshot['limit_minor']) : null, 'limit_source' => $e->policy_snapshot['limit_source'] ?? null] : null;

        return $this->out($e, 200, ['history' => $history, 'attachments' => $files, 'payments' => $pays, 'policy' => $policy,
            'journal_references' => [], 'journal_note' => 'Simple accounts do not create journal entries.']);
    }

    private function rules(): array
    {
        return ['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'entry_date' => ['required', 'string', 'size:10'], 'amount' => ['required', 'string', 'max:20'],
            'category_id' => ['required', 'string', 'size:26'], 'subcategory_id' => ['nullable', 'string', 'size:26'], 'account_id' => ['required', 'string', 'size:26'], 'nature' => ['nullable', 'string', 'max:24'],
            'payment_method' => ['nullable', Rule::in(FinanceService::METHODS)], 'party' => ['nullable', 'string', 'max:120'], 'reference' => ['nullable', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:255'],
            'received' => ['nullable', 'string', 'max:20'], 'idempotency_key' => ['nullable', 'string', 'max:64'], 'action' => ['nullable', Rule::in(['draft', 'submit'])]];
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, ['income', 'expense'], true), 404);
        $d = $request->validate($this->rules());
        $e = $this->fin->record($request->user(), $d + ['kind' => $kind], $dup);

        return $this->out($e, $dup ? 200 : 201, ['duplicate' => $dup]);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(array_map(fn ($r) => array_values(array_filter($r, fn ($x) => $x !== 'required')), $this->rules()));

        return $this->out($this->fin->updateDraft($request->user(), $this->entry($uuid), $d));
    }

    public function submit(Request $request, string $uuid): JsonResponse
    {
        return $this->out($this->fin->submit($request->user(), $this->entry($uuid)));
    }

    public function approve(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        return $this->out($this->fin->decide($request->user(), $this->entry($uuid), true, $d['note'] ?? null));
    }

    public function reject(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->out($this->fin->decide($request->user(), $this->entry($uuid), false, $d['reason']));
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->out($this->fin->cancel($request->user(), $this->entry($uuid), $d['reason']));
    }

    public function reverse(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->out($this->simple->void($request->user(), $this->entry($uuid), $d['reason']));
    }

    public function correct(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']] + array_map(fn ($r) => array_values(array_filter($r, fn ($x) => $x !== 'required')), $this->rules()));
        $reason = $d['reason'];
        unset($d['reason'], $d['company'], $d['branch'], $d['action'], $d['idempotency_key']);

        return $this->out($this->fin->correct($request->user(), $this->entry($uuid), $reason, $d, $this->simple), 201);
    }

    public function pay(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['amount' => ['required', 'string', 'max:20'], 'paid_on' => ['required', 'string', 'size:10'], 'note' => ['nullable', 'string', 'max:255'], 'account_id' => ['nullable', 'string', 'size:26'], 'payment_method' => ['nullable', Rule::in(FinanceService::METHODS)]]);

        return $this->out($this->simple->addPayment($request->user(), $this->entry($uuid), $d));
    }

    public function document(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->reports->document($this->entry($uuid))]);
    }

    // ------------------------------------------------------------ attachments

    public function upload(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $e = $this->entry($uuid);
        $a = $this->fin->attach($request->user(), $e, $request->file('file'));

        return response()->json(['data' => ['id' => $a->uuid, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => $a->size_bytes]], 201);
    }

    private function attachment(SimpleEntry $e, string $id): SimpleAttachment
    {
        $a = SimpleAttachment::query()->where('uuid', $id)->where('simple_entry_id', $e->id)->whereNull('removed_at')->first();
        if (! $a) {
            throw new RuleViolation('not_found', 'File not found.', 404);
        }

        return $a;
    }

    public function download(string $uuid, string $file)
    {
        $a = $this->attachment($this->entry($uuid), $file);
        abort_unless(Storage::disk('local')->exists($a->stored_path), 404);

        return Storage::disk('local')->download($a->stored_path, $a->original_name, ['Content-Type' => $a->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function removeFile(Request $request, string $uuid, string $file): JsonResponse
    {
        $e = $this->entry($uuid);
        $this->fin->removeAttachment($request->user(), $e, $this->attachment($e, $file));

        return response()->json(['data' => ['removed' => true]]);
    }

    // ------------------------------------------------- categories / accounts

    private function find(string $model, string $uuid)
    {
        $m = $model::query()->where('uuid', $uuid)->first();
        if (! $m) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }

        return $m;
    }

    private function catOut(SimpleCategory $c): array
    {
        return ['id' => $c->uuid, 'kind' => $c->kind, 'name' => $c->name, 'name_bn' => $c->name_bn, 'status' => $c->status, 'parent' => $c->parent_id ? SimpleCategory::query()->whereKey($c->parent_id)->value('uuid') : null];
    }

    public function categoryStore(Request $request): JsonResponse
    {
        $d = $request->validate(['company' => ['required', 'string', 'size:26'], 'kind' => ['required', Rule::in(['income', 'expense'])], 'name' => ['required', 'string', 'max:80'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'parent' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'description' => ['nullable', 'string', 'max:255'], 'reporting_group' => ['nullable', 'string', 'max:60'], 'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000']]);

        return response()->json(['data' => $this->catOut($this->fin->saveCategory($request->user(), $d))], 201);
    }

    public function categoryUpdate(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['name' => ['nullable', 'string', 'max:80'], 'name_bn' => ['nullable', 'string', 'max:120'], 'parent' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'],
            'description' => ['nullable', 'string', 'max:255'], 'reporting_group' => ['nullable', 'string', 'max:60'], 'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'], 'status' => ['nullable', Rule::in(['active', 'archived'])]]);
        $d = array_filter($d, fn ($v, $k) => $v !== null || in_array($k, ['parent', 'branch', 'name_bn', 'description', 'reporting_group'], true) && $request->has($k), ARRAY_FILTER_USE_BOTH);

        return response()->json(['data' => $this->catOut($this->fin->saveCategory($request->user(), $d, $this->find(SimpleCategory::class, $uuid)))]);
    }

    public function accountStore(Request $request): JsonResponse
    {
        $d = $request->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'name' => ['required', 'string', 'max:80'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(SimpleAccount::TYPES)], 'opening' => ['nullable', 'string', 'max:20']]);
        $a = $this->fin->saveAccount($request->user(), $d);

        return response()->json(['data' => ['id' => $a->uuid, 'name' => $a->name, 'type' => $a->type, 'status' => $a->status]], 201);
    }

    public function accountUpdate(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['name' => ['nullable', 'string', 'max:80'], 'name_bn' => ['nullable', 'string', 'max:120'], 'type' => ['nullable', Rule::in(SimpleAccount::TYPES)], 'branch' => ['nullable', 'string', 'size:26'],
            'opening' => ['nullable', 'string', 'max:20'], 'status' => ['nullable', Rule::in(['active', 'archived'])]]);
        $d = array_filter($d, fn ($v, $k) => $v !== null || ($k === 'branch' && $request->has('branch')), ARRAY_FILTER_USE_BOTH);
        $a = $this->fin->saveAccount($request->user(), $d, $this->find(SimpleAccount::class, $uuid));

        return response()->json(['data' => ['id' => $a->uuid, 'name' => $a->name, 'type' => $a->type, 'status' => $a->status]]);
    }

    // -------------------------------------------------------------- recurring

    private function recOut(SimpleRecurring $r): array
    {
        return ['id' => $r->uuid, 'title' => $r->title, 'payee' => $r->payee, 'amount' => Money::format((int) $r->amount_minor), 'frequency' => $r->frequency, 'next_due' => $r->next_due->toDateString(), 'status' => $r->status,
            'company' => Company::query()->whereKey($r->company_id)->value('uuid'), 'branch' => $r->branch_id ? Branch::query()->whereKey($r->branch_id)->value('uuid') : null,
            'category' => SimpleCategory::query()->find($r->category_id)?->only(['uuid', 'name', 'name_bn']), 'account' => $r->account_id ? SimpleAccount::query()->find($r->account_id)?->only(['uuid', 'name']) : null];
    }

    public function recurringIndex(): JsonResponse
    {
        $q = SimpleRecurring::query();
        $this->simple->visible($q, 'simple_recurring');

        return response()->json(['data' => $q->orderBy('next_due')->get()->map(fn ($r) => $this->recOut($r))->values()]);
    }

    private function recRules(bool $create): array
    {
        $req = $create ? 'required' : 'nullable';

        return ['company' => $create ? ['required', 'string', 'size:26'] : ['nullable'], 'branch' => ['nullable', 'string', 'size:26'], 'title' => [$req, 'string', 'max:120'], 'payee' => ['nullable', 'string', 'max:120'], 'amount' => [$req, 'string', 'max:20'],
            'frequency' => [$req, Rule::in(FinanceService::FREQUENCIES)], 'next_due' => [$req, 'string', 'size:10'], 'category_id' => [$req, 'string', 'size:26'], 'account_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', Rule::in(['active', 'paused'])]];
    }

    public function recurringStore(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->recOut($this->fin->saveRecurring($request->user(), $request->validate($this->recRules(true))))], 201);
    }

    public function recurringUpdate(Request $request, string $uuid): JsonResponse
    {
        $d = array_filter($request->validate($this->recRules(false)), fn ($v) => $v !== null);

        return response()->json(['data' => $this->recOut($this->fin->saveRecurring($request->user(), $d, $this->find(SimpleRecurring::class, $uuid)))]);
    }

    public function recurringGenerate(Request $request): JsonResponse
    {
        return response()->json(['data' => ['drafts_created' => $this->fin->generateDue($request->user())]]);
    }
}
