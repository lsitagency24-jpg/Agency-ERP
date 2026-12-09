<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialParty;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\SimpleAccounts\InvoiceService;
use App\Services\SimpleAccounts\SimpleAccountsService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 06 step 1: customers, invoices, customer payments, receivables. Route middleware is the first gate; services re-check. */
class BillingController extends Controller
{
    public function __construct(private InvoiceService $svc, private SimpleAccountsService $simple, private AccessService $access) {}

    private function find(string $model, string $uuid)
    {
        $m = $model::query()->where('uuid', $uuid)->first();
        if (! $m || ! $this->simple->visible($model::query()->whereKey($m->id), $m->getTable())->exists()) {
            throw new RuleViolation('not_found', 'Record not found.', 404);
        }

        return $m;
    }

    private function scoped(Request $request, $q, string $table)
    {
        $this->simple->visible($q, $table);
        foreach (['company' => [Company::class, 'company_id'], 'branch' => [Branch::class, 'branch_id']] as $k => [$model, $col]) {
            if ($request->query($k)) {
                $q->where($table.'.'.$col, $model::query()->where('uuid', (string) $request->query($k))->value('id') ?: 0);
            }
        }
        if ($request->query('party')) {
            $q->where($table.'.party_id', FinancialParty::query()->where('uuid', (string) $request->query('party'))->value('id') ?: 0);
        }

        return $q;
    }

    private function page(Request $request, $q, callable $map): JsonResponse
    {
        $per = max(1, min(100, (int) $request->query('per_page', 25)));
        $p = $q->paginate($per, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json(['data' => collect($p->items())->map($map)->values(), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $per]]);
    }

    public function options(): JsonResponse
    {
        $companies = Company::query()->where('status', '!=', 'archived')->orderBy('name')->get();

        return response()->json(['data' => ['companies' => $companies->map(fn ($c) => ['id' => $c->uuid, 'can_manage_parties' => $this->access->can('finance.party.manage', $c->id), 'can_invoice' => $this->access->can('finance.invoice.manage', $c->id), 'can_receive' => $this->access->can('finance.payment.record', $c->id)])->values(), 'methods' => ['cash', 'bank', 'bkash', 'nagad', 'rocket', 'other']]]);
    }

    // ------------------------------------------------------------ parties

    public function parties(Request $request): JsonResponse
    {
        $q = $this->scoped($request, FinancialParty::query(), 'financial_parties')->orderBy('name');
        if ($request->query('status')) {
            $q->where('status', (string) $request->query('status'));
        } else {
            $q->where('status', 'active');
        }
        if ($request->query('type') && in_array($request->query('type'), ['customer', 'supplier', 'both'], true)) {
            $q->whereIn('type', $request->query('type') === 'both' ? ['both'] : [(string) $request->query('type'), 'both']);
        }
        if ($s = trim((string) $request->query('q', ''))) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('name_bn', 'like', $like));
        }

        return $this->page($request, $q, fn ($p) => $this->svc->presentParty($p));
    }

    public function partyStore(Request $request): JsonResponse
    {
        $in = $request->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'type' => ['nullable', 'string', 'max:12'], 'name' => ['required', 'string', 'max:190'], 'name_bn' => ['nullable', 'string', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:255'], 'organization' => ['nullable', 'string', 'max:190'], 'tax_id' => ['nullable', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:2000'], 'force' => ['nullable', 'boolean']]);

        return response()->json(['data' => $this->svc->presentParty($this->svc->saveParty($request->user(), $in, null, (bool) ($in['force'] ?? false)))], 201);
    }

    public function partyShow(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->presentParty($this->find(FinancialParty::class, $uuid))]);
    }

    public function partyUpdate(Request $request, string $uuid): JsonResponse
    {
        $in = $request->validate(['type' => ['nullable', 'string', 'max:12'], 'name' => ['required', 'string', 'max:190'], 'name_bn' => ['nullable', 'string', 'max:190'], 'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:255'], 'organization' => ['nullable', 'string', 'max:190'], 'tax_id' => ['nullable', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:2000'], 'force' => ['nullable', 'boolean']]);

        return response()->json(['data' => $this->svc->presentParty($this->svc->saveParty($request->user(), $in, $this->find(FinancialParty::class, $uuid), (bool) ($in['force'] ?? false)))]);
    }

    public function partyStatus(Request $request, string $uuid, string $to): JsonResponse
    {
        return response()->json(['data' => $this->svc->presentParty($this->svc->setPartyStatus($request->user(), $this->find(FinancialParty::class, $uuid), $to === 'archive' ? 'archived' : 'active'))]);
    }

    /** Customer statement: invoices raise the balance, receipts lower it; the running balance is computed from the sub-ledger rows. */
    public function partyStatement(string $uuid): JsonResponse
    {
        $p = $this->find(FinancialParty::class, $uuid);
        $rows = [];
        foreach (Invoice::query()->where(['party_id' => $p->id, 'status' => 'issued'])->get() as $i) {
            $rows[] = ['date' => $i->invoice_date->toDateString(), 'sort' => $i->id, 'type' => 'invoice', 'ref' => $i->number, 'debit' => (int) $i->total_minor, 'credit' => 0];
        }
        foreach (Receipt::query()->where(['party_id' => $p->id, 'status' => 'active'])->get() as $r) {
            $rows[] = ['date' => $r->received_on->toDateString(), 'sort' => $r->id, 'type' => 'payment', 'ref' => $r->number, 'debit' => 0, 'credit' => (int) $r->amount_minor];
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['type'], $a['sort']] <=> [$b['date'], $b['type'], $b['sort']]);
        $bal = 0;
        $out = [];
        foreach ($rows as $r) {
            $bal += $r['debit'] - $r['credit'];
            $out[] = ['date' => $r['date'], 'type' => $r['type'], 'ref' => $r['ref'], 'debit' => Money::format($r['debit']), 'credit' => Money::format($r['credit']), 'balance' => Money::format($bal)];
        }

        return response()->json(['data' => ['party' => $this->svc->presentParty($p), 'rows' => $out, 'closing_balance' => Money::format($bal),
            'note' => 'Positive balance = the customer owes us; negative = the customer has paid ahead (advance). Payments are listed in full, including the part held as advance.']]);
    }

    // ------------------------------------------------------------ invoices

    public function invoices(Request $request): JsonResponse
    {
        $q = $this->scoped($request, Invoice::query(), 'invoices')->orderByDesc('invoices.id');
        if ($s = $request->query('status')) {
            $q->where('invoices.status', (string) $s);
        }
        if ($request->query('from')) {
            $q->where('invoices.invoice_date', '>=', (string) $request->query('from'));
        }
        if ($request->query('to')) {
            $q->where('invoices.invoice_date', '<=', (string) $request->query('to'));
        }
        if ($s = trim((string) $request->query('q', ''))) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('invoices.number', 'like', $like)->orWhere('invoices.reference', 'like', $like)->orWhereIn('invoices.party_id', FinancialParty::query()->withoutGlobalScopes()->where('name', 'like', $like)->pluck('id')));
        }
        $ps = $request->query('payment_status');
        if ($ps && in_array($ps, ['unpaid', 'partial', 'paid', 'overdue'], true)) {
            // Payment status is derived from payments, so it is filtered on the paged result set's source rows.
            $ids = $q->clone()->where('invoices.status', 'issued')->get()->filter(function ($i) use ($ps) {
                $d = $this->svc->presentInvoice($i);

                return $ps === 'overdue' ? $d['overdue'] : $d['payment_status'] === $ps;
            })->pluck('id');
            $q->whereIn('invoices.id', $ids ?: [0]);
        }

        return $this->page($request, $q, fn ($i) => $this->svc->presentInvoice($i));
    }

    public function invoiceStore(Request $request): JsonResponse
    {
        $in = $this->invoiceInput($request, true);

        return response()->json(['data' => $this->svc->presentInvoice($this->svc->saveInvoice($request->user(), $in), true)], 201);
    }

    private function invoiceInput(Request $request, bool $create): array
    {
        $rules = ['party' => ['required', 'string', 'size:26'], 'invoice_date' => ['required', 'string', 'max:10'], 'due_date' => ['nullable', 'string', 'max:10'], 'reference' => ['nullable', 'string', 'max:190'], 'category_id' => ['nullable', 'string', 'size:26'],
            'notes' => ['nullable', 'string', 'max:2000'], 'terms' => ['nullable', 'string', 'max:2000'], 'discount' => ['nullable', 'string', 'max:20'], 'idempotency_key' => ['nullable', 'string', 'max:80'],
            'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.description' => ['required', 'string', 'max:255'], 'items.*.quantity' => ['nullable', 'string', 'max:12'], 'items.*.unit_price' => ['required', 'string', 'max:20'], 'items.*.discount' => ['nullable', 'string', 'max:20']];
        if ($create) {
            $rules += ['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26']];
        }

        return $request->validate($rules);
    }

    public function invoiceShow(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->presentInvoice($this->find(Invoice::class, $uuid), true)]);
    }

    public function invoiceUpdate(Request $request, string $uuid): JsonResponse
    {
        $inv = $this->find(Invoice::class, $uuid);

        return response()->json(['data' => $this->svc->presentInvoice($this->svc->saveInvoice($request->user(), $this->invoiceInput($request, false), $inv), true)]);
    }

    public function invoiceIssue(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->presentInvoice($this->svc->issue($request->user(), $this->find(Invoice::class, $uuid)), true)]);
    }

    public function invoiceCancel(Request $request, string $uuid): JsonResponse
    {
        $in = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json(['data' => $this->svc->presentInvoice($this->svc->cancelDraft($request->user(), $this->find(Invoice::class, $uuid), $in['reason']), true)]);
    }

    public function invoiceDocument(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->invoiceDocument($this->find(Invoice::class, $uuid))]);
    }

    // ------------------------------------------------------------ payments (receipts)

    public function payments(Request $request): JsonResponse
    {
        $q = $this->scoped($request, Receipt::query(), 'receipts')->orderByDesc('receipts.received_on')->orderByDesc('receipts.id');
        if ($request->query('from')) {
            $q->where('receipts.received_on', '>=', (string) $request->query('from'));
        }
        if ($request->query('to')) {
            $q->where('receipts.received_on', '<=', (string) $request->query('to'));
        }
        if ($request->query('advance') === '1') {
            $q->whereRaw('receipts.advance_minor - receipts.advance_applied_minor > 0');
        }

        return $this->page($request, $q, fn ($r) => $this->svc->presentReceipt($r));
    }

    public function paymentStore(Request $request): JsonResponse
    {
        $in = $request->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'party' => ['required', 'string', 'size:26'], 'received_on' => ['required', 'string', 'max:10'], 'amount' => ['required', 'string', 'max:20'],
            'account_id' => ['required', 'string', 'size:26'], 'payment_method' => ['nullable', 'string', 'max:20'], 'reference' => ['nullable', 'string', 'max:190'], 'note' => ['nullable', 'string', 'max:1000'], 'keep_advance' => ['nullable', 'boolean'], 'idempotency_key' => ['nullable', 'string', 'max:80'],
            'allocations' => ['nullable', 'array', 'max:50'], 'allocations.*.invoice' => ['required', 'string', 'size:26'], 'allocations.*.amount' => ['required', 'string', 'max:20']]);
        $r = $this->svc->receive($request->user(), $in, $dup);

        return response()->json(['data' => $this->svc->presentReceipt($r, true), 'duplicate' => $dup], $dup ? 200 : 201);
    }

    public function paymentShow(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->svc->presentReceipt($this->find(Receipt::class, $uuid), true)]);
    }

    public function paymentApplyAdvance(Request $request, string $uuid): JsonResponse
    {
        $in = $request->validate(['invoice' => ['required', 'string', 'size:26'], 'amount' => ['required', 'string', 'max:20']]);

        return response()->json(['data' => $this->svc->presentReceipt($this->svc->applyAdvance($request->user(), $this->find(Receipt::class, $uuid), $in['invoice'], $in['amount']), true)]);
    }

    // ------------------------------------------------------------ receivables

    public function receivables(Request $request): JsonResponse
    {
        $request->validate(['company' => ['nullable', 'string', 'size:26'], 'branch' => ['nullable', 'string', 'size:26'], 'party' => ['nullable', 'string', 'size:26'], 'as_of' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->svc->receivables($request->query())]);
    }
}
