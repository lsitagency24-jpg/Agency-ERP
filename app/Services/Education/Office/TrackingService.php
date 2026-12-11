<?php

namespace App\Services\Education\Office;

use App\Exceptions\RuleViolation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EduCashClosing;
use App\Models\EduOfficeRecord;
use App\Models\EduStaff;
use App\Models\EduStaffAttendance;
use App\Models\User;
use App\Services\Education\EducationService;
use App\Support\Access\AccessService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LSIT-010I-4 manager tracking for the CEO / company manager: one row per branch showing whether the branch manager gave their own
 * attendance, marked the staff, collected the daily reports, closed the cash and followed up work and complaints. Read-only; every
 * figure comes from the records the branch already keeps (nothing is entered twice, nothing is guessed).
 */
class TrackingService
{
    public function __construct(private AccessService $access, private EducationService $edu) {}

    private function day(?string $d): string
    {
        $d = $d === null || $d === '' ? CarbonImmutable::now('Asia/Dhaka')->toDateString() : $d;
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuleViolation('invalid_date', 'Date must be YYYY-MM-DD.', 422);
        }
        if ($d > CarbonImmutable::now('Asia/Dhaka')->toDateString()) {
            throw new RuleViolation('future_date', 'You cannot use a day that has not come yet.', 422);
        }

        return $d;
    }

    public function overview(string $companyUuid, ?string $date, ?string $month = null): array
    {
        $c = $this->edu->company($companyUuid, 'education.tracking.view');
        $d = $this->day($date);
        $days = collect(range(6, 0))->map(fn ($i) => CarbonImmutable::parse($d)->subDays($i)->toDateString())->all();
        $branches = Branch::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('id')->get()
            ->filter(fn (Branch $b) => $this->access->can('education.tracking.view', $c->id, $b->id));

        $ym = null;
        if ($month !== null && $month !== '') {
            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                throw new RuleViolation('invalid_month', 'Month must be YYYY-MM.', 422);
            }
            if ($month > CarbonImmutable::now('Asia/Dhaka')->format('Y-m')) {
                throw new RuleViolation('future_date', 'You cannot use a month that has not come yet.', 422);
            }
            $ym = $month;
        }

        return ['date' => $d, 'days' => $days, 'month' => $ym, 'office_start' => (string) config('lsit.education_office.start', '10:30'),
            'branches' => $branches->map(fn (Branch $b) => $this->branch($c, $b, $d, $days) + ($ym ? ['month_summary' => $this->monthSummary($c, $b, $ym)] : []))->values()->all()];
    }

    private function branch(Company $c, Branch $b, string $d, array $days): array
    {
        $staff = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'status' => 'active'])->get();
        $mgr = $staff->where('is_manager', true);
        $team = $staff->where('is_manager', false);
        $users = User::withoutGlobalScopes()->whereIn('id', $mgr->pluck('user_id'))->get()->keyBy('id');
        $att = EduStaffAttendance::query()->whereIn('staff_id', $staff->pluck('id'))->whereIn('work_date', $days)->get();
        $reports = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'daily_report'])->whereIn('on_date', $days)->get();
        $closings = EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->whereIn('close_date', $days)->get()->keyBy(fn ($x) => $x->close_date->toDateString());

        $managers = $mgr->map(function (EduStaff $m) use ($att, $users, $d, $reports) {
            $u = $users[$m->user_id] ?? null;
            $a = $att->first(fn ($x) => $x->staff_id === $m->id && $x->work_date->toDateString() === $d);

            return ['name' => $u?->name_bn ?: $u?->name, 'status' => $a?->status, 'check_in' => $a?->check_in_at?->setTimezone('Asia/Dhaka')->format('H:i'), 'check_out' => $a?->check_out_at?->setTimezone('Asia/Dhaka')->format('H:i'),
                'report' => $reports->contains(fn ($r) => $r->staff_id === $m->id && $r->on_date->toDateString() === $d)];
        })->values()->all();

        $teamIds = $team->pluck('id');
        $present = fn (string $day) => $att->filter(fn ($x) => $teamIds->contains($x->staff_id) && $x->work_date->toDateString() === $day && in_array($x->status, ['present', 'late'], true))->count();
        $sent = fn (string $day) => $reports->filter(fn ($r) => $teamIds->contains($r->staff_id) && $r->on_date->toDateString() === $day)->count();
        $mgrPresent = fn (string $day) => $att->contains(fn ($x) => $mgr->pluck('id')->contains($x->staff_id) && $x->work_date->toDateString() === $day && in_array($x->status, ['present', 'late'], true));

        $open = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'assignment', 'status' => 'open'])->get();
        $complaints = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'complaint'])->whereIn('status', ['received', 'in_progress'])->get();
        $sessions = DB::table('edu_attendance_sessions')->where(['company_id' => $c->id, 'branch_id' => $b->id, 'session_date' => $d])->whereIn('status', ['submitted', 'reviewed'])->count();
        $cl = $closings[$d] ?? null;
        $last = EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->where('close_date', '<=', $d)->max('close_date');

        return [
            'branch' => ['id' => $b->uuid, 'name' => $b->name, 'name_bn' => $b->name_bn],
            'managers' => $managers,
            'staff' => ['total' => $team->count(), 'present' => $present($d), 'reports' => $sent($d)],
            'cash' => ['closed' => (bool) $cl, 'difference' => $cl ? Money::format((int) $cl->difference_minor) : null, 'last_closed' => $last ? CarbonImmutable::parse($last)->toDateString() : null],
            'work' => ['open' => $open->count(), 'overdue' => $open->filter(fn ($r) => $r->on_date !== null && $r->on_date->toDateString() < $d)->count(), 'complaints_open' => $complaints->count()],
            'student_attendance_sessions' => $sessions,
            'week' => collect($days)->map(fn ($day) => ['date' => $day, 'manager_present' => $mgrPresent($day), 'cash_closed' => isset($closings[$day]), 'staff_present' => $present($day), 'reports' => $sent($day)])->all(),
        ];
    }

    /** Days of the month up to today (or month end) that are not a weekly off day. */
    private function workingDays(string $ym): array
    {
        $first = CarbonImmutable::parse($ym.'-01', 'Asia/Dhaka');
        $end = min($first->endOfMonth()->toDateString(), CarbonImmutable::now('Asia/Dhaka')->toDateString());
        $off = (array) config('lsit.education_office.weekly_off', [5]);
        $out = [];
        for ($x = $first; $x->toDateString() <= $end; $x = $x->addDay()) {
            if (! in_array($x->dayOfWeek, $off, true)) {
                $out[] = $x->toDateString();
            }
        }

        return $out;
    }

    /** Month figures for the pie charts and the monthly report: manager and staff attendance, reports, cash, work and complaints. */
    private function monthSummary(Company $c, Branch $b, string $ym): array
    {
        $work = $this->workingDays($ym);
        $from = $ym.'-01';
        $to = CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        $staff = EduStaff::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->get();
        $users = User::withoutGlobalScopes()->whereIn('id', $staff->pluck('user_id'))->get()->keyBy('id');
        $att = EduStaffAttendance::query()->whereIn('staff_id', $staff->pluck('id'))->whereBetween('work_date', [$from, $to])->get();
        $count = function (bool $manager) use ($staff, $att, $work) {
            $c = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'not_marked' => 0];
            foreach ($staff->where('is_manager', $manager) as $s) {
                $mine = $att->where('staff_id', $s->id)->keyBy(fn ($x) => $x->work_date->toDateString());
                $start = $s->joined_on?->toDateString() ?? $s->created_at->setTimezone('Asia/Dhaka')->toDateString();
                foreach ($work as $day) {
                    if ($day < $start) {
                        continue;
                    }
                    $st = $mine[$day]->status ?? null;
                    $c[$st ?? 'not_marked']++;
                }
                // A day worked on a weekly off day is still counted as present/late.
                foreach ($mine as $day => $row) {
                    if (! in_array($day, $work, true) && in_array($row->status, ['present', 'late'], true)) {
                        $c[$row->status]++;
                    }
                }
            }

            return $c;
        };
        $mgrIds = $staff->where('is_manager', true)->pluck('id');
        $late = $att->filter(fn ($x) => $x->status === 'late')->sortByDesc('work_date')->take(30)->map(function ($x) use ($staff, $users, $mgrIds) {
            $u = $users[$staff->firstWhere('id', $x->staff_id)?->user_id ?? 0] ?? null;

            return ['name' => $u?->name_bn ?: $u?->name, 'is_manager' => $mgrIds->contains($x->staff_id), 'date' => $x->work_date->toDateString(), 'check_in' => $x->check_in_at?->setTimezone('Asia/Dhaka')->format('H:i')];
        })->values()->all();
        $team = $staff->where('is_manager', false)->where('status', 'active');
        $expectedReports = 0;
        foreach ($team as $s) {
            $start = $s->joined_on?->toDateString() ?? $s->created_at->setTimezone('Asia/Dhaka')->toDateString();
            $expectedReports += count(array_filter($work, fn ($d) => $d >= $start));
        }
        $reports = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'daily_report'])->whereBetween('on_date', [$from, $to])->whereIn('staff_id', $team->pluck('id'))->count();
        $closed = EduCashClosing::query()->where(['company_id' => $c->id, 'branch_id' => $b->id])->whereBetween('close_date', [$from, $to])->count();
        $assign = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'assignment'])->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])->get();
        $today = CarbonImmutable::now('Asia/Dhaka')->toDateString();
        $comp = EduOfficeRecord::query()->where(['company_id' => $c->id, 'branch_id' => $b->id, 'kind' => 'complaint'])->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])->get();

        return ['month' => $ym, 'working_days' => count($work), 'manager' => $count(true), 'staff' => $count(false), 'late_list' => $late,
            'reports' => ['received' => $reports, 'expected' => $expectedReports], 'cash' => ['closed_days' => $closed, 'working_days' => count($work)],
            'work' => ['given' => $assign->count(), 'done' => $assign->where('status', 'done')->count(), 'open' => $assign->where('status', 'open')->count(),
                'late_open' => $assign->filter(fn ($r) => $r->status === 'open' && $r->on_date !== null && $r->on_date->toDateString() < $today)->count()],
            'complaints' => ['received' => $comp->count(), 'solved' => $comp->where('status', 'resolved')->count()]];
    }
}
