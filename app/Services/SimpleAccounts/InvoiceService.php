<?php

namespace App\Services\SimpleAccounts;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialParty;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Models\SimplePayment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Phase 06 step 1: financial parties, invoices and customer payments, built on Simple Accounts (decision A-P6-1).
 * An issued invoice is ONE earned income entry (the bill); every payment is a normal simple payment, so the existing
 * totals, dues and the CEO overview stay the single source. No second ledger. Nothing here edits a recorded amount.
 */
class InvoiceService
{
    public function __construct(private AccessService $access, private AuditLogger $audit, private SimpleAccountsService $simple, private FinanceService $fin) {}

    // ------------------------------------------------------------ helpers

    private function company(string $uuid): Company
    {
        $c = Company::query()->where('uuid', $uuid)->where('status', '!=', 'archived')->first();
        if (! $c) {
            throw new RuleViolation('invalid_company', 'Company not found.', 422);
        }

        return $c;
    }

    private function branch(Company $c, ?string $uuid): ?Branch
    {
        if (! $uuid) {
            return null;
        }
        $b = Branch::query()->where('uuid', $uuid)->where('company_id', $c->id)->where('status', '!=', 'archived')->first();
        if (! $b) {
            throw new RuleViolation('invalid_branch', 'Branch not found for this company.', 422);
        }

        return $b;
    }

    private function money(string $label, mixed $v, bool $allowZero = false): int
    {
        try {
            $m = Money::parse(is_string($v) ? $v : ($v === null ? null : (string) $v));
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', "$label is not a valid amount.", 422);
        }
        if ($m <= 0 && ! $allowZero) {
            throw new RuleViolation('invalid_amount', "$label must be more than zero.", 422);
        }

        return $m;
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function checkDate(string $d, bool $allowFuture = false): void
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
        if (! $allowFuture && $d > $this->today()) {
            throw new RuleViolation('future_date', 'The date cannot be in the future.', 422);
        }
    }

    private function nextNo(int $companyId, string $prefix): string
    {
        $year = (int) CarbonImmutable::now('Asia/Dhaka')->format('Y');
        DB::table('simple_sequences')->insertOrIgnore(['company_id' => $companyId, 'prefix' => $prefix, 'year' => $year, 'last_no' => 0]);
        $row = DB::table('simple_sequences')->where(['company_id' => $companyId, 'prefix' => $prefix, 'year' => $year])->lockForUpdate()->first();
        $n = $row->last_no + 1;
        DB::table('simple_sequences')->where('id', $row->id)->update(['last_no' => $n]);

        return sprintf('%s-%s-%06d', $prefix, substr((string) $year, 2), $n);
    }

    private function log(string $action, string $type, string $uuid, int $companyId, ?int $branchId, array $new = [], array $old = []): void
    {
        $this->audit->record($action, ['company_id' => $companyId, 'branch_id' => $branchId, 'subject_type' => $type, 'subject_id' => $uuid, 'new' => $new, 'old' => $old ?: null]);
    }

    // ------------------------------------------------------------ parties

    public function saveParty(User $actor, array $in, ?FinancialParty $p = null, bool $force = false): FinancialParty
    {
        $company = $p ? Company::query()->findOrFail($p->company_id) : $this->company($in['company']);
        $branch = $p ? ($p->branch_id ? Branch::query()->find($p->branch_id) : null) : $this->branch($company, $in['branch'] ?? null);
        if (! $this->access->can('finance.party.manage', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot manage customers for this company.', 403);
        }
        $type = $in['type'] ?? $p?->type ?? 'customer';
        if (! in_array($type, ['customer', 'supplier', 'both'], true)) {
            throw new RuleViolation('invalid_type', 'Type must be customer, supplier or both.', 422);
        }
        $name = trim((string) ($in['name'] ?? $p?->name ?? ''));
        if ($name === '') {
            throw new RuleViolation('name_required', 'Name is required.', 422);
        }
        $phone = trim((string) ($in['phone'] ?? ($p?->phone ?? ''))) ?: null;
        if (! $force) {
            $dup = FinancialParty::query()->where('company_id', $company->id)->where('status', 'active')->when($p, fn ($q) => $q->whereKeyNot($p->id))
                ->where(function ($w) use ($name, $phone) {
                    $w->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
                    if ($phone) {
                        $w->orWhere('phone', $phone);
                    }
                })->first();
            if ($dup) {
                throw new RuleViolation('duplicate_party', 'A customer or supplier with the same name or phone already exists ('.$dup->code.'). Send force=true to save anyway.', 409);
            }
        }
        $data = ['type' => $type, 'name' => $name, 'name_bn' => ($in['name_bn'] ?? $p?->name_bn) ?: null, 'phone' => $phone, 'email' => ($in['email'] ?? $p?->email) ?: null,
            'address' => ($in['address'] ?? $p?->address) ?: null, 'organization' => ($in['organization'] ?? $p?->organization) ?: null, 'tax_id' => ($in['tax_id'] ?? $p?->tax_id) ?: null, 'notes' => ($in['notes'] ?? $p?->notes) ?: null];

        return DB::transaction(function () use ($actor, $company, $branch, $data, $p) {
            if ($p) {
                $old = $p->only(array_keys($data));
                $p->update($data);
                $this->log('finance.party.updated', 'financial_party', $p->uuid, $p->company_id, $p->branch_id, $data, $old);

                return $p;
            }
            $code = $this->nextNo($company->id, 'PTY');
            $p = FinancialParty::query()->create($data + ['company_id' => $company->id, 'branch_id' => $branch?->id, 'code' => $code, 'status' => 'active', 'created_by' => $actor->id]);
            $this->log('finance.party.created', 'financial_party', $p->uuid, $p->company_id, $p->branch_id, ['code' => $code, 'type' => $data['type']]);

            return $p;
        });
    }

    public function setPartyStatus(User $actor, FinancialParty $p, string $status): FinancialParty
    {
        if (! $this->access->can('finance.party.manage', $p->company_id, $p->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot manage customers for this company.', 403);
        }
        $p->update(['status' => $status]);
        $this->log('finance.party.'.($status === 'archived' ? 'archived' : 'restored'), 'financial_party', $p->uuid, $p->company_id, $p->branch_id);

        return $p;
    }

    public function presentParty(FinancialParty $p, bool $withBalances = true): array
    {
        $co = Company::query()->find($p->company_id);
        $out = ['id' => $p->uuid, 'code' => $p->code, 'type' => $p->type, 'name' => $p->name, 'name_bn' => $p->name_bn, 'phone' => $p->phone, 'email' => $p->email, 'address' => $p->address,
            'organization' => $p->organization, 'tax_id' => $p->tax_id, 'notes' => $p->notes, 'status' => $p->status,
            'company' => ['id' => $co->uuid, 'name' => $co->name, 'name_bn' => $co->name_bn], 'branch' => $p->branch_id ? (fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])(Branch::query()->find($p->branch_id)) : null];
        if ($withBalances) {
            $inv = Invoice::query()->where(['party_id' => $p->id, 'status' => 'issued'])->with([])->get();
            $billed = 0;
            $paid = 0;
            foreach ($inv as $i) {
                $billed += $i->total_minor;
                $paid += $this->paidOn($i);
            }
            $out['balances'] = ['invoiced' => Money::format($billed), 'paid' => Money::format($paid), 'outstanding' => Money::format($billed - $paid), 'advance' => Money::format($this->advanceBalance($p)), 'invoice_count' => $inv->count()];
        }

        return $out;
    }

    public function advanceBalance(FinancialParty $p): int
    {
        return (int) Receipt::query()->where(['party_id' => $p->id, 'status' => 'active'])->selectRaw('COALESCE(SUM(advance_minor - advance_applied_minor),0) s')->value('s');
    }

    // ------------------------------------------------------------ invoices

    /** Validates and prices the lines with integer arithmetic only. */
    private function price(array $items, mixed $discount): array
    {
        if (count($items) < 1 || count($items) > 100) {
            throw new RuleViolation('items_required', 'An invoice needs between 1 and 100 line items.', 422);
        }
        $lines = [];
        $subtotal = 0;
        foreach (array_values($items) as $i => $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            if ($desc === '') {
                throw new RuleViolation('description_required', 'Every line needs a description.', 422);
            }
            $q = trim((string) ($it['quantity'] ?? '1'));
            if (! preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', $q, $m)) {
                throw new RuleViolation('invalid_quantity', 'Quantity must be a positive number with up to 2 decimals.', 422);
            }
            $qty100 = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
            if ($qty100 <= 0) {
                throw new RuleViolation('invalid_quantity', 'Quantity must be more than zero.', 422);
            }
            $unit = $this->money('Unit price', $it['unit_price'] ?? null, true);
            $gross = intdiv($qty100 * $unit + 50, 100); // half-up rounding, exact integers
            $disc = $this->money('Line discount', $it['discount'] ?? '0', true);
            if ($disc > $gross) {
                throw new RuleViolation('discount_too_large', 'A line discount cannot be more than the line amount.', 422);
            }
            $line = $gross - $disc;
            $subtotal += $line;
            $lines[] = ['description' => $desc, 'qty_x100' => $qty100, 'unit_minor' => $unit, 'discount_minor' => $disc, 'line_minor' => $line, 'position' => $i];
        }
        $disc = $this->money('Discount', $discount ?? '0', true);
        if ($disc > $subtotal) {
            throw new RuleViolation('discount_too_large', 'The discount cannot be more than the subtotal.', 422);
        }

        return [$lines, $subtotal, $disc, $subtotal - $disc];
    }

    private function usableParty(string $uuid, Company $c): FinancialParty
    {
        $p = FinancialParty::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $p || $p->status !== 'active' || ! in_array($p->type, ['customer', 'both'], true)) {
            throw new RuleViolation('invalid_party', 'Choose an active customer of this company.', 422);
        }

        return $p;
    }

    public function saveInvoice(User $actor, array $in, ?Invoice $inv = null): Invoice
    {
        if ($inv && $inv->status !== 'draft') {
            throw new RuleViolation('not_draft', 'Only a draft invoice can be edited. Issued invoices are corrected with a credit note (coming in the next step).', 409);
        }
        $company = $inv ? Company::query()->findOrFail($inv->company_id) : $this->company($in['company']);
        $branch = $inv ? ($inv->branch_id ? Branch::query()->find($inv->branch_id) : null) : $this->branch($company, $in['branch'] ?? null);
        if (! $this->access->can('finance.invoice.manage', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot create invoices for this company.', 403);
        }
        if (! $branch && ! $inv && ! $this->access->can('finance.invoice.manage', $company->id)) {
            throw new RuleViolation('branch_required', 'Choose one of your branches.', 422);
        }
        $party = $this->usableParty($in['party'] ?? '', $company);
        $this->checkDate($in['invoice_date'] ?? '');
        $due = ($in['due_date'] ?? null) ?: null;
        if ($due !== null) {
            $this->checkDate($due, true);
            if ($due < $in['invoice_date']) {
                throw new RuleViolation('due_before_invoice', 'The due date cannot be before the invoice date.', 422);
            }
        }
        $cat = null;
        if (! empty($in['category_id'])) {
            $cat = SimpleCategory::query()->where(['uuid' => $in['category_id'], 'company_id' => $company->id, 'kind' => 'income', 'status' => 'active'])->first();
            if (! $cat) {
                throw new RuleViolation('invalid_category', 'Choose a valid income category.', 422);
            }
        }
        [$lines, $subtotal, $disc, $total] = $this->price($in['items'] ?? [], $in['discount'] ?? '0');
        $key = ($in['idempotency_key'] ?? null) ?: null;
        if (! $inv && $key) {
            $ex = Invoice::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->first();
            if ($ex) {
                return $ex;
            }
        }

        return DB::transaction(function () use ($actor, $company, $branch, $party, $in, $due, $cat, $lines, $subtotal, $disc, $total, $key, $inv) {
            $data = ['party_id' => $party->id, 'invoice_date' => $in['invoice_date'], 'due_date' => $due, 'reference' => ($in['reference'] ?? null) ?: null, 'category_id' => $cat?->id, 'category_name' => $cat?->name,
                'notes' => ($in['notes'] ?? null) ?: null, 'terms' => ($in['terms'] ?? null) ?: null, 'subtotal_minor' => $subtotal, 'discount_minor' => $disc, 'tax_minor' => 0, 'total_minor' => $total, 'currency' => $company->functional_currency ?: 'BDT'];
            if ($inv) {
                $inv->update($data);
                InvoiceItem::query()->where('invoice_id', $inv->id)->delete();
                $this->log('finance.invoice.updated', 'invoice', $inv->uuid, $inv->company_id, $inv->branch_id, ['total' => Money::format($total)]);
            } else {
                $inv = Invoice::query()->create($data + ['company_id' => $company->id, 'branch_id' => $branch?->id, 'status' => 'draft', 'idempotency_key' => $key, 'created_by' => $actor->id]);
                $this->log('finance.invoice.created', 'invoice', $inv->uuid, $inv->company_id, $inv->branch_id, ['total' => Money::format($total)]);
            }
            foreach ($lines as $l) {
                InvoiceItem::query()->create($l + ['invoice_id' => $inv->id]);
            }

            return $inv;
        });
    }

    /** Issues a draft: assigns the number and creates the one earned-income entry that carries the receivable. */
    public function issue(User $actor, Invoice $inv): Invoice
    {
        if (! $this->access->can('finance.invoice.manage', $inv->company_id, $inv->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot issue invoices for this company.', 403);
        }

        return DB::transaction(function () use ($actor, $inv) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($inv->id);
            if ($locked->status !== 'draft') {
                throw new RuleViolation('not_draft', 'This invoice is already issued or cancelled.', 409);
            }
            if ($locked->total_minor <= 0) {
                throw new RuleViolation('zero_total', 'An invoice with a zero total cannot be issued.', 422);
            }
            $party = FinancialParty::query()->findOrFail($locked->party_id);
            $company = Company::query()->findOrFail($locked->company_id);
            $branch = $locked->branch_id ? Branch::query()->find($locked->branch_id) : null;
            $number = $this->nextNo($locked->company_id, 'INV');
            $entry = $this->fin->record($actor, [
                'company' => $company->uuid, 'branch' => $branch?->uuid, 'kind' => 'income', 'nature' => 'earned', 'entry_date' => $locked->invoice_date->toDateString(),
                'amount' => Money::format((int) $locked->total_minor), 'received' => '0', 'category' => $locked->category_name, 'party' => $party->name,
                'description' => 'Invoice '.$number, 'reference' => $number, 'idempotency_key' => 'invoice:'.$locked->uuid,
            ]);
            if ($locked->category_id) {
                SimpleEntry::query()->whereKey($entry->id)->update(['category_id' => $locked->category_id]);
            }
            $locked->update(['number' => $number, 'status' => 'issued', 'entry_id' => $entry->id, 'issued_by' => $actor->id, 'issued_at' => now()]);
            $this->log('finance.invoice.issued', 'invoice', $locked->uuid, $locked->company_id, $locked->branch_id, ['number' => $number, 'total' => Money::format((int) $locked->total_minor), 'entry' => $entry->txn_no]);

            return $locked;
        });
    }

    public function cancelDraft(User $actor, Invoice $inv, string $reason): Invoice
    {
        if (! $this->access->can('finance.invoice.manage', $inv->company_id, $inv->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot manage invoices for this company.', 403);
        }
        if ($inv->status !== 'draft') {
            throw new RuleViolation('not_draft', 'Only a draft can be cancelled here. Issued invoices need a credit note (next step).', 409);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new RuleViolation('reason_required', 'Give a reason of at least 5 characters.', 422);
        }
        $inv->update(['status' => 'cancelled', 'cancel_reason' => trim($reason)]);
        $this->log('finance.invoice.cancelled', 'invoice', $inv->uuid, $inv->company_id, $inv->branch_id, ['reason' => trim($reason)]);

        return $inv;
    }

    public function paidOn(Invoice $inv): int
    {
        return $inv->entry_id ? (int) SimplePayment::query()->where('simple_entry_id', $inv->entry_id)->sum('amount_minor') : 0;
    }

    public function presentInvoice(Invoice $inv, bool $detail = false): array
    {
        $party = FinancialParty::query()->find($inv->party_id);
        $co = Company::query()->find($inv->company_id);
        $br = $inv->branch_id ? Branch::query()->find($inv->branch_id) : null;
        $paid = $this->paidOn($inv);
        $entry = $inv->entry_id ? SimpleEntry::query()->find($inv->entry_id) : null;
        $voided = $entry && $entry->status !== 'active';
        $outstanding = $inv->status === 'issued' && ! $voided ? $inv->total_minor - $paid : 0;
        $payStatus = $inv->status !== 'issued' ? null : ($voided ? 'void' : ($paid <= 0 ? 'unpaid' : ($outstanding > 0 ? 'partial' : 'paid')));
        $overdue = $outstanding > 0 && $inv->due_date && $inv->due_date->toDateString() < $this->today();
        $out = ['id' => $inv->uuid, 'number' => $inv->number, 'status' => $inv->status, 'payment_status' => $payStatus, 'overdue' => $overdue, 'accounting' => $inv->status === 'issued' ? 'posted' : 'unposted',
            'invoice_date' => $inv->invoice_date->toDateString(), 'due_date' => $inv->due_date?->toDateString(), 'currency' => $inv->currency, 'reference' => $inv->reference, 'category' => $inv->category_name,
            'subtotal' => Money::format((int) $inv->subtotal_minor), 'discount' => Money::format((int) $inv->discount_minor), 'tax' => Money::format((int) $inv->tax_minor), 'total' => Money::format((int) $inv->total_minor),
            'paid' => Money::format($paid), 'outstanding' => Money::format($outstanding), 'entry_no' => $entry?->txn_no,
            'party' => $party ? ['id' => $party->uuid, 'code' => $party->code, 'name' => $party->name, 'name_bn' => $party->name_bn] : null,
            'company' => ['id' => $co->uuid, 'name' => $co->name, 'name_bn' => $co->name_bn], 'branch' => $br ? ['id' => $br->uuid, 'name' => $br->name, 'name_bn' => $br->name_bn] : null,
            'issued_at' => $inv->issued_at?->utc()->toIso8601String(), 'cancel_reason' => $inv->cancel_reason];
        if ($detail) {
            $out['notes'] = $inv->notes;
            $out['terms'] = $inv->terms;
            $out['items'] = InvoiceItem::query()->where('invoice_id', $inv->id)->orderBy('position')->get()->map(fn ($i) => ['description' => $i->description, 'quantity' => sprintf('%d.%02d', intdiv($i->qty_x100, 100), $i->qty_x100 % 100), 'unit_price' => Money::format((int) $i->unit_minor), 'discount' => Money::format((int) $i->discount_minor), 'line_total' => Money::format((int) $i->line_minor)])->all();
            $out['payments'] = ReceiptAllocation::query()->where('invoice_id', $inv->id)->orderBy('id')->get()->map(function ($a) {
                $r = Receipt::query()->find($a->receipt_id);

                return ['receipt' => $r?->number, 'receipt_id' => $r?->uuid, 'date' => $r?->received_on?->toDateString(), 'amount' => Money::format((int) $a->amount_minor), 'kind' => $a->kind, 'method' => $r?->payment_method];
            })->all();
        }

        return $out;
    }

    // ------------------------------------------------------------ receipts (customer payments)

    private function usableAccount(string $uuid, Company $c, ?Branch $b): SimpleAccount
    {
        $a = SimpleAccount::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $a || $a->status !== 'active' || ($a->branch_id !== null && $a->branch_id !== $b?->id) || $a->currency !== ($c->functional_currency ?: 'BDT')) {
            throw new RuleViolation('invalid_account', 'Choose a valid receiving account for this company and branch.', 422);
        }

        return $a;
    }

    /**
     * Records money received from a customer and allocates it to invoices. Anything not allocated becomes a customer
     * advance (only when keep_advance is true, so a typo cannot silently park money). Idempotent per key.
     */
    public function receive(User $actor, array $in, ?bool &$duplicate = null): Receipt
    {
        $duplicate = false;
        $company = $this->company($in['company']);
        $branch = $this->branch($company, $in['branch'] ?? null);
        if (! $this->access->can('finance.payment.record', $company->id, $branch?->id)) {
            throw new RuleViolation('forbidden', 'You cannot record payments for this company.', 403);
        }
        $key = ($in['idempotency_key'] ?? null) ?: null;
        if ($key && ($ex = Receipt::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->first())) {
            $duplicate = true;

            return $ex;
        }
        $party = $this->usableParty($in['party'] ?? '', $company);
        $this->checkDate($in['received_on'] ?? '');
        $amount = $this->money('Amount', $in['amount'] ?? null);
        $account = $this->usableAccount($in['account_id'] ?? '', $company, $branch);
        $method = $in['payment_method'] ?? null;
        if ($method !== null && ! in_array($method, FinanceService::METHODS, true)) {
            throw new RuleViolation('invalid_method', 'Unsupported payment method.', 422);
        }
        $allocs = [];
        $seen = [];
        foreach ((array) ($in['allocations'] ?? []) as $a) {
            $uuid = (string) ($a['invoice'] ?? '');
            if (isset($seen[$uuid])) {
                throw new RuleViolation('duplicate_allocation', 'The same invoice is listed twice.', 422);
            }
            $seen[$uuid] = true;
            $allocs[] = [$uuid, $this->money('Allocation', $a['amount'] ?? null)];
        }
        $allocated = array_sum(array_column($allocs, 1));
        if ($allocated > $amount) {
            throw new RuleViolation('over_allocated', 'You allocated more than the amount received.', 422);
        }
        $advance = $amount - $allocated;
        if ($advance > 0 && empty($in['keep_advance'])) {
            throw new RuleViolation('unallocated_remainder', 'Part of this payment is not allocated to an invoice. Allocate it, or confirm that it is a customer advance.', 422);
        }

        try {
            return DB::transaction(function () use ($actor, $company, $branch, $party, $in, $amount, $account, $method, $allocs, $advance, $key) {
                $r = Receipt::query()->create(['company_id' => $company->id, 'branch_id' => $branch?->id, 'party_id' => $party->id, 'number' => $this->nextNo($company->id, 'RCT'), 'received_on' => $in['received_on'],
                    'amount_minor' => $amount, 'account_id' => $account->id, 'payment_method' => $method, 'reference' => ($in['reference'] ?? null) ?: null, 'note' => ($in['note'] ?? null) ?: null,
                    'advance_minor' => $advance, 'advance_applied_minor' => 0, 'status' => 'active', 'idempotency_key' => $key, 'received_by' => $actor->id]);
                foreach ($allocs as [$uuid, $amt]) {
                    $this->allocate($actor, $r, $this->invoiceFor($uuid, $company, $party), $amt, 'payment', $account);
                }
                $this->log('finance.payment.received', 'receipt', $r->uuid, $r->company_id, $r->branch_id, ['number' => $r->number, 'amount' => Money::format($amount), 'advance' => Money::format($advance), 'allocations' => count($allocs)]);

                return $r;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $ex = $key ? Receipt::query()->where(['company_id' => $company->id, 'idempotency_key' => $key])->first() : null;
            if ($ex) {
                $duplicate = true;

                return $ex;
            }
            throw new RuleViolation('conflict', 'Please retry.', 409);
        }
    }

    private function invoiceFor(string $uuid, Company $c, FinancialParty $p): Invoice
    {
        $inv = Invoice::query()->where(['uuid' => $uuid, 'company_id' => $c->id])->first();
        if (! $inv || $inv->status !== 'issued' || $inv->party_id !== $p->id) {
            throw new RuleViolation('invalid_invoice', 'Each invoice must be an issued invoice of this customer and company.', 422);
        }

        return $inv;
    }

    /** One allocation = one normal simple payment on the invoice's income entry (which locks the entry and refuses overpayment). */
    private function allocate(User $actor, Receipt $r, Invoice $inv, int $amount, string $kind, ?SimpleAccount $account): void
    {
        $entry = SimpleEntry::query()->findOrFail($inv->entry_id);
        $this->simple->addPayment($actor, $entry, ['paid_on' => $r->received_on->toDateString(), 'amount' => Money::format($amount), 'account_id' => $account?->uuid, 'payment_method' => $r->payment_method, 'note' => $r->number]);
        $pay = SimplePayment::query()->where('simple_entry_id', $entry->id)->orderByDesc('id')->first();
        ReceiptAllocation::query()->create(['receipt_id' => $r->id, 'invoice_id' => $inv->id, 'amount_minor' => $amount, 'kind' => $kind, 'simple_payment_id' => $pay?->id, 'created_by' => $actor->id]);
    }

    /** Uses part of an earlier advance to pay an invoice. No new cash: the account was already credited when the advance arrived. */
    public function applyAdvance(User $actor, Receipt $receipt, string $invoiceUuid, mixed $amountIn): Receipt
    {
        if (! $this->access->can('finance.payment.record', $receipt->company_id, $receipt->branch_id)) {
            throw new RuleViolation('forbidden', 'You cannot record payments for this company.', 403);
        }
        $amount = $this->money('Amount', $amountIn);

        return DB::transaction(function () use ($actor, $receipt, $invoiceUuid, $amount) {
            $r = Receipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($amount > $r->advance_minor - $r->advance_applied_minor) {
                throw new RuleViolation('over_advance', 'More than the available advance.', 422);
            }
            $company = Company::query()->findOrFail($r->company_id);
            $inv = $this->invoiceFor($invoiceUuid, $company, FinancialParty::query()->findOrFail($r->party_id));
            $this->allocate($actor, $r, $inv, $amount, 'advance', null);
            $r->update(['advance_applied_minor' => $r->advance_applied_minor + $amount]);
            $this->log('finance.advance.applied', 'receipt', $r->uuid, $r->company_id, $r->branch_id, ['invoice' => $inv->number, 'amount' => Money::format($amount)]);

            return $r;
        });
    }

    public function presentReceipt(Receipt $r, bool $detail = false): array
    {
        $party = FinancialParty::query()->find($r->party_id);
        $co = Company::query()->find($r->company_id);
        $acc = SimpleAccount::query()->find($r->account_id);
        $out = ['id' => $r->uuid, 'number' => $r->number, 'received_on' => $r->received_on->toDateString(), 'amount' => Money::format((int) $r->amount_minor), 'payment_method' => $r->payment_method, 'reference' => $r->reference, 'note' => $r->note,
            'advance' => Money::format((int) $r->advance_minor), 'advance_available' => Money::format((int) ($r->advance_minor - $r->advance_applied_minor)), 'status' => $r->status,
            'party' => $party ? ['id' => $party->uuid, 'code' => $party->code, 'name' => $party->name, 'name_bn' => $party->name_bn] : null,
            'account' => $acc ? ['id' => $acc->uuid, 'name' => $acc->name, 'name_bn' => $acc->name_bn] : null,
            'company' => ['id' => $co->uuid, 'name' => $co->name, 'name_bn' => $co->name_bn], 'branch' => $r->branch_id ? (fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn])(Branch::query()->find($r->branch_id)) : null];
        if ($detail) {
            $out['allocations'] = ReceiptAllocation::query()->where('receipt_id', $r->id)->orderBy('id')->get()->map(function ($a) {
                $i = Invoice::query()->find($a->invoice_id);

                return ['invoice' => $i?->number, 'invoice_id' => $i?->uuid, 'amount' => Money::format((int) $a->amount_minor), 'kind' => $a->kind];
            })->all();
            $out['received_by'] = ($u = User::query()->find($r->received_by)) ? ['name' => $u->name] : null;
        }

        return $out;
    }

    // ------------------------------------------------------------ receivables & aging

    /** Issued, still-recorded invoices with money outstanding, with age buckets measured from the real due date. */
    public function receivables(array $f = []): array
    {
        $q = Invoice::query()->where('invoices.status', 'issued')->join('simple_entries', 'simple_entries.id', '=', 'invoices.entry_id')->where('simple_entries.status', 'active');
        $this->simple->visible($q, 'invoices');
        foreach (['company' => 'company_id', 'branch' => 'branch_id'] as $k => $col) {
            if (! empty($f[$k])) {
                $model = $k === 'company' ? Company::query() : Branch::query();
                $id = $model->where('uuid', $f[$k])->value('id');
                $q->where('invoices.'.$col, $id ?: 0);
            }
        }
        if (! empty($f['party'])) {
            $q->where('invoices.party_id', FinancialParty::query()->where('uuid', $f['party'])->value('id') ?: 0);
        }
        $asOf = $f['as_of'] ?? $this->today();
        $rows = $q->select('invoices.*')->get();
        $paid = SimplePayment::query()->whereIn('simple_entry_id', $rows->pluck('entry_id'))->groupBy('simple_entry_id')->selectRaw('simple_entry_id e, SUM(amount_minor) s')->pluck('s', 'e');
        $buckets = ['not_due' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
        $totalOut = 0;
        $overdue = 0;
        $byParty = [];
        $list = [];
        foreach ($rows as $inv) {
            $out = (int) $inv->total_minor - (int) ($paid[$inv->entry_id] ?? 0);
            if ($out <= 0) {
                continue;
            }
            $days = $inv->due_date ? (int) CarbonImmutable::parse($inv->due_date->toDateString())->diffInDays(CarbonImmutable::parse($asOf), false) : 0;
            $bucket = ! $inv->due_date || $days <= 0 ? 'not_due' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90_plus')));
            $buckets[$bucket] += $out;
            $totalOut += $out;
            if ($bucket !== 'not_due') {
                $overdue += $out;
            }
            $byParty[$inv->party_id] = ($byParty[$inv->party_id] ?? 0) + $out;
            $list[] = ['inv' => $inv, 'out' => $out, 'days' => max(0, $days), 'bucket' => $bucket];
        }
        usort($list, fn ($a, $b) => $b['days'] <=> $a['days']);
        $parties = FinancialParty::query()->whereIn('id', array_keys($byParty))->get()->keyBy('id');

        return [
            'as_of' => $asOf,
            'total_outstanding' => Money::format($totalOut), 'overdue' => Money::format($overdue), 'invoice_count' => count($list),
            'aging' => array_map(fn ($v) => Money::format($v), $buckets),
            'by_customer' => collect($byParty)->map(fn ($v, $id) => ['party' => ['id' => $parties[$id]->uuid, 'code' => $parties[$id]->code, 'name' => $parties[$id]->name, 'name_bn' => $parties[$id]->name_bn], 'outstanding' => Money::format($v)])->sortByDesc(fn ($x) => Money::parse($x['outstanding']))->values()->all(),
            'invoices' => array_map(fn ($x) => ['id' => $x['inv']->uuid, 'number' => $x['inv']->number, 'due_date' => $x['inv']->due_date?->toDateString(), 'days_overdue' => $x['days'], 'bucket' => $x['bucket'], 'outstanding' => Money::format($x['out']),
                'party' => ['name' => $parties[$x['inv']->party_id]->name, 'name_bn' => $parties[$x['inv']->party_id]->name_bn]], array_slice($list, 0, 200)),
            'note' => 'Receivable = issued invoice amount not yet paid. Aging counts days past the invoice due date as of the report date; invoices without a due date are shown as not yet due.',
        ];
    }

    /** Totals for the CEO overview (visible scope only). */
    public function overview(): array
    {
        $r = $this->receivables([]);
        $adv = Receipt::query()->where('status', 'active');
        $this->simple->visible($adv, 'receipts');

        return ['receivables' => ['total' => $r['total_outstanding'], 'overdue' => $r['overdue'], 'count' => $r['invoice_count']],
            'customer_advances' => Money::format((int) (clone $adv)->selectRaw('COALESCE(SUM(advance_minor - advance_applied_minor),0) s')->value('s'))];
    }

    /** Printable data. Drafts and cancelled invoices carry a status the page must show as "not proof of payment". */
    public function invoiceDocument(Invoice $inv): array
    {
        $d = $this->presentInvoice($inv, true);
        $co = Company::query()->find($inv->company_id);
        $br = $inv->branch_id ? Branch::query()->find($inv->branch_id) : null;
        $party = FinancialParty::query()->find($inv->party_id);
        $d['issuer'] = ['company' => $co->name, 'company_bn' => $co->name_bn, 'branch' => $br?->name, 'address' => $br?->address, 'phone' => $br?->phone];
        $d['customer'] = ['name' => $party->name, 'name_bn' => $party->name_bn, 'phone' => $party->phone, 'email' => $party->email, 'address' => $party->address, 'organization' => $party->organization];
        $d['issued_by'] = ($u = User::query()->find($inv->issued_by)) ? $u->name : null;

        return $d;
    }
}
