<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\Education\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** LSIT-010E: student attendance inside the education workspace. All rules live in AttendanceService. */
class AttendanceController extends Controller
{
    public function __construct(private AttendanceService $att) {}

    private function company(Request $r, string $perm = 'education.attendance.view')
    {
        return $this->att->company((string) $r->query('company', $r->input('company', '')), $perm);
    }

    public function options(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->att->options($this->company($r))]);
    }

    public function routine(Request $r): JsonResponse
    {
        $r->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'branch' => ['nullable', 'string', 'size:26']]);
        $c = $this->company($r);

        return response()->json(['data' => $this->att->routine($c, (string) $r->query('date', now('Asia/Dhaka')->toDateString()), $r->query('branch'))]);
    }

    public function dashboard(Request $r): JsonResponse
    {
        $r->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'branch' => ['nullable', 'string', 'size:26']]);
        $c = $this->company($r);
        $b = $r->query('branch') ? Branch::query()->where(['uuid' => (string) $r->query('branch'), 'company_id' => $c->id])->first() : null;

        return response()->json(['data' => $this->att->dashboard($c, $b, $r->query('date'))]);
    }

    public function roster(Request $r): JsonResponse
    {
        $r->validate(['batch' => ['required', 'string', 'size:26'], 'date' => ['required', 'date_format:Y-m-d'], 'slot' => ['nullable', 'string', 'max:12']]);

        return response()->json(['data' => $this->att->roster((string) $r->query('batch'), (string) $r->query('date'), $r->query('slot'))]);
    }

    public function save(Request $r): JsonResponse
    {
        $in = $r->validate(['batch' => ['required', 'string', 'size:26'], 'date' => ['required', 'date_format:Y-m-d'], 'slot' => ['nullable', 'string', 'max:12'], 'note' => ['nullable', 'string', 'max:255'], 'submit' => ['nullable', 'boolean'],
            'records' => ['nullable', 'array', 'max:500'], 'records.*.student' => ['required', 'string', 'size:26'], 'records.*.status' => ['nullable', 'string', 'max:8'], 'records.*.note' => ['nullable', 'string', 'max:255']]);
        $s = $this->att->save($r->user(), $in, (bool) ($in['submit'] ?? false));

        return response()->json(['data' => $this->att->presentSession($s)], 201);
    }

    public function submit(Request $r, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->att->presentSession($this->att->submitDraft($r->user(), $uuid))]);
    }

    public function review(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(['decision' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => $this->att->presentSession($this->att->review($r->user(), $uuid, $in['decision'], $in['note'] ?? null))]);
    }

    public function history(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->att->history($this->company($r), $r->query())]);
    }

    public function show(string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->att->show($uuid)]);
    }

    public function correctionStore(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(['reason' => ['required', 'string', 'max:255'], 'changes' => ['required', 'array', 'min:1', 'max:500'], 'changes.*.student' => ['required', 'string', 'size:26'], 'changes.*.status' => ['required', 'string', 'max:8']]);
        $c = $this->att->requestCorrection($r->user(), $uuid, $in['reason'], $in['changes']);

        return response()->json(['data' => ['id' => $c->uuid, 'status' => $c->status]], 201);
    }

    public function corrections(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->att->corrections($this->company($r), $r->query('status'))]);
    }

    public function correctionDecide(Request $r, string $uuid): JsonResponse
    {
        $in = $r->validate(['decision' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:255']]);
        $c = $this->att->decideCorrection($r->user(), $uuid, $in['decision'], $in['note'] ?? null);

        return response()->json(['data' => ['id' => $c->uuid, 'status' => $c->status]]);
    }

    public function report(Request $r, string $type): JsonResponse
    {
        return response()->json(['data' => $this->att->report($this->company($r), $type, $r->query())]);
    }
}
