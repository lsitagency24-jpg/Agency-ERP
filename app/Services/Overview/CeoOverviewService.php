<?php

namespace App\Services\Overview;

use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Services\Accounting\BookAccess;
use App\Services\Overview\Providers\AccountingOverviewProvider;
use App\Services\Overview\Providers\ManagerOverviewProvider;
use App\Services\Overview\Providers\EducationOverviewProvider;
use App\Services\Overview\Providers\SectorProvider;
use App\Services\SimpleAccounts\SimpleAccountsService;
use App\Models\SimpleEntry;
use App\Models\SimplePayment;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;

/**
 * Reporting layer only. It reads the authoritative sources (Phase 04 ledger, user records, module registry) and
 * owns no business data. Every figure is authorised before aggregation; a missing source is never shown as zero.
 */
class CeoOverviewService
{
    /** @var array<string,SectorProvider> */
    private array $sectors = [];

    public function __construct(
        private AccessService $access, private BookAccess $books, private \App\Services\SimpleAccounts\InvoiceService $billing,
        private AccountingOverviewProvider $accounting, private ManagerOverviewProvider $managers, private SimpleAccountsService $simple,
    ) {
        foreach (config('overview.sectors') as $key => $def) {
            $this->sectors[$key] = $key === 'education' ? new EducationOverviewProvider($key, $def['module'], $def['metrics']) : new SectorProvider($key, $def['module'], $def['metrics']);
        }
        $this->sectors['leads'] = new \App\Services\Overview\Providers\CrmOverviewProvider('leads', 'education_crm', array_map(fn ($m) => $m, config('overview.lead_metrics')), app(\App\Services\Crm\CrmQuery::class));
    }

    public function overview(\App\Models\User $user, OverviewFilters $f, array $sections, bool $fresh = false): array
    {
        $key = 'ceo_overview:'.$user->id.':'.md5(json_encode([$f->toContext(), $sections, $this->fingerprint()]));
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, (int) config('overview.cache_seconds'), fn () => $this->build($f, $sections));
    }

    /** Changes whenever accounting data or the company list changes, so cached figures are never stale for long. */
    private function fingerprint(): string
    {
        return \App\Models\CrmLead::query()->withoutGlobalScopes()->max('updated_at').'|'.\App\Models\CrmLead::query()->withoutGlobalScopes()->count().'|'.\App\Models\CrmFollowup::query()->withoutGlobalScopes()->max('updated_at').'|'.\App\Models\CrmFollowup::query()->withoutGlobalScopes()->count().'|'.\Illuminate\Support\Facades\DB::table('crm_campaign_expenses')->max('id').'|'.SimpleEntry::query()->max('updated_at').'|'.SimpleEntry::query()->count().'|'.SimpleEntry::query()->where('status', 'pending_approval')->count().'|'.SimpleEntry::query()->where('status', 'active')->count().'|'.SimplePayment::query()->max('id').'|'.\App\Models\Invoice::query()->withoutGlobalScopes()->max('updated_at').'|'.\App\Models\Receipt::query()->withoutGlobalScopes()->max('id').'|'.JournalEntry::query()->max('id').'|'.JournalEntry::query()->max('updated_at').'|'.AccountingBook::query()->max('updated_at')
            .'|'.AccessService::runAsSystem(fn () => Company::query()->max('updated_at').'|'.Company::query()->count().'|'.Branch::query()->count());
    }

    private function wants(array $sections, string $s): bool
    {
        return in_array($s, $sections, true);
    }

    private function build(OverviewFilters $f, array $sections): array
    {
        $companies = $this->companies($f);
        $enabled = $this->enabledModules($companies);
        $out = [
            'meta' => [
                'generated_at' => now()->utc()->toIso8601String(), 'filters' => $f->toContext(), 'refresh_seconds' => (int) config('overview.refresh_seconds'),
                'basis' => [
                    'period' => 'Revenue, expenses and profit are period figures (accrual, from posted journals) for the selected dates.',
                    'balance' => 'Cash, bank, receivables and payables are balances as of the end date.',
                    'backlog' => 'Follow-ups and open work are current, not period-based.',
                ],
                'company_count' => $companies->count(),
            ],
            'catalog' => $this->catalog(),
        ];
        if ($this->wants($sections, 'leads') || $this->wants($sections, 'lead_sources')) {
            $out['leads'] = $this->leads($companies, $enabled, $f);
            $out['lead_sources'] = $this->leadSources($companies, $enabled, $f, $out['leads']['availability']);
        }
        if ($this->wants($sections, 'financials') || $this->wants($sections, 'companies')) {
            $out['simple'] = $this->access->hasAnywhere('simple.entry.view')
                ? ['availability' => 'available'] + $this->simple->summary($f, $f->category) + ['pending_requests' => $this->simple->pendingRequests()] + $this->billing->overview()
                : ['availability' => 'restricted', 'amounts' => null, 'by_company' => [], 'by_category' => []];
        }
        $financial = null;
        if ($this->wants($sections, 'financials') || $this->wants($sections, 'companies') || $this->wants($sections, 'branches')) {
            $financial = $this->financialByCompany($companies, $f);
        }
        if ($this->wants($sections, 'financials')) {
            $out['financials'] = $this->consolidated($financial, $f);
        }
        if ($this->wants($sections, 'companies')) {
            $out['companies'] = $this->companyPanels($companies, $enabled, $financial, $f);
        }
        if ($this->wants($sections, 'categories')) {
            $out['categories'] = $this->categories($companies, $enabled);
        }
        if ($this->wants($sections, 'branches')) {
            $out['branches'] = $this->branches($companies, $f, $enabled);
        }
        if ($this->wants($sections, 'managers')) {
            $out['managers'] = $this->managerSection($f);
        }
        if ($this->wants($sections, 'alerts')) {
            $out['alerts'] = $this->alerts($companies, $f, $enabled);
        }

        return $out;
    }

    /** Authorised, non-archived companies (the company scope on the model already restricts to the user's access). */
    private function companies(OverviewFilters $f)
    {
        return Company::query()->where('status', '!=', 'archived')->with('businessType')
            ->when($f->company, fn ($q) => $q->whereKey($f->company->id))
            ->when($f->businessType, fn ($q) => $q->where('business_type_id', $f->businessType->id))
            ->orderBy('name')->get();
    }

    /** company_id => [enabled module keys] */
    private function enabledModules($companies): array
    {
        $keys = Module::query()->pluck('key', 'id');
        $out = [];
        foreach (CompanyModule::withoutGlobalScopes()->whereIn('company_id', $companies->pluck('id'))->where('is_enabled', true)->get(['company_id', 'module_id']) as $cm) {
            $out[$cm->company_id][] = $keys[$cm->module_id] ?? null;
        }

        return $out;
    }

    private function catalog(): array
    {
        $c = ['accounting' => $this->accounting->definitions(), 'managers' => $this->managers->definitions()];
        foreach ($this->sectors as $k => $p) {
            $c[$k] = $p->definitions();
        }

        return $c;
    }

    /** Companies whose CRM module is switched on, among the authorised ones. */
    private function crmCompanies($companies, array $enabled)
    {
        return $companies->filter(fn ($c) => in_array('education_crm', $enabled[$c->id] ?? [], true))->values();
    }

    /** Real lead figures (CrmQuery definition) for companies with the CRM on; "not_implemented" only when no authorised company has it. */
    private function leads($companies, array $enabled, OverviewFilters $f): array
    {
        $p = $this->sectors['leads'];
        $crm = $this->crmCompanies($companies, $enabled);
        if ($crm->isEmpty() || ! $this->access->hasAnywhere('crm.lead.view_assigned')) {
            return ['availability' => $crm->isEmpty() ? 'not_implemented' : 'restricted', 'module' => 'education_crm', 'enabled_for_companies' => $crm->isNotEmpty(),
                'metrics' => array_map(fn () => null, config('overview.lead_metrics')), 'drilldown' => null];
        }
        $ids = $crm->pluck('id')->all();
        $metrics = $p->aggregate($ids, $f->branch?->id, $f);
        $any = $crm->contains(fn ($c) => $p->availability($c) === 'available');

        return ['availability' => $any ? 'available' : 'no_records', 'module' => 'education_crm', 'enabled_for_companies' => true, 'metrics' => $metrics,
            'by_company' => $crm->map(fn ($c) => ['company' => $c->uuid, 'metrics' => $p->aggregate([$c->id], $f->branch?->id, $f)])->all(),
            'drilldown' => ['to' => '/education/crm', 'overdue_to' => '/education/crm?tab=followups&view=overdue', 'unassigned_to' => '/education/crm?tab=leads&view=unassigned']];
    }

    private function leadSources($companies, array $enabled, OverviewFilters $f, string $availability): array
    {
        $base = ['module' => 'education_crm', 'registry_defaults' => config('overview.lead_source_defaults'),
            'unknown_source_policy' => 'Leads without a source are reported under an explicit Unknown source and are never dropped from totals.',
            'cost_support' => 'Advertising cost, cost per lead and attributed revenue are shown only when real cost data exists.'];
        $crm = $this->crmCompanies($companies, $enabled);
        if (! in_array($availability, ['available', 'no_records'], true) || $crm->isEmpty()) {
            return ['availability' => $availability, 'sources' => []] + $base;
        }
        $p = $this->sectors['leads'];
        $cost = $p->cost($crm->pluck('id')->all());

        return ['availability' => $availability, 'sources' => $p->sources($crm->pluck('id')->all(), $f->branch?->id, $f),
            'cost' => ['available' => $cost['available'], 'spent' => $cost['spent_minor'] > 0 ? Money::format($cost['spent_minor']) : null, 'pending' => Money::format($cost['pending_minor']),
                'campaign_leads' => $cost['campaign_leads'], 'cost_per_lead' => $cost['cost_per_lead_minor'] === null ? null : Money::format($cost['cost_per_lead_minor'])]] + $base;
    }

    /** company uuid => result of AccountingOverviewProvider::amounts */
    private function financialByCompany($companies, OverviewFilters $f): array
    {
        $out = [];
        foreach ($companies as $c) {
            $book = $this->accounting->bookFor($c);
            $out[$c->uuid] = $this->accounting->amounts($book, $f, $f->branch?->id, true) + ['company' => $c->uuid];
        }

        return $out;
    }

    private function fmt(?array $amounts): ?array
    {
        return $amounts === null ? null : array_map(fn ($v) => Money::format($v), $amounts);
    }

    private function consolidated(array $byCompany, OverviewFilters $f): array
    {
        $included = [];
        $excluded = [];
        $sum = [];
        foreach ($byCompany as $uuid => $r) {
            if ($r['amounts'] !== null && in_array($r['availability'], ['available', 'no_records'], true)) {
                $included[] = $uuid;
                foreach ($r['amounts'] as $k => $v) {
                    $sum[$k] = ($sum[$k] ?? 0) + $v;
                }
            } else {
                $excluded[] = ['company' => $uuid, 'availability' => $r['availability'], 'reason' => $r['reason'] ?? null];
            }
        }
        $total = count($byCompany);
        $availability = $total === 0 ? 'no_records' : (! $included ? 'not_configured' : (count($included) === $total ? 'available' : 'partially_available'));
        if ($excluded && collect($excluded)->every(fn ($e) => $e['availability'] === 'restricted')) {
            $availability = 'restricted';
        }

        // Central treasury: the group book, only on the unfiltered group view and only if the viewer may see it.
        $treasury = ['availability' => 'not_configured', 'amounts' => null];
        if (! $f->company && ! $f->branch && ! $f->businessType) {
            $group = AccountingBook::query()->where('kind', AccountingBook::KIND_GROUP)->first();
            if ($group) {
                $r = $this->accounting->amounts($group, $f, null, true);
                $treasury = ['availability' => $r['availability'], 'reason' => $r['reason'] ?? null, 'amounts' => $this->fmt($r['amounts']), 'book' => $group->uuid];
            }
        } else {
            $treasury = ['availability' => 'not_applicable', 'reason' => 'company_filter', 'amounts' => null];
        }

        return [
            'availability' => $availability, 'included_companies' => $included, 'excluded_companies' => $excluded,
            'amounts' => $included ? $this->fmt($sum) : null,
            'central_treasury' => $treasury,
            'not_available' => [
                'cash_collection' => ['availability' => 'not_implemented', 'module' => 'invoicing', 'reason' => 'Actual collections need the income and payments module; they cannot be derived from journals alone.'],
            ],
            'consolidation' => [
                'method' => 'sum_of_company_books', 'inter_company_elimination' => 'not_built',
                'note' => 'Company books are added together. No workflow creates inter-company entries yet, so nothing can be double counted today; elimination must be built before such transfers exist.',
            ],
            'basis' => 'accrual',
            'drilldown' => ['to' => '/accounting/reports'],
        ];
    }

    private function companyPanels($companies, array $enabled, array $financial, OverviewFilters $f): array
    {
        $mgrCounts = $this->access->hasAnywhere('workforce.manager.view') ? $this->managers->countsByCompany($f) : null;
        $branchCounts = Branch::query()->where('status', '!=', 'archived')->whereIn('company_id', $companies->pluck('id'))
            ->when($f->branch, fn ($q) => $q->whereKey($f->branch->id))->selectRaw('company_id, COUNT(*) n')->groupBy('company_id')->pluck('n', 'company_id');

        return $companies->map(function (Company $c) use ($enabled, $financial, $mgrCounts, $branchCounts, $f) {
            $mods = $enabled[$c->id] ?? [];
            $r = $financial[$c->uuid] ?? null;
            $providers = [];
            foreach ($this->sectors as $key => $p) {
                if ($p->requiredModule() && in_array($p->requiredModule(), $mods, true)) {
                    $providers[] = ['key' => $key, 'module' => $p->requiredModule(), 'availability' => $p->availability($c), 'metric_count' => count($p->definitions())];
                }
            }

            return [
                'id' => $c->uuid, 'code' => $c->code, 'name' => $c->name, 'name_bn' => $c->name_bn, 'status' => $c->status, 'has_logo' => (bool) $c->logo_path,
                'business_type' => $c->businessType?->only(['code', 'name', 'name_bn']),
                'branches_count' => (int) ($branchCounts[$c->id] ?? 0),
                'financial' => ['availability' => $r['availability'] ?? 'not_configured', 'reason' => $r['reason'] ?? null, 'amounts' => $this->fmt($r['amounts'] ?? null), 'book' => $r['book'] ?? null],
                'managers' => $mgrCounts === null ? ['availability' => 'restricted', 'count' => null] : ['availability' => 'available', 'count' => (int) ($mgrCounts[$c->id] ?? 0)],
                'providers' => $providers,
                'education' => $this->educationBlock($c, $mods, $f),
                'leads' => $this->companyLeads($c, $mods, $f),
                'daily_report' => ['availability' => 'not_implemented'],
                'drilldown' => ['to' => '/companies/'.$c->uuid],
            ];
        })->values()->all();
    }

    /** Real lead figures for one company panel; not_implemented when its CRM is off (never a made-up zero). */
    private function companyLeads(Company $c, array $mods, OverviewFilters $f): array
    {
        if (! in_array('education_crm', $mods, true)) {
            return ['availability' => 'not_implemented'];
        }
        if (! $this->access->hasAnywhere('crm.lead.view_assigned')) {
            return ['availability' => 'restricted'];
        }
        $p = $this->sectors['leads'];
        $m = $p->aggregate([$c->id], $f->branch?->id, $f);

        return ['availability' => $p->availability($c), 'metrics' => ['total' => $m['total'], 'active' => $m['active'], 'today' => $m['today'], 'followups_overdue' => $m['followups_overdue'], 'unassigned' => $m['unassigned']], 'drilldown' => ['to' => '/education/crm']];
    }

    private function branchLeads(Company $c, Branch $b, array $enabled, OverviewFilters $f): array
    {
        if (! in_array('education_crm', $enabled[$c->id] ?? [], true)) {
            return ['availability' => 'not_implemented'];
        }
        if (! $this->access->hasAnywhere('crm.lead.view_assigned')) {
            return ['availability' => 'restricted'];
        }
        $m = $this->sectors['leads']->aggregate([$c->id], $b->id, $f);

        return ['availability' => 'available', 'metrics' => ['total' => $m['total'], 'active' => $m['active'], 'followups_overdue' => $m['followups_overdue']]];
    }

    /** Real education figures for a company with the education module on; null otherwise (never a made-up zero). */
    private function educationBlock(Company $c, array $mods, OverviewFilters $f): ?array
    {
        $p = $this->sectors['education'] ?? null;
        if (! $p instanceof EducationOverviewProvider || ! in_array($p->requiredModule(), $mods, true)) {
            return null;
        }

        return ['availability' => $p->availability($c), 'metrics' => $p->metrics($c, $f), 'categories' => $p->categories($c),
            'unavailable' => ['students_total', 'admissions_new', 'fees_outstanding', 'attendance_rate', 'certificates'], 'drilldown' => ['to' => '/education']];
    }

    private function categories($companies, array $enabled): array
    {
        return [
            'availability' => 'not_implemented',
            'reason' => 'Course, service, training, project and land-service categories come from sector modules that are not built yet. When they exist they appear here automatically; records without a category go to "Uncategorized".',
            'companies' => $companies->map(function (Company $c) use ($enabled) {
                $mods = $enabled[$c->id] ?? [];
                $sector = collect(['education', 'agency', 'driving', 'land'])->first(fn ($s) => in_array(config("overview.sectors.$s.module"), $mods, true));

                return ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn, 'sector' => $sector, 'availability' => 'not_implemented', 'categories' => []];
            })->values()->all(),
            'category_financials' => 'Category-level revenue, expense and profit show "Not allocated" until the sector module records an allocation; expenses are never split by guesswork.',
        ];
    }

    private function branches($companies, OverviewFilters $f, array $enabled = []): array
    {
        $branches = Branch::query()->where('status', '!=', 'archived')->whereIn('company_id', $companies->pluck('id'))
            ->when($f->branch, fn ($q) => $q->whereKey($f->branch->id))->orderBy('company_id')->orderBy('name')->get();
        $names = $this->access->hasAnywhere('workforce.manager.view') ? $this->managers->namesByBranch($f) : null;
        $byCompany = $companies->keyBy('id');
        $rows = [];
        foreach ($branches as $b) {
            $c = $byCompany[$b->company_id];
            $book = $this->accounting->bookFor($c);
            $r = $this->accounting->amounts($book, $f, $b->id, false);
            $rows[] = [
                'id' => $b->uuid, 'code' => $b->code, 'name' => $b->name, 'name_bn' => $b->name_bn, 'status' => $b->status,
                'company' => ['id' => $c->uuid, 'name' => $c->name, 'name_bn' => $c->name_bn],
                'managers' => $names === null ? null : ($names[$b->id] ?? []),
                'financial' => ['availability' => $r['availability'], 'reason' => $r['reason'] ?? null, 'amounts' => $this->fmt($r['amounts']), 'book' => $r['book'] ?? null],
                'leads' => $this->branchLeads($c, $b, $enabled, $f), 'admissions' => ['availability' => 'not_implemented'], 'daily_closing' => ['availability' => 'not_implemented'],
                'drilldown' => ['to' => '/branches'],
            ];
        }

        return ['availability' => $rows ? 'available' : 'no_records', 'rows' => $rows,
            'note' => 'Branch figures are the branch dimension of the company book; company totals already include each branch exactly once.'];
    }

    private function managerSection(OverviewFilters $f): array
    {
        if (! $this->access->hasAnywhere('workforce.manager.view')) {
            return ['availability' => 'restricted', 'rows' => []];
        }
        $rows = $this->managers->list($f);

        return ['availability' => $rows ? 'available' : 'no_records', 'rows' => $rows, 'unavailable_fields' => ['checkin', 'collections', 'expenses', 'tasks', 'daily_report', 'cash_discrepancy'],
            'note' => 'Last activity is the last use of the application. It is not attendance or productivity.'];
    }

    private function alerts($companies, OverviewFilters $f, array $enabled): array
    {
        $items = [];
        foreach ($companies as $c) {
            $book = $this->accounting->bookFor($c);
            $mods = in_array('accounting', $enabled[$c->id] ?? [], true);
            if (! $book && $mods && $this->access->can('accounting.book.manage', $c->id)) {
                $items[] = ['key' => 'books_not_initialized', 'count' => 1, 'severity' => 'info', 'company' => $c->uuid, 'company_name' => $c->name, 'to' => '/accounting/books'];
                continue;
            }
            if ($book) {
                foreach ($this->accounting->alerts($book, $f) as $a) {
                    $items[] = $a + ['company' => $c->uuid, 'company_name' => $c->name];
                }
                if ($book->initialization_status !== 'initialized' && $this->books->allows($book, 'accounting.opening.manage')) {
                    $items[] = ['key' => 'books_not_initialized', 'count' => 1, 'severity' => 'info', 'company' => $c->uuid, 'company_name' => $c->name, 'book' => $book->uuid, 'to' => '/accounting/opening-balances'];
                }
            }
        }
        if ($this->access->hasAnywhere('crm.lead.view_assigned')) {
            foreach ($this->crmCompanies($companies, $enabled) as $c) {
                $n = $this->sectors['leads']->aggregate([$c->id], $f->branch?->id, $f)['followups_overdue'];
                if ($n > 0) {
                    $items[] = ['key' => 'followups_overdue', 'count' => $n, 'severity' => 'warning', 'company' => $c->uuid, 'company_name' => $c->name, 'to' => '/education/crm?tab=followups&view=overdue'];
                }
            }
        }
        $supported = ['draft_journals', 'books_not_initialized', 'no_open_period', 'followups_overdue'];
        $unsupported = [];
        foreach (config('overview.alert_catalog') as $key => $module) {
            if (! in_array($key, $supported, true)) {
                $unsupported[] = ['key' => $key, 'module' => $module, 'availability' => 'not_implemented'];
            }
        }

        return ['availability' => 'available', 'items' => $items, 'not_implemented' => $unsupported,
            'expense_threshold_note' => 'The BDT 3,000 expense approval threshold (settings inheritance) is applied by the future expense workflow; no approvals exist yet.'];
    }
}
