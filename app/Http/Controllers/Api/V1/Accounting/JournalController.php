<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\JournalService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class JournalController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private JournalService $journals) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::in(['draft', 'posted', 'reversed', 'cancelled', 'all'])], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'source' => ['nullable', 'string', 'max:40'], 'q' => ['nullable', 'string', 'max:100']]);
        $book = $this->book($request, 'accounting.journal.view');
        $per = min(100, max(5, (int) $request->query('per_page', 20)));
        $q = JournalEntry::query()->where('accounting_book_id', $book->id)->orderByDesc('entry_date')->orderByDesc('id');
        if (($s = $request->query('status')) && $s !== 'all') {
            $q->where('status', $s);
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if ($request->query($k)) {
                $q->where('entry_date', $op, $request->query($k));
            }
        }
        if ($request->query('source')) {
            $q->where('source_module', $request->query('source'));
        }
        if (($t = trim((string) $request->query('q'))) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $t).'%';
            $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhere('reference', 'like', $like)->orWhere('description', 'like', $like));
        }
        $page = $q->paginate($per);
        $users = DB::table('users')->whereIn('id', $page->pluck('created_by')->merge($page->pluck('posted_by'))->filter()->unique())->pluck('name', 'id');

        return response()->json(['data' => $page->getCollection()->map(fn ($e) => $this->row($e, $users))->values(), 'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $per, 'last_page' => $page->lastPage()], 'book' => $this->present($book->load('company'))]);
    }

    public function show(string $uuid): JsonResponse
    {
        $e = $this->entry($uuid, 'accounting.journal.view');

        return response()->json(['data' => $this->detail($e)]);
    }

    public function store(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.journal.draft');
        $d = $this->validateBody($request);
        $e = $this->journals->createDraft($book, $d, $request->user());

        return response()->json(['data' => $this->detail($e)], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $e = $this->entry($uuid, 'accounting.journal.draft');
        $e = $this->journals->updateDraft($e, $this->validateBody($request), $request->user());

        return response()->json(['data' => $this->detail($e)]);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $e = $this->entry($uuid, 'accounting.journal.draft');
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->detail($this->journals->cancelDraft($e, $d['reason'], $request->user()))]);
    }

    public function post(Request $request, string $uuid): JsonResponse
    {
        $e = $this->entry($uuid, 'accounting.journal.post');
        $r = $this->journals->post($e, $request->user());

        // A duplicate request for an already-posted entry is answered safely and does not post twice.
        return response()->json(['data' => $this->detail($r['entry']), 'replayed' => $r['replayed']], $r['replayed'] ? 200 : 200);
    }

    public function reverse(Request $request, string $uuid): JsonResponse
    {
        $e = $this->entry($uuid, 'accounting.journal.reverse');
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'date' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->detail($this->journals->reverse($e, $d['reason'], $d['date'] ?? null, $request->user()))], 201);
    }

    private function validateBody(Request $request): array
    {
        return $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'], 'reference' => ['nullable', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.account' => ['required', 'string', 'size:26'], 'lines.*.branch' => ['nullable', 'string', 'size:26'],
            // Amounts are strings on purpose: JSON numbers would pass through floating point.
            'lines.*.debit' => ['nullable', 'string', 'max:24'], 'lines.*.credit' => ['nullable', 'string', 'max:24'], 'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function entry(string $uuid, string $permission): JournalEntry
    {
        $e = JournalEntry::query()->where('uuid', $uuid)->with('book.company')->first();
        if (! $e) {
            throw new RuleViolation('not_found', 'Journal entry not found.', 404);
        }
        $this->access->guard($e->book, $permission);

        return $e;
    }

    private function row(JournalEntry $e, $users): array
    {
        return ['uuid' => $e->uuid, 'number' => $e->number, 'status' => $e->status, 'entry_date' => $e->entry_date->toDateString(), 'reference' => $e->reference, 'description' => $e->description,
            'source_module' => $e->source_module, 'total' => Money::format((int) $e->total_minor), 'created_by' => $users[$e->created_by] ?? null, 'posted_by' => $users[$e->posted_by] ?? null, 'is_opening' => $e->is_opening];
    }

    private function detail(JournalEntry $e): array
    {
        $e->load('lines.account:id,uuid,code,name,name_bn');
        $branches = \App\Models\Branch::withoutGlobalScopes()->whereIn('id', $e->lines->pluck('branch_id')->filter())->pluck('name', 'id');
        $users = DB::table('users')->whereIn('id', array_filter([$e->created_by, $e->posted_by]))->pluck('name', 'id');
        $debit = (int) $e->lines->sum('debit_minor');
        $credit = (int) $e->lines->sum('credit_minor');
        $other = fn ($id) => $id ? JournalEntry::query()->whereKey($id)->first(['uuid', 'number', 'entry_date']) : null;
        $rev = $other($e->reversed_by_entry_id);
        $orig = $other($e->reverses_entry_id);

        return $this->row($e, $users) + [
            'book' => $this->present($e->book), 'financial_period' => $e->financial_period_id ? \App\Models\Accounting\FinancialPeriod::query()->whereKey($e->financial_period_id)->value('name') : null,
            'posted_at' => $e->posted_at?->toIso8601String(), 'posted_date' => $e->posted_date?->toDateString(), 'source_id' => $e->source_id, 'correction_reason' => $e->correction_reason,
            'totals' => ['debit' => Money::format($debit), 'credit' => Money::format($credit), 'balanced' => $debit === $credit && $debit > 0],
            'reversal' => $rev ? ['uuid' => $rev->uuid, 'number' => $rev->number] : null, 'reverses' => $orig ? ['uuid' => $orig->uuid, 'number' => $orig->number] : null,
            'lines' => $e->lines->map(fn ($l) => ['account' => ['uuid' => $l->account->uuid, 'code' => $l->account->code, 'name' => $l->account->name, 'name_bn' => $l->account->name_bn],
                'branch' => $l->branch_id ? ($branches[$l->branch_id] ?? null) : null, 'debit' => Money::format($l->debit_minor), 'credit' => Money::format($l->credit_minor), 'description' => $l->description])->values(),
        ];
    }
}
