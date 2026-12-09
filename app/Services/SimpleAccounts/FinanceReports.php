<?php

namespace App\Services\SimpleAccounts;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Models\SimplePayment;
use App\Models\User;
use App\Services\Overview\OverviewFilters;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Read-only figures derived from the recorded entries: balances, grouped reports, the manager dashboard, documents. */
class FinanceReports
{
    public function __construct(private SimpleAccountsService $simple) {}

    /** Balance per visible account = opening + money received - expenses paid. Only recorded (active) rows count. */
    public function accounts(): array
    {
        $q = SimpleAccount::query();
        $this->simple->visible($q, 'simple_accounts');
        $accounts = $q->orderBy('company_id')->orderBy('name')->get();
        if ($accounts->isEmpty()) {
            return [];
        }
        $in = SimplePayment::query()->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')->where('simple_entries.status', 'active')
            ->whereIn('simple_payments.account_id', $accounts->pluck('id'))->groupBy('simple_payments.account_id')->selectRaw('simple_payments.account_id a, SUM(simple_payments.amount_minor) s')->pluck('s', 'a');
        // Customer advances: money already in the account but not yet applied to an invoice (so not income yet).
        $adv = \App\Models\Receipt::query()->withoutGlobalScopes()->where('status', 'active')->whereIn('account_id', $accounts->pluck('id'))->groupBy('account_id')->selectRaw('account_id a, SUM(advance_minor) s')->pluck('s', 'a');
        $out = SimpleEntry::query()->where(['kind' => 'expense', 'status' => 'active'])->whereIn('account_id', $accounts->pluck('id'))->groupBy('account_id')->selectRaw('account_id a, SUM(amount_minor) s')->pluck('s', 'a');
        $cos = Company::query()->whereIn('id', $accounts->pluck('company_id'))->get()->keyBy('id');
        $brs = Branch::query()->whereIn('id', $accounts->pluck('branch_id')->filter())->get()->keyBy('id');

        return $accounts->map(fn (SimpleAccount $a) => [
            'id' => $a->uuid, 'name' => $a->name, 'name_bn' => $a->name_bn, 'type' => $a->type, 'status' => $a->status, 'currency' => $a->currency,
            'company' => ['id' => $cos[$a->company_id]->uuid, 'name' => $cos[$a->company_id]->name, 'name_bn' => $cos[$a->company_id]->name_bn],
            'branch' => $a->branch_id ? ['id' => $brs[$a->branch_id]->uuid, 'name' => $brs[$a->branch_id]->name, 'name_bn' => $brs[$a->branch_id]->name_bn] : null,
            'opening' => Money::format((int) $a->opening_minor),
            'balance' => Money::format((int) $a->opening_minor + (int) ($in[$a->id] ?? 0) + (int) ($adv[$a->id] ?? 0) - (int) ($out[$a->id] ?? 0)),
        ])->values()->all();
    }

    public function dashboard(): array
    {
        $today = $this->simple->summary(OverviewFilters::fromArray(['range' => 'today']));
        $month = $this->simple->summary(OverviewFilters::fromArray(['range' => 'this_month']));
        $pq = SimpleEntry::query()->where('status', 'pending_approval');
        $this->simple->visible($pq);
        $rq = SimpleEntry::query()->with(SimpleAccountsService::WITH);
        $this->simple->visible($rq);
        $recent = $rq->whereNotIn('status', ['cancelled'])->orderByDesc('id')->limit(8)->get();
        $dq = SimpleEntry::query()->where('status', 'draft');
        $this->simple->visible($dq);

        return [
            'today' => $today['amounts'], 'month' => $month['amounts'],
            // Revenue (earned income billed) and receipts (money in) are different things; both are shown.
            'pending_requests' => ['count' => (clone $pq)->count(), 'total' => Money::format((int) (clone $pq)->sum('amount_minor'))],
            'drafts' => (clone $dq)->count(),
            'balances' => $this->accounts(),
            'recent' => $recent->map(fn ($e) => $this->simple->present($e))->values()->all(),
            'by_category' => $month['by_category'],
        ];
    }

    /** Grouped report. Drafts and pending requests are reported separately and never mixed into recorded totals. */
    public function report(string $group, OverviewFilters $f): array
    {
        $dims = ['category', 'branch', 'manager', 'account', 'company'];
        if (! in_array($group, $dims, true)) {
            throw new RuleViolation('invalid_group', 'Unknown report grouping.', 422);
        }
        $from = $f->from ?? '0001-01-01';
        $col = ['category' => 'simple_entries.category_id', 'branch' => 'simple_entries.branch_id', 'manager' => 'simple_entries.created_by', 'account' => 'simple_entries.account_id', 'company' => 'simple_entries.company_id'][$group];
        $base = function () use ($f) {
            $q = SimpleEntry::query();
            $this->simple->visible($q);
            if ($f->company) {
                $q->where('simple_entries.company_id', $f->company->id);
            }
            if ($f->branch) {
                $q->where('simple_entries.branch_id', $f->branch->id);
            }

            return $q;
        };
        $rows = [];
        $add = function ($key, string $field, int $v, ?string $snap = null) use (&$rows) {
            $k = (string) ($key ?? '');
            $rows[$k] ??= ['key' => $key, 'snap' => $snap, 'earned_income' => 0, 'receipts' => 0, 'held_funds' => 0, 'expenses' => 0, 'pending_expenses' => 0, 'draft_income' => 0, 'draft_expenses' => 0];
            $rows[$k]['snap'] ??= $snap;
            $rows[$k][$field] += $v;
        };
        $sel = $col.' k, simple_entries.category snap, simple_entries.kind kd, simple_entries.nature nt, simple_entries.status st, SUM(simple_entries.amount_minor) s';
        foreach ($base()->whereBetween('entry_date', [$from, $f->to])->whereIn('status', ['active', 'pending_approval', 'draft'])
            ->groupBy($col, 'simple_entries.category', 'simple_entries.kind', 'simple_entries.nature', 'simple_entries.status')->selectRaw($sel)->get() as $r) {
            $snap = $group === 'category' ? $r->snap : null;
            $v = (int) $r->s;
            if ($r->st === 'active') {
                if ($r->kd === 'expense') {
                    $add($r->k, 'expenses', $v, $snap);
                } elseif ($r->nt === 'earned') {
                    $add($r->k, 'earned_income', $v, $snap);
                } else {
                    $add($r->k, 'held_funds', $v, $snap);
                }
            } elseif ($r->st === 'pending_approval' && $r->kd === 'expense') {
                $add($r->k, 'pending_expenses', $v, $snap);
            } elseif ($r->st === 'draft') {
                $add($r->k, $r->kd === 'expense' ? 'draft_expenses' : 'draft_income', $v, $snap);
            }
        }
        $pcol = $group === 'account' ? 'simple_payments.account_id' : $col;
        $pay = $base()->join('simple_payments', 'simple_payments.simple_entry_id', '=', 'simple_entries.id')->where('simple_entries.status', 'active')
            ->whereBetween('simple_payments.paid_on', [$from, $f->to])->groupBy($pcol, 'simple_entries.category')->selectRaw($pcol.' k, simple_entries.category snap, SUM(simple_payments.amount_minor) s');
        foreach ($pay->get() as $r) {
            $add($r->k, 'receipts', (int) $r->s, $group === 'category' ? $r->snap : null);
        }

        $labels = $this->labels($group, array_values(array_filter(array_column($rows, 'key'))));
        $out = [];
        $tot = ['earned_income' => 0, 'receipts' => 0, 'held_funds' => 0, 'expenses' => 0, 'pending_expenses' => 0, 'draft_income' => 0, 'draft_expenses' => 0];
        foreach ($rows as $r) {
            $label = $r['key'] ? ($labels[$r['key']] ?? ['name' => $r['snap'] ?? '—', 'name_bn' => null]) : ['name' => $r['snap'] ?: null, 'name_bn' => null];
            $line = ['key' => $label + ['id' => $labels[$r['key']]['id'] ?? null]];
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
                $line[$k] = Money::format($r[$k]);
            }
            $line['net_cash_movement'] = Money::format($r['receipts'] - $r['expenses']);
            $out[] = $line;
        }
        usort($out, fn ($a, $b) => strcmp((string) ($a['key']['name'] ?? ''), (string) ($b['key']['name'] ?? '')));
        $totals = array_map(fn ($v) => Money::format($v), $tot) + ['net_cash_movement' => Money::format($tot['receipts'] - $tot['expenses'])];

        return ['group' => $group, 'rows' => $out, 'totals' => $totals,
            'notes' => ['Draft and pending requests are shown separately and are not part of recorded totals.',
                'Net cash movement = money received minus expenses paid. It is not profit.',
                $group === 'category' ? 'Category profit is not calculated: shared expenses are not allocated to service categories.' : 'Receipts include customer advances and funds held for clients; earned income does not.']];
    }

    private function labels(string $group, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $map = fn ($rows, $cb) => $rows->mapWithKeys(fn ($r) => [$r->id => $cb($r)])->all();
        return match ($group) {
            'category' => $map(SimpleCategory::query()->whereIn('id', $ids)->get(), fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'name_bn' => $r->name_bn]),
            'branch' => $map(Branch::query()->whereIn('id', $ids)->get(), fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'name_bn' => $r->name_bn]),
            'company' => $map(Company::query()->whereIn('id', $ids)->get(), fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'name_bn' => $r->name_bn]),
            'account' => $map(SimpleAccount::query()->whereIn('id', $ids)->get(), fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'name_bn' => $r->name_bn]),
            default => $map(User::query()->whereIn('id', $ids)->get(), fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'name_bn' => null]),
        };
    }

    /** Printable document data. A document never claims more than the record's real state. */
    public function document(SimpleEntry $e): array
    {
        $e->loadMissing(SimpleAccountsService::WITH);
        $row = $this->simple->present($e);
        $recorded = $e->status === 'active';
        $type = $e->kind === 'income' ? ($e->nature === 'earned' ? 'money_receipt' : 'acknowledgement') : 'expense_voucher';
        $company = $e->company;
        $note = match ($e->status) {
            'active' => null,
            'draft' => 'draft',
            'pending_approval' => 'pending_approval',
            'rejected' => 'rejected',
            'void' => 'reversed',
            default => 'cancelled',
        };

        return ['type' => $type, 'is_proof_of_payment' => $recorded, 'status_note' => $note, 'number' => $e->txn_no,
            'company' => ['name' => $company->name, 'name_bn' => $company->name_bn, 'logo' => null],
            'entry' => $row, 'responsible' => $row['created_by'], 'generated_at' => now()->utc()->toIso8601String()];
    }
}
