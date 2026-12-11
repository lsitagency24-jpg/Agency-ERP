<?php

namespace App\Services\Education\Staff;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduStaff;
use App\Models\EduStaffAttendance;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LSIT-010I staff attendance. Staff press "I have arrived" / "I am leaving" from their own account (no hidden tracking: only these two
 * button presses are stored). The manager sees every staff member of the branch and can correct a day with a note.
 * Unmarked days are never turned into "absent" automatically: a missing mark stays missing until the manager decides.
 */
class StaffAttendanceService
{
    public const STATUSES = ['present', 'late', 'absent', 'leave'];

    public function __construct(private StaffService $staff, private AuditLogger $audit) {}

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Dhaka');
    }

    private function row(EduStaff $s, string $date): ?EduStaffAttendance
    {
        return EduStaffAttendance::query()->where(['staff_id' => $s->id, 'work_date' => $date])->first();
    }

    private function present(?EduStaffAttendance $a): ?array
    {
        return $a ? ['date' => $a->work_date->toDateString(), 'status' => $a->status, 'source' => $a->source, 'note' => $a->note,
            'check_in' => $a->check_in_at?->setTimezone('Asia/Dhaka')->format('H:i'), 'check_out' => $a->check_out_at?->setTimezone('Asia/Dhaka')->format('H:i')] : null;
    }

    // ---------------------------------------------------------------- self

    public function mineToday(): array
    {
        $s = $this->staff->mine();
        $date = $this->today()->toDateString();

        return ['is_staff' => (bool) $s, 'office_start' => (string) config('lsit.education_office.start', '10:30'), 'date' => $date, 'today' => $s ? $this->present($this->row($s, $date)) : null,
            'recent' => $s ? EduStaffAttendance::query()->where('staff_id', $s->id)->orderByDesc('work_date')->limit(14)->get()->map(fn ($a) => $this->present($a))->all() : []];
    }

    public function checkIn(): array
    {
        $s = $this->staff->mine() ?: throw new RuleViolation('not_staff', 'Your account is not a centre staff account.', 403);
        $date = $this->today()->toDateString();
        DB::transaction(function () use ($s, $date) {
            if ($this->row($s, $date)) {
                return; // pressing twice changes nothing
            }
            // Arriving after the office start time is recorded as late (the same rule for staff and managers, shown to them on their own page).
            $late = $this->today()->format('H:i') > (string) config('lsit.education_office.start', '10:30');
            EduStaffAttendance::query()->create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'staff_id' => $s->id, 'work_date' => $date,
                'check_in_at' => now(), 'status' => $late ? 'late' : 'present', 'source' => 'self', 'updated_by' => $s->user_id]);
        });

        return $this->mineToday();
    }

    public function checkOut(): array
    {
        $s = $this->staff->mine() ?: throw new RuleViolation('not_staff', 'Your account is not a centre staff account.', 403);
        $a = $this->row($s, $this->today()->toDateString());
        if (! $a || ! $a->check_in_at) {
            throw new RuleViolation('not_arrived', 'Press "I have arrived" first.', 409);
        }
        if (! $a->check_out_at) {
            $a->forceFill(['check_out_at' => now(), 'updated_by' => $s->user_id])->save();
        }

        return $this->mineToday();
    }

    // ------------------------------------------------------------- manager

    public function day(Company $c, Branch $b, string $date): array
    {
        $this->checkDate($date);
        $rows = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'is_manager' => false])->orderByDesc('status')->orderBy('id')->get();
        $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');
        $att = EduStaffAttendance::query()->whereIn('staff_id', $rows->pluck('id'))->where('work_date', $date)->get()->keyBy('staff_id');
        $list = $rows->map(fn (EduStaff $s) => ['id' => $s->uuid, 'name' => $users[$s->user_id]->name ?? '', 'name_bn' => $users[$s->user_id]->name_bn ?? null, 'title' => $s->title, 'staff_status' => $s->status,
            'mark' => $this->present($att[$s->id] ?? null)])->all();
        $marks = collect($list)->pluck('mark')->filter();

        return ['date' => $date, 'staff' => $list, 'summary' => ['total' => count($list), 'present' => $marks->where('status', 'present')->count(), 'late' => $marks->where('status', 'late')->count(),
            'absent' => $marks->where('status', 'absent')->count(), 'leave' => $marks->where('status', 'leave')->count(), 'not_marked' => count($list) - $marks->count()]];
    }

    public function month(Company $c, Branch $b, int $year, int $month): array
    {
        if ($month < 1 || $month > 12 || $year < 2020 || $year > 2100) {
            throw new RuleViolation('invalid_period', 'Choose a valid month.', 422);
        }
        $from = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Dhaka');
        $to = $from->endOfMonth();
        $rows = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'is_manager' => false])->orderByDesc('status')->orderBy('id')->get();
        $users = User::withoutGlobalScopes()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');
        $att = EduStaffAttendance::query()->whereIn('staff_id', $rows->pluck('id'))->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->get()->groupBy('staff_id');
        $out = $rows->map(function (EduStaff $s) use ($att, $users) {
            $a = $att[$s->id] ?? collect();

            return ['id' => $s->uuid, 'name' => $users[$s->user_id]->name ?? '', 'name_bn' => $users[$s->user_id]->name_bn ?? null, 'present' => $a->where('status', 'present')->count(), 'late' => $a->where('status', 'late')->count(),
                'absent' => $a->where('status', 'absent')->count(), 'leave' => $a->where('status', 'leave')->count(),
                'days' => $a->mapWithKeys(fn ($x) => [(int) $x->work_date->format('j') => $x->status])->all()];
        })->all();

        return ['year' => $year, 'month' => $month, 'days_in_month' => (int) $to->format('j'), 'staff' => $out];
    }

    private function checkDate(string $d): void
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
    }

    /** Manager marks or corrects one day. Changing an existing mark needs a short note; nothing is ever deleted. */
    public function mark(string $staffUuid, string $date, string $status, ?string $note): array
    {
        $s = $this->staff->find($staffUuid, 'education.staff_attendance.manage');
        $this->checkDate($date);
        if ($date > $this->today()->toDateString()) {
            throw new RuleViolation('future_date', 'You cannot mark a day that has not come yet.', 422);
        }
        if (! in_array($status, self::STATUSES, true)) {
            throw new RuleViolation('invalid_status', 'Choose present, late, absent or leave.', 422);
        }
        $note = $note !== null ? trim($note) : null;
        $a = $this->row($s, $date);
        if ($a && $a->status !== $status && mb_strlen((string) $note) < 3) {
            throw new RuleViolation('note_required', 'Write a short note for the change.', 422);
        }
        $old = $a?->status;
        DB::transaction(function () use ($s, $date, $status, $note, $a, $old) {
            $user = $this->staff->me();
            if ($a) {
                $a->forceFill(['status' => $status, 'note' => $note ?: $a->note, 'source' => 'manager', 'updated_by' => $user->id])->save();
            } else {
                EduStaffAttendance::query()->create(['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'staff_id' => $s->id, 'work_date' => $date, 'status' => $status,
                    'source' => 'manager', 'note' => $note ?: null, 'updated_by' => $user->id]);
            }
            $this->audit->record('education.staff_attendance.marked', ['company_id' => $s->company_id, 'branch_id' => $s->branch_id, 'subject_type' => 'edu_staff', 'subject_id' => $s->uuid,
                'old' => $old ? ['status' => $old] : null, 'new' => ['date' => $date, 'status' => $status]]);
        });

        return $this->present($this->row($s, $date));
    }
}
