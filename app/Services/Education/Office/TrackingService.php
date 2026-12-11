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

    public function overview(string $companyUuid, ?string $date): array
    {
        $c = $this->edu->company($companyUuid, 'education.tracking.view');
        $d = $this->day($date);
        $days = collect(range(6, 0))->map(fn ($i) => CarbonImmutable::parse($d)->subDays($i)->toDateString())->all();
        $branches = Branch::query()->where('company_id', $c->id)->where('status', 'active')->orderBy('id')->get()
            ->filter(fn (Branch $b) => $this->access->can('education.tracking.view', $c->id, $b->id));

        return ['date' => $d, 'days' => $days, 'branches' => $branches->map(fn (Branch $b) => $this->branch($c, $b, $d, $days))->values()->all()];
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
}
