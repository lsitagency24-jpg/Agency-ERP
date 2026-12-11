<?php

namespace App\Services\Education\Staff;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduCashClosing;
use App\Models\EduCashHandout;
use App\Models\Receipt;
use App\Models\SimpleAccount;
use App\Services\AuditLogger;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * LSIT-010I daily cash. The expected cash comes ONLY from the accounts (cash accounts' opening balance + money received - expenses paid);
 * the manager counts the real cash and the system shows the difference. Closing never posts or changes any financial record.
 * The "cash given to people" list is a memo for follow-up: it is not an accounting entry (an expense must be recorded on the normal expense page).
 */
class CashService
{
    public const TYPES = ['cash', 'office_cash', 'petty_cash'];

    public function __construct(private StaffService $staff, private AuditLogger $audit) {}

    private function money(?string $v, string $label, bool $zero = false): int
    {
        try {
            $m = Money::parse($v === null ? '' : trim($v));
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', "$label is not a valid amount.", 422);
        }
        if ($m < 0 || ($m === 0 && ! $zero)) {
            throw new RuleViolation('invalid_amount', "$label must be more than zero.", 422);
        }

        return $m;
    }

    private function checkDate(string $d): void
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
        if ($d > CarbonImmutable::now('Asia/Dhaka')->toDateString()) {
            throw new RuleViolation('future_date', 'You cannot use a day that has not come yet.', 422);
        }
    }

    /** @return array{opening:int,in:int,out:int,expected:int,accounts:int,shared:bool} */
    public function figures(Company $c, Branch $b, string $date): array
    {
        $acc = SimpleAccount::withoutGlobalScopes()->where('company_id', $c->id)->whereIn('type', self::TYPES)->where('status', 'active')
            ->where(fn ($q) => $q->where('branch_id', $b->id)->orWhereNull('branch_id'))->get();
        if ($acc->isEmpty()) {
            return ['opening' => 0, 'in' => 0, 'out' => 0, 'expected' => 0, 'accounts' => 0, 'shared' => false];
        }
        $ids = $acc->pluck('id');
        $prev = CarbonImmutable::parse($date)->subDay()->toDateString();
        $recv = fn (string $op, string $d) => (int) DB::table('simple_payments')->join('simple_entries', 'simple_entries.id', '=', 'simple_payments.simple_entry_id')->where('simple_entries.status', 'active')
            ->whereIn('simple_payments.account_id', $ids)->where('simple_payments.paid_on', $op, $d)->sum('simple_payments.amount_minor')
            + (int) Receipt::withoutGlobalScopes()->where('status', 'active')->whereIn('account_id', $ids)->where('received_on', $op, $d)->sum('advance_minor');
        $paid = fn (string $op, string $d) => (int) DB::table('simple_entries')->where('kind', 'expense')->where('status', 'active')->whereIn('account_id', $ids)->where('entry_date', $op, $d)->sum('amount_minor');
        $opening = (int) $acc->sum('opening_minor') + $recv('<=', $prev) - $paid('<=', $prev);
        $in = $recv('=', $date);
        $out = $paid('=', $date);

        return ['opening' => $opening, 'in' => $in, 'out' => $out, 'expected' => $opening + $in - $out, 'accounts' => $acc->count(), 'shared' => $acc->whereNull('branch_id')->isNotEmpty()];
    }

    private function closing(?EduCashClosing $x): ?array
    {
        return $x ? ['id' => $x->uuid, 'counted' => Money::format((int) $x->counted_minor), 'expected' => Money::format((int) $x->expected_minor), 'difference' => Money::format((int) $x->difference_minor),
            'note' => $x->note, 'closed_at' => $x->updated_at?->setTimezone('Asia/Dhaka')->format('d/m/Y H:i')] : null;
    }

    public function day(Company $c, Branch $b, string $date): array
    {
        $this->checkDate($date);
        $f = $this->figures($c, $b, $date);
        $cl = EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'close_date' => $date])->first();
        $open = EduCashHandout::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'status' => 'open'])->get();

        return ['date' => $date, 'accounts' => $f['accounts'], 'shared_accounts' => $f['shared'], 'opening' => Money::format($f['opening']), 'cash_in' => Money::format($f['in']), 'cash_out' => Money::format($f['out']),
            'expected' => Money::format($f['expected']), 'closing' => $this->closing($cl), 'with_people' => Money::format((int) $open->sum(fn ($h) => $h->amount_minor - $h->returned_minor)),
            'recent' => EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->orderByDesc('close_date')->limit(10)->get()
                ->map(fn ($x) => ['date' => $x->close_date->toDateString(), 'expected' => Money::format((int) $x->expected_minor), 'counted' => Money::format((int) $x->counted_minor), 'difference' => Money::format((int) $x->difference_minor)])->all()];
    }

    public function close(Company $c, Branch $b, string $date, string $counted, ?string $note): array
    {
        $this->checkDate($date);
        $count = $this->money($counted, 'Counted cash', true);
        $f = $this->figures($c, $b, $date);
        if ($f['accounts'] === 0) {
            throw new RuleViolation('no_cash_account', 'This branch has no cash account yet. Add one under Accounts first.', 422);
        }
        $user = $this->staff->me();
        $diff = $count - $f['expected'];
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;
        if ($diff !== 0 && $note === null) {
            throw new RuleViolation('note_required', 'The counted cash differs from the expected cash. Write a short reason.', 422);
        }
        $x = DB::transaction(function () use ($c, $b, $date, $count, $f, $diff, $note, $user) {
            $old = EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'close_date' => $date])->lockForUpdate()->first();
            $vals = ['opening_minor' => $f['opening'], 'cash_in_minor' => $f['in'], 'cash_out_minor' => $f['out'], 'expected_minor' => $f['expected'], 'counted_minor' => $count, 'difference_minor' => $diff, 'note' => $note, 'closed_by' => $user->id];
            $oldDiff = $old ? Money::format((int) $old->difference_minor) : null;
            if ($old) {
                $old->forceFill($vals)->save();
                $x = $old;
            } else {
                $x = EduCashClosing::query()->create(['company_id' => $c->id, 'branch_id' => $b->id, 'close_date' => $date] + $vals);
            }
            $this->audit->record($old ? 'education.cash.closing_changed' : 'education.cash.closed', ['company_id' => $c->id, 'branch_id' => $b->id, 'subject_type' => 'edu_cash_closing', 'subject_id' => $x->uuid,
                'old' => $oldDiff !== null ? ['difference' => $oldDiff] : null, 'new' => ['date' => $date, 'difference' => Money::format($diff)]]);

            return $x;
        });

        return $this->closing($x->refresh());
    }

    // ----------------------------------------------------------------- cash given to people

    private function handout(EduCashHandout $h): array
    {
        return ['id' => $h->uuid, 'given_on' => $h->given_on->toDateString(), 'given_to' => $h->given_to, 'amount' => Money::format((int) $h->amount_minor), 'purpose' => $h->purpose,
            'returned' => Money::format((int) $h->returned_minor), 'remaining' => Money::format((int) $h->amount_minor - (int) $h->returned_minor), 'status' => $h->status];
    }

    public function handouts(Company $c, Branch $b): array
    {
        return EduCashHandout::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->orderByRaw("status = 'open' desc")->orderByDesc('given_on')->orderByDesc('id')->limit(100)->get()->map(fn ($h) => $this->handout($h))->all();
    }

    public function give(Company $c, Branch $b, array $in): array
    {
        $this->checkDate($in['given_on']);
        $to = trim((string) $in['given_to']);
        if ($to === '') {
            throw new RuleViolation('name_required', 'Write who received the cash.', 422);
        }
        $h = EduCashHandout::query()->create(['company_id' => $c->id, 'branch_id' => $b->id, 'given_on' => $in['given_on'], 'given_to' => mb_substr($to, 0, 120), 'amount_minor' => $this->money($in['amount'] ?? null, 'Amount'),
            'purpose' => ($in['purpose'] ?? null) ? mb_substr(trim($in['purpose']), 0, 255) : null, 'created_by' => $this->staff->me()->id]);
        $this->audit->record('education.cash.handout_given', ['company_id' => $c->id, 'branch_id' => $b->id, 'subject_type' => 'edu_cash_handout', 'subject_id' => $h->uuid, 'new' => ['amount' => Money::format((int) $h->amount_minor)]]);

        return $this->handout($h);
    }

    /** Record money that came back (or close it as settled). */
    public function settle(string $uuid, ?string $returned, bool $closeAll): array
    {
        $h = EduCashHandout::query()->where('uuid', $uuid)->first();
        if (! $h || ! app(\App\Support\Access\AccessService::class)->can('education.cash.manage', $h->company_id, $h->branch_id)) {
            throw new RuleViolation('not_found', 'Record not found.', 404);
        }

        return DB::transaction(function () use ($h, $returned, $closeAll) {
            $h = EduCashHandout::query()->lockForUpdate()->find($h->id);
            $add = $returned !== null && trim($returned) !== '' ? $this->money($returned, 'Returned amount') : 0;
            $new = (int) $h->returned_minor + $add;
            if ($new > (int) $h->amount_minor) {
                throw new RuleViolation('over_returned', 'Returned amount cannot be more than the cash given.', 422);
            }
            $h->forceFill(['returned_minor' => $new, 'status' => ($closeAll || $new === (int) $h->amount_minor) ? 'settled' : 'open'])->save();
            $this->audit->record('education.cash.handout_settled', ['company_id' => $h->company_id, 'branch_id' => $h->branch_id, 'subject_type' => 'edu_cash_handout', 'subject_id' => $h->uuid, 'new' => ['status' => $h->status]]);

            return $this->handout($h->refresh());
        });
    }
}
