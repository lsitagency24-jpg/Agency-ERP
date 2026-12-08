<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\FinancialPeriod;
use App\Models\Accounting\FiscalYear;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\PeriodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PeriodController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private PeriodService $periods) {}

    public function index(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.chart.view');
        $years = FiscalYear::query()->where('accounting_book_id', $book->id)->orderByDesc('starts_on')->get();
        $periods = FinancialPeriod::query()->where('accounting_book_id', $book->id)->orderByDesc('starts_on')->get();

        return response()->json(['data' => [
            'fiscal_years' => $years->map(fn ($y) => ['id' => $y->id, 'name' => $y->name, 'starts_on' => $y->starts_on->toDateString(), 'ends_on' => $y->ends_on->toDateString()])->values(),
            'periods' => $periods->map(fn ($p) => $this->presentPeriod($p, $years))->values(),
        ], 'book' => $this->present($book->load('company'))]);
    }

    public function storeFiscalYear(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.period.manage');
        $d = $request->validate(['name' => ['required', 'string', 'max:60'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d']]);
        $year = $this->periods->createFiscalYear($book, $d['name'], $d['starts_on'], $d['ends_on'], $request->user());

        return response()->json(['data' => ['id' => $year->id, 'name' => $year->name]], 201);
    }

    public function close(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->presentPeriod($this->periods->close($this->period($uuid, 'accounting.period.close'), $request->user()))]);
    }

    public function lock(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->presentPeriod($this->periods->close($this->period($uuid, 'accounting.period.close'), $request->user(), true))]);
    }

    public function reopen(Request $request, string $uuid): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        return response()->json(['data' => $this->presentPeriod($this->periods->reopen($this->period($uuid, 'accounting.period.reopen'), $d['reason'], $request->user()))]);
    }

    private function period(string $uuid, string $permission): FinancialPeriod
    {
        $p = FinancialPeriod::query()->where('uuid', $uuid)->first();
        if (! $p) {
            throw new RuleViolation('not_found', 'Period not found.', 404);
        }
        $this->access->guard(\App\Models\Accounting\AccountingBook::query()->findOrFail($p->accounting_book_id), $permission);

        return $p;
    }

    private function presentPeriod(FinancialPeriod $p, $years = null): array
    {
        return ['uuid' => $p->uuid, 'name' => $p->name, 'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on->toDateString(), 'status' => $p->status,
            'fiscal_year' => $years ? $years->firstWhere('id', $p->fiscal_year_id)?->name : null, 'closed_at' => $p->closed_at?->toIso8601String(), 'reopen_reason' => $p->reopen_reason];
    }

}
