<?php

namespace App\Services\Education\Office;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduOfficeRecord;
use App\Models\EduStaff;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Education\Staff\StaffService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * LSIT-010I-2 centre office desk: work assignments, complaints received, assets, the monthly budget PLAN and the daily staff report.
 * Managers (education.office.manage) run everything for the branches they manage; staff (education.office.self) only see the work given
 * to them and write their own daily report. Everything is scoped here by company and branch; another branch answers 404.
 * The budget is a plan: it never posts or changes a financial record.
 */
class OfficeService
{
    public const STATUS = [
        'assignment' => ['open', 'done', 'cancelled'],
        'complaint' => ['received', 'in_progress', 'resolved'],
        'asset' => ['in_use', 'stored', 'damaged', 'disposed'],
        'budget' => ['planned'],
        'daily_report' => ['submitted'],
    ];

    private const FIRST = ['assignment' => 'open', 'complaint' => 'received', 'asset' => 'in_use', 'budget' => 'planned', 'daily_report' => 'submitted'];

    public function __construct(private StaffService $staff, private AccessService $access, private AuditLogger $audit) {}

    private function kind(string $k): string
    {
        return isset(self::STATUS[$k]) && $k !== 'daily_report' ? $k : throw new RuleViolation('invalid_kind', 'Unknown record type.', 404);
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function date(?string $d, string $label): ?string
    {
        if ($d === null || $d === '') {
            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', "$label must be YYYY-MM-DD.", 422);
        }

        return $d;
    }

    private function money(?string $v): ?int
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        try {
            $m = Money::parse(trim($v));
        } catch (InvalidArgumentException) {
            throw new RuleViolation('invalid_amount', 'Amount is not valid.', 422);
        }
        if ($m <= 0) {
            throw new RuleViolation('invalid_amount', 'Amount must be more than zero.', 422);
        }

        return $m;
    }

    private function txt(?string $v, int $max): ?string
    {
        $v = $v === null ? null : trim($v);

        return $v === null || $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** An active staff member of exactly this branch (by public id). */
    private function staffIn(Company $c, Branch $b, ?string $uuid): ?EduStaff
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        return EduStaff::query()->where(['uuid' => $uuid, 'company_id' => $c->id, 'branch_id' => $b->id, 'status' => 'active', 'is_manager' => false])->first()
            ?: throw new RuleViolation('invalid_staff', 'Choose a staff member of this branch.', 422);
    }

    private function present(EduOfficeRecord $r, array $names): array
    {
        $n = $r->staff_id ? ($names[$r->staff_id] ?? null) : null;

        return ['id' => $r->uuid, 'kind' => $r->kind, 'title' => $r->title, 'details' => $r->details, 'staff' => $n, 'staff_id' => $n ? $n['id'] : null, 'date' => $r->on_date?->toDateString(), 'period' => $r->period,
            'amount' => $r->amount_minor !== null ? Money::format((int) $r->amount_minor) : null, 'quantity' => $r->quantity, 'extra' => $r->extra, 'status' => $r->status, 'note' => $r->note,
            'created_at' => $r->created_at?->setTimezone('Asia/Dhaka')->format('d/m/Y H:i')];
    }

    /** @return array<int, array{id:string,name:string}> */
    private function names($rows): array
    {
        $ids = collect($rows)->pluck('staff_id')->filter()->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        $st = EduStaff::query()->whereIn('id', $ids)->get();
        $us = User::withoutGlobalScopes()->whereIn('id', $st->pluck('user_id'))->get()->keyBy('id');

        return $st->mapWithKeys(fn ($s) => [$s->id => ['id' => $s->uuid, 'name' => $us[$s->user_id]?->name_bn ?: $us[$s->user_id]?->name]])->all();
    }

    private function mine(): EduStaff
    {
        return $this->staff->mine() ?: throw new RuleViolation('not_staff', 'This page is for centre staff accounts.', 403);
    }

    // ------------------------------------------------------------- manager lists

    public function list(string $kind, Company $c, Branch $b, ?string $filter): array
    {
        $kind = $this->kind($kind);
        $q = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => $kind]);
        if ($kind === 'budget') {
            $q->where('period', $filter && preg_match('/^\d{4}-\d{2}$/', $filter) ? $filter : mb_substr($this->today(), 0, 7))->orderBy('id');
        } else {
            $q->orderByRaw("status in ('done','cancelled','resolved','disposed') asc")->orderByDesc('id');
        }
        $rows = $q->limit(300)->get();
        $out = $rows->map(fn ($r) => $this->present($r, $this->names($rows)))->all();
        $extra = $kind === 'budget' ? ['total' => Money::format((int) $rows->sum('amount_minor'))] : [];

        return ['rows' => $out, 'staff' => $kind === 'assignment' ? $this->staff->list($c, $b, false) : []] + $extra;
    }

    public function reports(Company $c, Branch $b, ?string $date): array
    {
        $d = $this->date($date, 'Date') ?? $this->today();
        $rows = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'daily_report', 'on_date' => $d])->orderBy('id')->get();
        $names = $this->names($rows);
        $active = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'status' => 'active', 'is_manager' => false])->get();
        $by = $rows->pluck('staff_id')->all();
        $users = User::withoutGlobalScopes()->whereIn('id', $active->pluck('user_id'))->get()->keyBy('id');
        $missing = $active->filter(fn ($s) => ! in_array($s->id, $by, true))->map(fn ($s) => $users[$s->user_id]?->name_bn ?: $users[$s->user_id]?->name)->values()->all();

        return ['date' => $d, 'rows' => $rows->map(fn ($r) => $this->present($r, $names))->all(), 'not_submitted' => $missing];
    }

    // ------------------------------------------------------------- manager writes

    public function create(string $kind, Company $c, Branch $b, array $in): array
    {
        $kind = $this->kind($kind);
        $title = $this->txt($in['title'] ?? null, 190) ?? throw new RuleViolation('title_required', 'Write a title.', 422);
        $v = ['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => $kind, 'title' => $title, 'details' => $this->txt($in['details'] ?? null, 4000), 'status' => self::FIRST[$kind], 'created_by' => $this->staff->me()->id];
        if ($kind === 'assignment') {
            $s = $this->staffIn($c, $b, $in['staff'] ?? null) ?? throw new RuleViolation('invalid_staff', 'Choose the staff member who gets this work.', 422);
            $v += ['staff_id' => $s->id, 'on_date' => $this->date($in['date'] ?? null, 'Due date')];
        } elseif ($kind === 'complaint') {
            $v += ['on_date' => $this->date($in['date'] ?? null, 'Date') ?? $this->today(), 'extra' => $this->txt($in['extra'] ?? null, 120)];
        } elseif ($kind === 'asset') {
            $q = (int) ($in['quantity'] ?? 1);
            if ($q < 1 || $q > 100000) {
                throw new RuleViolation('invalid_quantity', 'Quantity must be 1 or more.', 422);
            }
            $v += ['quantity' => $q, 'extra' => $this->txt($in['extra'] ?? null, 120), 'on_date' => $this->date($in['date'] ?? null, 'Date')];
        } else { // budget plan line
            $p = (string) ($in['period'] ?? '');
            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
                throw new RuleViolation('invalid_period', 'Choose the month.', 422);
            }
            $v += ['period' => $p, 'amount_minor' => $this->money($in['amount'] ?? null) ?? throw new RuleViolation('invalid_amount', 'Write the planned amount.', 422)];
        }
        $r = EduOfficeRecord::query()->create($v);
        $this->audit->record("education.office.$kind.created", ['company_id' => $c->id, 'branch_id' => $b->id, 'subject_type' => 'edu_office_record', 'subject_id' => $r->uuid]);

        return $this->present($r, $this->names([$r]));
    }

    /** A record the manager may manage (another branch answers 404). */
    private function owned(string $uuid): EduOfficeRecord
    {
        $r = EduOfficeRecord::query()->where('uuid', $uuid)->where('kind', '!=', 'daily_report')->first();
        if (! $r || ! $this->access->can('education.office.manage', $r->company_id, $r->branch_id)) {
            throw new RuleViolation('not_found', 'Record not found.', 404);
        }

        return $r;
    }

    public function update(string $uuid, array $in): array
    {
        $r = $this->owned($uuid);
        $c = Company::withoutGlobalScopes()->find($r->company_id);
        $b = Branch::withoutGlobalScopes()->find($r->branch_id);
        $old = $r->status;
        $f = [];
        if (array_key_exists('status', $in) && $in['status'] !== null) {
            if (! in_array($in['status'], self::STATUS[$r->kind], true)) {
                throw new RuleViolation('invalid_status', 'This status is not valid here.', 422);
            }
            $f['status'] = $in['status'];
        }
        if (array_key_exists('note', $in)) {
            $f['note'] = $this->txt($in['note'], 2000);
        }
        if (($f['status'] ?? null) === 'resolved' && ($f['note'] ?? $r->note) === null) {
            throw new RuleViolation('note_required', 'Write how the complaint was solved.', 422);
        }
        foreach (['title' => 190, 'details' => 4000, 'extra' => 120] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $f[$k] = $k === 'title' ? ($this->txt($in[$k], $max) ?? throw new RuleViolation('title_required', 'Write a title.', 422)) : $this->txt($in[$k], $max);
            }
        }
        if ($r->kind === 'assignment') {
            if (array_key_exists('staff', $in)) {
                $f['staff_id'] = $this->staffIn($c, $b, $in['staff'])?->id ?? throw new RuleViolation('invalid_staff', 'Choose a staff member.', 422);
            }
            if (array_key_exists('date', $in)) {
                $f['on_date'] = $this->date($in['date'], 'Due date');
            }
        }
        if ($r->kind === 'asset' && array_key_exists('quantity', $in)) {
            $q = (int) $in['quantity'];
            if ($q < 1 || $q > 100000) {
                throw new RuleViolation('invalid_quantity', 'Quantity must be 1 or more.', 422);
            }
            $f['quantity'] = $q;
        }
        if ($r->kind === 'budget' && array_key_exists('amount', $in)) {
            $f['amount_minor'] = $this->money($in['amount']) ?? throw new RuleViolation('invalid_amount', 'Write the planned amount.', 422);
        }
        $r->forceFill($f)->save();
        $this->audit->record("education.office.{$r->kind}.changed", ['company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'subject_type' => 'edu_office_record', 'subject_id' => $r->uuid, 'old' => ['status' => $old], 'new' => ['status' => $r->status]]);

        return $this->present($r->refresh(), $this->names([$r]));
    }

    /** Only a budget plan line can be removed; everything else is closed by status so the history stays. */
    public function remove(string $uuid): void
    {
        $r = $this->owned($uuid);
        if ($r->kind !== 'budget') {
            throw new RuleViolation('not_deletable', 'This record is closed with a status, not deleted.', 422);
        }
        $this->audit->record('education.office.budget.removed', ['company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'subject_type' => 'edu_office_record', 'subject_id' => $r->uuid]);
        $r->delete();
    }

    // ------------------------------------------------------------- staff side

    public function myWork(): array
    {
        $s = $this->mine();
        $rows = EduOfficeRecord::query()->where(['kind' => 'assignment', 'staff_id' => $s->id])->orderByRaw("status = 'open' desc")->orderByDesc('id')->limit(100)->get();
        $names = $this->names($rows);
        $rep = EduOfficeRecord::query()->where(['kind' => 'daily_report', 'staff_id' => $s->id, 'on_date' => $this->today()])->first();
        $recent = EduOfficeRecord::query()->where(['kind' => 'daily_report', 'staff_id' => $s->id])->orderByDesc('on_date')->limit(10)->get();

        return ['assignments' => $rows->map(fn ($r) => $this->present($r, $names))->all(), 'report' => $rep ? $this->present($rep, []) : null, 'recent' => $recent->map(fn ($r) => $this->present($r, []))->all(), 'today' => $this->today()];
    }

    public function markMine(string $uuid): array
    {
        $s = $this->mine();
        $r = EduOfficeRecord::query()->where(['uuid' => $uuid, 'kind' => 'assignment', 'staff_id' => $s->id])->first() ?: throw new RuleViolation('not_found', 'Work not found.', 404);
        if ($r->status === 'cancelled') {
            throw new RuleViolation('cancelled', 'This work was cancelled by the manager.', 422);
        }
        $r->forceFill(['status' => 'done'])->save();
        $this->audit->record('education.office.assignment.done', ['company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'subject_type' => 'edu_office_record', 'subject_id' => $r->uuid]);

        return $this->present($r->refresh(), []);
    }

    /** One report per staff member per day; today's report can be rewritten by its author. */
    public function writeReport(string $details): array
    {
        $s = $this->mine();
        $details = $this->txt($details, 4000) ?? throw new RuleViolation('details_required', 'Write what you did today.', 422);
        $r = EduOfficeRecord::query()->where(['kind' => 'daily_report', 'staff_id' => $s->id, 'on_date' => $this->today()])->first();
        if ($r) {
            $r->forceFill(['details' => $details])->save();
        } else {
            $r = EduOfficeRecord::query()->create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'kind' => 'daily_report', 'title' => 'Daily report', 'details' => $details,
                'staff_id' => $s->id, 'on_date' => $this->today(), 'status' => 'submitted', 'created_by' => $this->staff->me()->id]);
        }
        $this->audit->record('education.office.daily_report.saved', ['company_id' => $r->company_id, 'branch_id' => $r->branch_id, 'subject_type' => 'edu_office_record', 'subject_id' => $r->uuid]);

        return $this->present($r->refresh(), []);
    }
}
