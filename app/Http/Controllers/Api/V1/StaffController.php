<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Education\Staff\CashService;
use App\Services\Education\Staff\SalaryService;
use App\Services\Education\Staff\StaffAttendanceService;
use App\Services\Education\Staff\StaffService;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** LSIT-010I centre staff, their attendance, salary and the daily cash. Thin: every rule lives in the Staff services. */
class StaffController extends Controller
{
    public function __construct(private StaffService $staff, private StaffAttendanceService $att, private SalaryService $salary, private CashService $cash, private AccessService $access) {}

    private function ok($d, int $s = 200): JsonResponse
    {
        return response()->json(['data' => $d], $s);
    }

    private function place(Request $r, string $perm): array
    {
        $r->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26']]);

        return $this->staff->place((string) $r->query('company', $r->input('company')), (string) $r->query('branch', $r->input('branch')), $perm);
    }

    // ------------------------------------------------------------------ staff

    public function index(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.staff.manage');

        return $this->ok($this->staff->list($c, $b, $this->access->can('education.salary.manage', $c->id, $b->id)));
    }

    public function hire(Request $r): JsonResponse
    {
        $in = $r->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26'], 'name' => ['required', 'string', 'max:120'], 'name_bn' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'], 'username' => ['nullable', 'string', 'max:60'], 'title' => ['nullable', 'string', 'max:80'],
            'monthly_salary' => ['nullable', 'string', 'max:20'], 'joined_on' => ['nullable', 'date_format:Y-m-d']]);
        $res = $this->staff->hire($in);

        return response()->json(['data' => $this->staff->present($res['staff'], $res['user'], true), 'initial_password' => $res['password'], 'username' => $res['user']->username], 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['title' => ['nullable', 'string', 'max:80'], 'monthly_salary' => ['nullable', 'string', 'max:20'], 'username' => ['nullable', 'string', 'max:60']]);
        $s = $this->staff->update($id, array_intersect_key($in, $r->all()));

        return $this->ok(['id' => $s->uuid]);
    }

    public function resetPassword(string $id): JsonResponse
    {
        $res = $this->staff->resetPassword($id);

        return response()->json(['initial_password' => $res['password'], 'username' => $res['username']]);
    }

    public function status(string $id, string $to): JsonResponse
    {
        $s = $this->staff->setStatus($id, $to === 'stop' ? 'stopped' : 'active');

        return $this->ok(['id' => $s->uuid, 'status' => $s->status]);
    }

    // ------------------------------------------------------------- attendance

    public function mine(): JsonResponse
    {
        return $this->ok($this->att->mineToday());
    }

    public function checkIn(): JsonResponse
    {
        return $this->ok($this->att->checkIn());
    }

    public function checkOut(): JsonResponse
    {
        return $this->ok($this->att->checkOut());
    }

    public function day(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.staff_attendance.manage');
        $r->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return $this->ok($this->att->day($c, $b, (string) $r->query('date')));
    }

    public function month(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.staff_attendance.manage');
        $r->validate(['year' => ['required', 'integer'], 'month' => ['required', 'integer']]);

        return $this->ok($this->att->month($c, $b, (int) $r->query('year'), (int) $r->query('month')));
    }

    public function mark(Request $r): JsonResponse
    {
        $in = $r->validate(['staff' => ['required', 'string', 'size:26'], 'date' => ['required', 'date_format:Y-m-d'], 'status' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->ok($this->att->mark($in['staff'], $in['date'], $in['status'], $in['note'] ?? null));
    }

    // ----------------------------------------------------------------- salary

    public function salarySheet(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.salary.manage');
        $r->validate(['year' => ['required', 'integer'], 'month' => ['required', 'integer']]);

        return $this->ok($this->salary->sheet($c, $b, (int) $r->query('year'), (int) $r->query('month')));
    }

    public function salaryPay(Request $r): JsonResponse
    {
        $in = $r->validate(['staff' => ['required', 'string', 'size:26'], 'year' => ['required', 'integer'], 'month' => ['required', 'integer'], 'account' => ['required', 'string', 'size:26'],
            'amount' => ['nullable', 'string', 'max:20'], 'method' => ['nullable', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->ok($this->salary->pay($in['staff'], (int) $in['year'], (int) $in['month'], $in['account'], $in['amount'] ?? null, $in['method'] ?? null, $in['note'] ?? null), 201);
    }

    // ------------------------------------------------------------------- cash

    public function cashDay(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.cash.manage');
        $r->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return $this->ok($this->cash->day($c, $b, (string) $r->query('date')) + ['handouts' => $this->cash->handouts($c, $b)]);
    }

    public function cashClose(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.cash.manage');
        $in = $r->validate(['date' => ['required', 'date_format:Y-m-d'], 'counted' => ['required', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->ok($this->cash->close($c, $b, $in['date'], $in['counted'], $in['note'] ?? null));
    }

    public function handoutGive(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r, 'education.cash.manage');
        $in = $r->validate(['given_on' => ['required', 'date_format:Y-m-d'], 'given_to' => ['required', 'string', 'max:120'], 'amount' => ['required', 'string', 'max:20'], 'purpose' => ['nullable', 'string', 'max:255']]);

        return $this->ok($this->cash->give($c, $b, $in), 201);
    }

    public function handoutSettle(Request $r, string $id): JsonResponse
    {
        $in = $r->validate(['returned' => ['nullable', 'string', 'max:20'], 'close' => ['nullable', 'boolean']]);

        return $this->ok($this->cash->settle($id, $in['returned'] ?? null, (bool) ($in['close'] ?? false)));
    }
}
