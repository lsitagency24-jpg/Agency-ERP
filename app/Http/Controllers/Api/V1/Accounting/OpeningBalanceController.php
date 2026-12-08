<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\OpeningBalanceBatch;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\OpeningBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpeningBalanceController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private OpeningBalanceService $opening, private JournalService $journals) {}

    public function show(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.opening.manage');
        $batch = OpeningBalanceBatch::query()->where('accounting_book_id', $book->id)->orderByRaw("CASE status WHEN 'posted' THEN 0 WHEN 'awaiting_verification' THEN 1 ELSE 2 END")->orderByDesc('id')->first();

        return response()->json(['data' => $batch ? $this->detail($batch) : null, 'book' => $this->present($book->load('company'))]);
    }

    public function save(Request $request): JsonResponse
    {
        $book = $this->book($request, 'accounting.opening.manage');
        $d = $request->validate([
            'as_of_date' => ['required', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:500'], 'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.account' => ['required', 'string', 'size:26'], 'items.*.branch' => ['nullable', 'string', 'size:26'],
            'items.*.debit' => ['nullable', 'string', 'max:24'], 'items.*.credit' => ['nullable', 'string', 'max:24'], 'items.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $this->detail($this->opening->saveDraft($book, $d['as_of_date'], $d['items'], $d['notes'] ?? null, $request->user()))]);
    }

    public function submit(Request $request, string $uuid): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->opening->submit($this->batch($uuid, 'accounting.opening.manage'), $request->user()))]);
    }

    public function post(Request $request, string $uuid): JsonResponse
    {
        $batch = $this->batch($uuid, 'accounting.opening.authorize');
        $this->opening->post($batch, $request->user(), $this->journals);

        return response()->json(['data' => $this->detail($batch->refresh())]);
    }

    private function batch(string $uuid, string $permission): OpeningBalanceBatch
    {
        $b = OpeningBalanceBatch::query()->where('uuid', $uuid)->first();
        if (! $b) {
            throw new RuleViolation('not_found', 'Not found.', 404);
        }
        $this->access->guard(AccountingBook::query()->findOrFail($b->accounting_book_id), $permission);

        return $b;
    }

    private function detail(OpeningBalanceBatch $b): array
    {
        return ['uuid' => $b->uuid, 'as_of_date' => $b->as_of_date->toDateString(), 'status' => $b->status, 'notes' => $b->notes,
            'posted_at' => $b->posted_at?->toIso8601String(), 'journal' => $b->journal_entry_id ? \App\Models\Accounting\JournalEntry::query()->whereKey($b->journal_entry_id)->value('uuid') : null] + $this->opening->preview($b);
    }
}
