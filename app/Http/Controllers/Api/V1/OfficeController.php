<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Education\Office\OfficeService;
use App\Services\Education\Office\TrackingService;
use App\Services\Education\Staff\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** LSIT-010I-2 office desk. Thin: every rule lives in OfficeService. */
class OfficeController extends Controller
{
    public function __construct(private OfficeService $office, private StaffService $staff, private TrackingService $tracking) {}

    private function ok($d, int $s = 200): JsonResponse
    {
        return response()->json(['data' => $d], $s);
    }

    private function place(Request $r): array
    {
        $r->validate(['company' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26']]);

        return $this->staff->place((string) $r->query('company', $r->input('company')), (string) $r->query('branch', $r->input('branch')), 'education.office.manage');
    }

    public function index(Request $r, string $kind): JsonResponse
    {
        [$c, $b] = $this->place($r);

        return $this->ok($this->office->list($kind, $c, $b, $r->query('period')));
    }

    public function store(Request $r, string $kind): JsonResponse
    {
        [$c, $b] = $this->place($r);
        $in = $r->validate(['title' => ['required', 'string', 'max:190'], 'details' => ['nullable', 'string', 'max:4000'], 'staff' => ['nullable', 'string', 'size:26'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'period' => ['nullable', 'string', 'max:7'], 'amount' => ['nullable', 'string', 'max:20'], 'quantity' => ['nullable', 'integer'], 'extra' => ['nullable', 'string', 'max:120']]);

        return $this->ok($this->office->create($kind, $c, $b, $in), 201);
    }

    public function update(Request $r, string $kind, string $id): JsonResponse
    {
        $in = $r->validate(['title' => ['nullable', 'string', 'max:190'], 'details' => ['nullable', 'string', 'max:4000'], 'staff' => ['nullable', 'string', 'size:26'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'amount' => ['nullable', 'string', 'max:20'], 'quantity' => ['nullable', 'integer'], 'extra' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'string', 'max:16'], 'note' => ['nullable', 'string', 'max:2000']]);

        return $this->ok($this->office->update($id, array_intersect_key($in, $r->all())));
    }

    public function destroy(string $kind, string $id): JsonResponse
    {
        $this->office->remove($id);

        return $this->ok(['removed' => true]);
    }

    public function reports(Request $r): JsonResponse
    {
        [$c, $b] = $this->place($r);

        return $this->ok($this->office->reports($c, $b, $r->query('date')));
    }

    public function myWork(): JsonResponse
    {
        return $this->ok($this->office->myWork());
    }

    public function markMine(string $id): JsonResponse
    {
        return $this->ok($this->office->markMine($id));
    }

    public function writeReport(Request $r): JsonResponse
    {
        $in = $r->validate(['details' => ['required', 'string', 'max:4000']]);

        return $this->ok($this->office->writeReport($in['details']), 201);
    }

    public function tracking(Request $r): JsonResponse
    {
        $r->validate(['company' => ['required', 'string', 'size:26'], 'date' => ['nullable', 'date_format:Y-m-d'], 'month' => ['nullable', 'string', 'max:7']]);

        return $this->ok($this->tracking->overview((string) $r->query('company'), $r->query('date'), $r->query('month')));
    }
}
