<?php

namespace App\Http\Controllers\Api\V1\Accounting;

use App\Exceptions\RuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\FinancialPeriod;
use App\Models\Accounting\JournalEntry;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Services\Accounting\BookAccess;
use App\Services\Accounting\BookService;
use App\Services\Accounting\LedgerService;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BookController extends Controller
{
    use ResolvesBooks;

    public function __construct(private BookAccess $access, private BookService $books, private LedgerService $ledger, private AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        $books = $this->access->visible('accounting.chart.view')->with('company')->orderBy('kind', 'desc')->orderBy('code')->get();
        $visibleCompanyIds = app(AccessService::class)->companyIds('accounting.book.manage');
        // Companies the user may configure that still have no book (new companies are picked up here).
        $missing = Company::query()->where('status', '!=', 'archived')->whereNotIn('id', AccountingBook::query()->whereNotNull('company_id')->pluck('company_id'))
            ->when($visibleCompanyIds !== null, fn ($q) => $q->whereIn('id', $visibleCompanyIds ?: [0]))->orderBy('name')->get(['uuid', 'name', 'name_bn', 'code']);

        return response()->json(['data' => $books->map(fn ($b) => $this->present($b))->values(), 'uninitialized_companies' => $missing,
            'group_book_exists' => AccountingBook::query()->where('kind', AccountingBook::KIND_GROUP)->exists()]);
    }

    /** Idempotent: creates the book and the chart template for one company (or every company still missing one). */
    public function initialize(Request $request): JsonResponse
    {
        $data = $request->validate(['company' => ['nullable', 'string', 'size:26']]);
        $actor = $request->user();
        $companies = Company::query()->where('status', '!=', 'archived')
            ->when($data['company'] ?? null, fn ($q, $u) => $q->where('uuid', $u))->get();
        if (! empty($data['company']) && $companies->isEmpty()) {
            throw new RuleViolation('not_found', 'Company not found.', 404);
        }
        $created = [];
        $skipped = [];
        foreach ($companies as $company) {
            if (! app(AccessService::class)->can('accounting.book.manage', $company->id)) {
                if (! empty($data['company'])) {
                    throw new RuleViolation('not_found', 'Company not found.', 404);
                }

                continue;
            }
            if (! $this->moduleEnabled($company)) {
                $skipped[] = ['company' => $company->name, 'reason' => 'module_disabled'];

                continue;
            }
            $book = $this->books->ensureCompanyBook($company, $actor);
            $created[] = $this->present($book->load('company'));
        }
        if (! empty($data['company']) && $skipped) {
            throw new RuleViolation('module_disabled', 'Enable the Accounting module for this company first (Modules page).', 422);
        }

        return response()->json(['data' => $created, 'skipped' => $skipped]);
    }

    public function initializeGroup(Request $request): JsonResponse
    {
        if (! app(AccessService::class)->can('accounting.book.manage')) { // group scope only
            throw new RuleViolation('forbidden', 'Only group-wide administrators can create the group treasury book.', 403);
        }

        return response()->json(['data' => $this->present($this->books->ensureGroupBook($request->user())->load('company'))]);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $book = $this->access->find($uuid, 'accounting.book.manage');
        $data = $request->validate(['legal_entity_status' => ['required', Rule::in(['unconfirmed', 'separate_legal_entity', 'operating_unit'])]]);
        $old = $book->legal_entity_status;
        $book->forceFill($data)->save();
        $this->audit->record('accounting.book.updated', ['actor' => $request->user()->id, 'company_id' => $book->company_id, 'subject_type' => 'accounting_book', 'subject_id' => $book->uuid, 'old' => ['legal_entity_status' => $old], 'new' => $data]);

        return response()->json(['data' => $this->present($book->load('company'))]);
    }

    public function overview(Request $request): JsonResponse
    {
        $books = $this->access->visible('accounting.chart.view')->with('company')->orderBy('kind', 'desc')->orderBy('code')->get();
        $canCash = fn (AccountingBook $b) => $this->access->allows($b, 'accounting.cashbank.view');
        $canJournal = fn (AccountingBook $b) => $this->access->allows($b, 'accounting.journal.view');
        $today = now('Asia/Dhaka')->toDateString();
        $rows = $books->map(function (AccountingBook $b) use ($canCash, $canJournal, $today) {
            $row = $this->present($b) + [
                'open_periods' => FinancialPeriod::query()->where('accounting_book_id', $b->id)->where('status', 'open')->count(),
                'accounts' => Account::query()->where('accounting_book_id', $b->id)->count(),
            ];
            if ($canJournal($b)) {
                $row['posted_journals'] = JournalEntry::query()->where('accounting_book_id', $b->id)->whereIn('status', JournalEntry::COUNTED)->count();
                $row['draft_journals'] = JournalEntry::query()->where('accounting_book_id', $b->id)->where('status', 'draft')->count();
            }
            if ($canCash($b) && $b->initialization_status !== 'not_configured') {
                $row['cash_bank'] = $this->ledger->cashAndBank($b, $today);
            }

            return $row;
        });

        return response()->json(['data' => [
            'books' => $rows->values(),
            'configured' => $books->count(), 'initialized' => $books->where('initialization_status', 'initialized')->count(),
            'consolidated_reporting' => ['available' => false, 'reason' => 'Consolidation with inter-company elimination is not implemented yet, so no group totals are shown.'],
        ]]);
    }

    private function moduleEnabled(Company $company): bool
    {
        return CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->where('is_enabled', true)
            ->whereIn('module_id', \App\Models\Module::query()->where('key', 'accounting')->pluck('id'))->exists();
    }
}
