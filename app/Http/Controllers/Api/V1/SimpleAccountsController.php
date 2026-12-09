<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SimpleEntry;
use App\Services\Overview\OverviewFilters;
use App\Services\SimpleAccounts\SimpleAccountsService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Simple income / expense accounts. Every route is permission-guarded; company scope is applied by the models. */
class SimpleAccountsController extends Controller
{
    public function __construct(private SimpleAccountsService $svc, private AccessService $access) {}

    private function filters(Request $request): OverviewFilters
    {
        $request->validate([
            'range' => ['nullable', 'string', 'max:20'], 'from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10'],
            'company' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'category' => ['nullable', 'string', 'max:80'],
        ]);

        return OverviewFilters::fromArray($request->query() + ['range' => 'all_time']);
    }

    public function summary(Request $request): JsonResponse
    {
        $f = $this->filters($request);

        return response()->json([
            'meta' => ['range' => $f->range, 'from' => $f->from, 'to' => $f->to, 'generated_at' => now()->utc()->toIso8601String(),
                'basis' => 'Collected = payments received in the period. Expenses = expense entries in the period. Profit = collected - expenses. Dues = billed income minus payments, as of the end date.'],
        ] + $this->svc->summary($f, $request->query('category')));
    }

    public function entries(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $request->validate(['kind' => ['nullable', Rule::in(['income', 'expense'])], 'status' => ['nullable', Rule::in(['active', 'void'])], 'q' => ['nullable', 'string', 'max:80'], 'due_only' => ['nullable', 'boolean']]);
        $q = SimpleEntry::query()->with(['company', 'branch'])->when($f->company, fn ($x) => $x->where('company_id', $f->company->id))
            ->when($f->branch, fn ($x) => $x->where('branch_id', $f->branch->id))
            ->when($f->from, fn ($x) => $x->where('entry_date', '>=', $f->from))->where('entry_date', '<=', $f->to)
            ->when($request->query('kind'), fn ($x, $k) => $x->where('kind', $k))
            ->where('status', $request->query('status', 'active'))
            ->when($request->query('category'), fn ($x, $c) => $x->where('category', $c))
            ->when($request->query('q'), fn ($x, $s) => $x->where(fn ($y) => $y->where('party', 'like', '%'.$s.'%')->orWhere('description', 'like', '%'.$s.'%')->orWhere('category', 'like', '%'.$s.'%')));
        $this->svc->visible($q);
        $page = $q->orderByDesc('entry_date')->orderByDesc('id')->paginate(25);
        $rows = collect($page->items())->map(fn (SimpleEntry $e) => $this->svc->present($e))->values();
        if ($request->boolean('due_only')) {
            $rows = $rows->filter(fn ($r) => $r['due'] !== '0.00')->values();
        }

        return response()->json(['data' => $rows, 'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()]]);
    }

    public function options(Request $request): JsonResponse
    {
        $companies = Company::query()->where('status', '!=', 'archived')->orderBy('name')->get();
        $recordIds = $this->access->companyIds('simple.entry.record');
        $branches = Branch::query()->where('status', '!=', 'archived')->whereIn('company_id', $companies->pluck('id'))->orderBy('name')->get();
        $byId = $companies->keyBy('id');
        $cats = SimpleEntry::query()->whereNotNull('category')->distinct()->orderBy('category')->limit(100)->pluck('category');

        return response()->json(['data' => [
            'companies' => $companies->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn, 'can_record' => $recordIds === null || in_array($c->id, $recordIds, true), 'branch_required' => ($recordIds === null || in_array($c->id, $recordIds, true)) && ! $this->access->can('simple.entry.record', $c->id)])->values(),
            'branches' => $branches->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn, 'company' => $byId[$b->company_id]->uuid])->values(),
            'categories' => $cats,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'kind' => ['required', Rule::in(['income', 'expense'])],
            'entry_date' => ['required', 'string', 'size:10'], 'category' => ['nullable', 'string', 'max:80'], 'party' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'], 'amount' => ['required', 'string', 'max:20'], 'received' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json(['data' => $this->svc->present($this->svc->create($request->user(), $d))], 201);
    }

    private function entry(string $uuid): SimpleEntry
    {
        $e = SimpleEntry::query()->with(['company', 'branch'])->where('uuid', $uuid)->first();
        if (! $e) {
            throw new RuleViolation('not_found', 'Entry not found.', 404);
        }

        return $e;
    }

    public function pay(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['amount' => ['required', 'string', 'max:20'], 'paid_on' => ['required', 'string', 'size:10'], 'note' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => $this->svc->present($this->svc->addPayment($request->user(), $this->entry($uuid), $d))]);
    }

    public function void(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json(['data' => $this->svc->present($this->svc->void($request->user(), $this->entry($uuid), $d['reason']))]);
    }
}
