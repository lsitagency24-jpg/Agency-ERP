<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 04A — CEO business overview. Controlled fixtures only. */
class CeoOverviewTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const URL = '/api/v1/ceo/overview';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function ceo(): void
    {
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function enable(Company $c): void
    {
        AccessService::runAsSystem(fn () => CompanyModule::query()->updateOrCreate(
            ['company_id' => $c->id, 'module_id' => Module::query()->where('key', 'accounting')->value('id')], ['is_enabled' => true, 'enabled_at' => now()]));
    }

    private function acct(AccountingBook $b, string $code): string
    {
        return Account::query()->where('accounting_book_id', $b->id)->where('code', $code)->firstOrFail()->uuid;
    }

    /** An initialized book (opening cash 10,000 = capital 10,000) with FY2027. */
    private function initializedBook(string $code): AccountingBook
    {
        $c = $this->company($code);
        $this->enable($c);
        $this->postJson('/api/v1/accounting/books/initialize', ['company' => $c->uuid])->assertOk();
        $b = AccountingBook::query()->where('company_id', $c->id)->firstOrFail();
        $this->postJson('/api/v1/accounting/fiscal-years', ['book' => $b->uuid, 'name' => 'FY2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->assertCreated();
        $uuid = $this->putJson('/api/v1/accounting/opening-balances', ['book' => $b->uuid, 'as_of_date' => '2027-01-01', 'items' => [
            ['account' => $this->acct($b, '1110'), 'debit' => '10000.00'], ['account' => $this->acct($b, '3100'), 'credit' => '10000.00']]])->assertOk()->json('data.uuid');
        $this->postJson("/api/v1/accounting/opening-balances/$uuid/submit")->assertOk();
        $this->postJson("/api/v1/accounting/opening-balances/$uuid/post")->assertOk();
        $this->assertSame('initialized', $b->refresh()->initialization_status);

        return $b;
    }

    /** First postable revenue account of the book (template codes differ per business type). */
    private function revenueAccount(AccountingBook $b): string
    {
        return Account::query()->where('accounting_book_id', $b->id)->where('account_class', 'revenue')->where('allow_posting', true)->orderBy('code')->firstOrFail()->uuid;
    }

    private function entry(AccountingBook $b, array $lines, string $date = '2027-03-10'): void
    {
        $uuid = $this->postJson('/api/v1/accounting/journals', ['book' => $b->uuid, 'entry_date' => $date, 'description' => 't', 'lines' => array_map(
            fn ($l) => ['account' => $l[0] === 'REV' ? $this->revenueAccount($b) : $this->acct($b, $l[0]), $l[1] === 'dr' ? 'debit' : 'credit' => $l[2]] + ($l[3] ?? []), $lines)])->assertCreated()->json('data.uuid');
        $this->postJson("/api/v1/accounting/journals/$uuid/post")->assertOk();
    }

    private function ov(string $qs = ''): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(self::URL.'?'.$qs);
    }

    // 1, 2, 22 -------------------------------------------------------------------------------------------------

    public function test_ceo_gets_the_group_overview_and_every_section(): void
    {
        $this->ceo();
        $r = $this->ov('range=all_time')->assertOk();
        foreach (['meta', 'catalog', 'leads', 'lead_sources', 'financials', 'companies', 'categories', 'branches', 'managers', 'alerts'] as $k) {
            $r->assertJsonStructure([$k]);
        }
        $this->assertSame(6, $r->json('meta.company_count'));
        $this->assertCount(6, $r->json('companies'));
        $this->assertSame('Asia/Dhaka', $r->json('meta.filters.timezone'));
        $this->assertNotEmpty($r->json('meta.generated_at'));
    }

    public function test_super_admin_may_open_it_but_managers_and_accountants_are_denied(): void
    {
        $this->actingAs($this->makeUser('sa@example.test', 'super_admin'));
        $this->ov()->assertOk();
        $lsit = $this->company('LSIT-AGENCY');
        $this->actingAs($this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $lsit));
        $this->ov()->assertForbidden();
        $this->actingAs($this->makeUser('acc@example.test', 'accountant', AccessService::COMPANY, $lsit));
        $this->ov()->assertForbidden();
        $this->getJson(self::URL.'/filters')->assertForbidden();
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    // 3, 4 ----------------------------------------------------------------------------------------------------

    public function test_company_and_branch_filters_are_validated_and_narrow_the_result(): void
    {
        $this->ceo();
        $lsit = $this->company('LSIT-AGENCY');
        $r = $this->ov('company='.$lsit->uuid)->assertOk();
        $this->assertCount(1, $r->json('companies'));
        $this->assertSame($lsit->uuid, $r->json('companies.0.id'));
        $this->assertSame([], $r->json('branches.rows') === [] ? [] : array_filter($r->json('branches.rows'), fn ($b) => $b['company']['id'] !== $lsit->uuid));

        $ramganj = $this->branch('RAMGANJ');
        $this->ov('branch='.$ramganj->uuid)->assertOk()->assertJsonPath('meta.filters.company', Company::query()->find($ramganj->company_id)->uuid);
        $this->ov('company='.$lsit->uuid.'&branch='.$ramganj->uuid)->assertStatus(422)->assertJsonPath('code', 'invalid_branch');
        $this->ov('company='.str_repeat('Z', 26))->assertStatus(422)->assertJsonPath('code', 'invalid_company');
        $this->ov('business_type=nope')->assertStatus(422)->assertJsonPath('code', 'invalid_business_type');
        $this->ov('company='.$lsit->uuid.'&business_type=education')->assertStatus(422);
    }

    public function test_dynamic_companies_appear_without_code_changes(): void
    {
        $this->ceo();
        $this->assertSame(6, $this->ov()->json('meta.company_count'));
        $bt = \App\Models\BusinessType::query()->first();
        $this->postJson('/api/v1/companies', ['name' => 'Future Venture', 'business_type' => $bt->code])->assertCreated();
        Cache::flush();
        $r = $this->ov()->assertOk();
        $this->assertSame(7, $r->json('meta.company_count'));
        $this->assertContains('Future Venture', array_column($r->json('companies'), 'name'));
        $this->assertContains('Future Venture', array_column($this->getJson(self::URL.'/filters')->json('data.companies'), 'name'));
    }

    public function test_date_ranges_resolve_in_asia_dhaka_with_business_date_boundaries(): void
    {
        $this->ceo();
        // 2027-03-10 20:00 UTC is already 2027-03-11 02:00 in Dhaka.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-10 20:00:00', 'UTC'));
        try {
            $f = fn (string $q) => $this->ov($q)->assertOk()->json('meta.filters');
            $this->assertSame(['2027-03-11', '2027-03-11'], [$f('range=today')['from'], $f('range=today')['to']]);
            $this->assertSame('2027-03-10', $f('range=yesterday')['from']);
            $this->assertSame(['2027-03-01', '2027-03-31'], [$f('range=this_month')['from'], $f('range=this_month')['to']]);
            $this->assertSame(['2027-02-01', '2027-02-28'], [$f('range=previous_month')['from'], $f('range=previous_month')['to']]);
            $this->assertSame(['2027-01-01', '2027-12-31'], [$f('range=custom&from=2027-01-01&to=2027-12-31')['from'], $f('range=custom&from=2027-01-01&to=2027-12-31')['to']]);
            $w = $f('range=this_week');
            $this->assertSame(6, (int) CarbonImmutable::parse($w['from'])->dayOfWeek, 'week starts on Saturday');
            $this->assertSame(6, (int) CarbonImmutable::parse($w['from'])->diffInDays(CarbonImmutable::parse($w['to'])));
            $all = $f('range=all_time');
            $this->assertNull($all['from']);
            $this->assertSame('2027-03-11', $all['to']);
            $c = $f('range=custom&from=2027-01-05&to=2027-01-20');
            $this->assertSame(['2027-01-05', '2027-01-20'], [$c['from'], $c['to']]);
            $this->assertSame('2027-01-20', $c['business_date'], 'a past period uses its own end as the business date');
        } finally {
            CarbonImmutable::setTestNow();
        }
        $this->ov('range=custom&from=2027-02-30&to=2027-03-01')->assertStatus(422)->assertJsonPath('code', 'invalid_range');
        $this->ov('range=custom&from=2027-03-02&to=2027-03-01')->assertStatus(422);
        $this->ov('range=custom')->assertStatus(422);
        $this->ov('range=bogus')->assertStatus(422);
        $this->ov('range=custom&from=2000-01-01&to=2027-01-01')->assertStatus(422);
    }

    // 8, 13 (availability), 14 -------------------------------------------------------------------------------

    public function test_missing_source_modules_are_not_implemented_never_zero(): void
    {
        $this->ceo();
        $r = $this->ov()->assertOk();
        // Life Support IT has the CRM on (Phase 10B): real lead figures, honestly "no_records" until the first lead exists.
        $this->assertSame('no_records', $r->json('leads.availability'));
        $this->assertSame(0, $r->json('leads.metrics.total'));
        $this->assertNull($r->json('leads.metrics.conversion_rate'), 'conversion needs leads; never a fake 0%');
        $this->assertSame('no_records', $r->json('lead_sources.availability'));
        $this->assertSame([], $r->json('lead_sources.sources'));
        $this->assertFalse($r->json('lead_sources.cost.available'));
        $this->assertNull($r->json('lead_sources.cost.cost_per_lead'));
        $it = collect($r->json('companies'))->firstWhere('code', 'LSIT-IT');
        $this->assertSame('no_records', $it['leads']['availability']);
        foreach (collect($r->json('companies'))->where('code', '!=', 'LSIT-IT') as $other) {
            $this->assertSame('not_implemented', $other['leads']['availability'], 'companies without the CRM must not show lead numbers');
        }
        $this->assertSame('not_implemented', $r->json('categories.availability'));
        $this->assertSame('not_implemented', $r->json('companies.0.leads.availability'));
        $this->assertSame('not_implemented', $r->json('financials.not_available.cash_collection.availability'));
        $this->assertNotEmpty($r->json('lead_sources.registry_defaults'));
        $this->assertContains('unknown', $r->json('lead_sources.registry_defaults'));
        $this->assertNotEmpty($r->json('alerts.not_implemented'));
    }

    public function test_uninitialized_books_show_not_configured_not_zero_profit(): void
    {
        $this->ceo();
        $r = $this->ov('range=all_time')->assertOk();
        $this->assertSame('not_configured', $r->json('financials.availability'));
        $this->assertNull($r->json('financials.amounts'));
        $this->assertSame('not_configured', $r->json('companies.0.financial.availability'));
        $this->assertNull($r->json('companies.0.financial.amounts'));
    }

    // 10, 11, 12 ------------------------------------------------------------------------------------------------

    public function test_financial_totals_reconcile_with_the_ledger_reports(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-AGENCY');
        $this->entry($b, [['1110', 'dr', '900.00'], ['REV', 'cr', '900.00']]);
        $this->entry($b, [['6320', 'dr', '250.00'], ['1110', 'cr', '250.00']]);
        $this->initializedBook('DRIVING'); // second initialized company with no activity

        $r = $this->ov('range=custom&from=2027-01-01&to=2027-12-31&company='.$b->company->uuid)->assertOk();
        $this->assertSame('available', $r->json('financials.availability'));
        $a = $r->json('financials.amounts');
        $pl = $this->getJson('/api/v1/accounting/reports/profit-loss?book='.$b->uuid.'&from=2027-01-01&to=2027-12-31')->json('data.totals');
        $bs = $this->getJson('/api/v1/accounting/reports/balance-sheet?book='.$b->uuid.'&as_of=2027-12-31')->json('data.totals');
        $this->assertSame($pl['revenue'], $a['revenue']);
        $this->assertSame('250.00', $a['expenses']);
        $this->assertSame($pl['net_profit'], $a['net_profit']);
        $this->assertSame('650.00', $a['net_profit']);
        $this->assertSame('10650.00', $a['cash'], 'cash = opening 10,000 + 900 - 250');
        $this->assertSame($bs['asset'], $a['cash_total'], 'only cash accounts exist, so cash total equals total assets');
        $this->assertSame('0.00', $a['receivables']);
    }

    public function test_group_totals_add_company_books_once_and_owner_capital_is_not_revenue(): void
    {
        $this->ceo();
        $x = $this->initializedBook('LSIT-AGENCY');
        $y = $this->initializedBook('DRIVING');
        $this->entry($x, [['1110', 'dr', '500.00'], ['REV', 'cr', '500.00']]);
        $this->entry($y, [['1110', 'dr', '300.00'], ['REV', 'cr', '300.00']]);
        $r = $this->ov('range=custom&from=2027-01-01&to=2027-12-31')->assertOk();
        $a = $r->json('financials.amounts');
        $this->assertSame('800.00', $a['revenue'], 'opening capital 20,000 is never counted as revenue');
        $this->assertSame('20800.00', $a['cash']);
        $this->assertSame('partially_available', $r->json('financials.availability'), 'four companies have no initialized book');
        $this->assertCount(2, $r->json('financials.included_companies'));
        $this->assertCount(4, $r->json('financials.excluded_companies'));
        $this->assertSame('not_built', $r->json('financials.consolidation.inter_company_elimination'));
    }

    public function test_internal_transfers_do_not_create_revenue_or_expense(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-AGENCY');
        $bank = $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b->uuid, 'type' => 'bank', 'display_name' => 'Main Bank', 'masked_identifier' => '****4821'])->assertCreated();
        $bankLedger = $this->getJson('/api/v1/accounting/financial-accounts?book='.$b->uuid)->json('data.0.ledger_account.uuid');
        $uuid = $this->postJson('/api/v1/accounting/journals', ['book' => $b->uuid, 'entry_date' => '2027-04-01', 'description' => 'deposit', 'lines' => [
            ['account' => $bankLedger, 'debit' => '4000.00'], ['account' => $this->acct($b, '1110'), 'credit' => '4000.00']]])->assertCreated()->json('data.uuid');
        $this->postJson("/api/v1/accounting/journals/$uuid/post")->assertOk();
        $a = $this->ov('range=custom&from=2027-01-01&to=2027-12-31&company='.$b->company->uuid)->json('financials.amounts');
        $this->assertSame('0.00', $a['revenue']);
        $this->assertSame('0.00', $a['expenses']);
        $this->assertSame('0.00', $a['net_profit']);
        $this->assertSame('4000.00', $a['bank']);
        $this->assertSame('6000.00', $a['cash']);
        $this->assertSame('10000.00', $a['cash_total']);
    }

    public function test_branches_are_counted_once_inside_their_company(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-IT');
        $r1 = $this->branch('RAMGANJ');
        $c1 = $this->branch('CHATKHIL');
        $this->entry($b, [['1110', 'dr', '300.00', ['branch' => $r1->uuid]], ['REV', 'cr', '300.00', ['branch' => $r1->uuid]]]);
        $this->entry($b, [['1110', 'dr', '200.00', ['branch' => $c1->uuid]], ['REV', 'cr', '200.00', ['branch' => $c1->uuid]]]);
        $r = $this->ov('range=custom&from=2027-01-01&to=2027-12-31&company='.$b->company->uuid)->assertOk();
        $this->assertSame('500.00', $r->json('financials.amounts.revenue'));
        $rows = collect($r->json('branches.rows'))->keyBy('code');
        $this->assertSame('300.00', $rows['RAMGANJ']['financial']['amounts']['revenue']);
        $this->assertSame('200.00', $rows['CHATKHIL']['financial']['amounts']['revenue']);
        $this->assertSame('500.00', $r->json('companies.0.financial.amounts.revenue'));
        $only = $this->ov('range=custom&from=2027-01-01&to=2027-12-31&branch='.$r1->uuid)->assertOk();
        $this->assertSame('300.00', $only->json('financials.amounts.revenue'));
    }

    // 16 cache isolation, 17 refresh -------------------------------------------------------------------------------

    public function test_cache_is_per_user_and_follows_accounting_changes_and_manual_refresh(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-AGENCY');
        $q = 'range=custom&from=2027-01-01&to=2027-12-31&company='.$b->company->uuid;
        $this->assertSame('0.00', $this->ov($q)->json('financials.amounts.revenue'));
        $this->entry($b, [['1110', 'dr', '100.00'], ['REV', 'cr', '100.00']]);
        $this->assertSame('100.00', $this->ov($q)->json('financials.amounts.revenue'), 'a posting changes the cache fingerprint');
        $keys = collect(Cache::getStore() instanceof \Illuminate\Cache\ArrayStore ? array_keys((new \ReflectionProperty(Cache::getStore(), 'storage'))->getValue(Cache::getStore())) : []);
        $this->assertTrue($keys->every(fn ($k) => ! str_contains($k, 'ceo_overview') || preg_match('/ceo_overview:\d+:/', $k)), 'keys include the user id');
        $this->assertNotSame($this->ov($q)->json('meta.generated_at') === null, true);
        $this->ov($q.'&refresh=1')->assertOk();
    }

    public function test_a_viewer_without_the_statement_permission_gets_restricted_not_the_ceos_cached_figures(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-AGENCY');
        $q = 'range=custom&from=2027-01-01&to=2027-12-31&company='.$b->company->uuid;
        $this->assertSame('available', $this->ov($q)->json('financials.availability'));
        $admin = $this->makeUser('sa2@example.test', 'super_admin');
        \Illuminate\Support\Facades\DB::table('user_permission_overrides')->insert([
            'user_id' => $admin->id, 'permission_id' => \App\Models\Permission::query()->where('key', 'accounting.statement.view')->value('id'),
            'effect' => 'deny', 'scope_type' => 'group', 'scope_key' => 'group', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AccessService::class)->forget();
        $this->actingAs($admin);
        $r = $this->ov($q)->assertOk();
        $this->assertSame('restricted', $r->json('financials.availability'));
        $this->assertNull($r->json('financials.amounts'));
        $this->assertNull($r->json('companies.0.financial.amounts'));
    }

    // 7, 5 lead / source (none implemented) → covered by not-implemented test; 18 preferences ----------------------------------

    public function test_dashboard_preferences_are_saved_per_user_validated_and_resettable(): void
    {
        $this->ceo();
        $this->getJson(self::URL.'/preferences')->assertOk()->assertJsonPath('data.density', 'compact');
        $lsit = $this->company('LSIT-AGENCY');
        $this->putJson(self::URL.'/preferences', ['range' => 'this_year', 'company' => $lsit->uuid, 'density' => 'detailed', 'hidden' => ['alerts'], 'sections' => ['financials', 'leads']])
            ->assertOk()->assertJsonPath('data.range', 'this_year')->assertJsonPath('data.density', 'detailed')->assertJsonPath('data.hidden', ['alerts']);
        $this->putJson(self::URL.'/preferences', ['range' => 'custom'])->assertStatus(422);
        $this->putJson(self::URL.'/preferences', ['hidden' => ['bogus']])->assertStatus(422);
        $this->putJson(self::URL.'/preferences', ['company' => str_repeat('Z', 26)])->assertStatus(422);
        $this->actingAs($this->makeUser('ceo2@example.test', 'ceo'));
        $this->getJson(self::URL.'/preferences')->assertJsonPath('data.density', 'compact');
        $this->actingAs(\App\Models\User::query()->where('email', 'ceo@example.test')->first());
        $this->assertSame('detailed', $this->getJson(self::URL.'/preferences')->json('data.density'));
        $this->deleteJson(self::URL.'/preferences')->assertOk()->assertJsonPath('data.density', 'compact');
        $this->assertSame(6, Company::query()->count(), 'display preferences never change company data');
    }

    // 15 drill-down + alerts, manager ---------------------------------------------------------------------------------------

    public function test_alerts_come_from_real_records_and_point_to_authorised_pages(): void
    {
        $this->ceo();
        $b = $this->initializedBook('LSIT-AGENCY');
        $this->postJson('/api/v1/accounting/journals', ['book' => $b->uuid, 'entry_date' => '2027-05-01', 'description' => 'draft', 'lines' => [
            ['account' => $this->acct($b, '1110'), 'debit' => '1.00'], ['account' => $this->revenueAccount($b), 'credit' => '1.00']]])->assertCreated();
        $items = $this->ov('range=custom&from=2027-01-01&to=2027-12-31')->assertOk()->json('alerts.items');
        $draft = collect($items)->firstWhere('key', 'draft_journals');
        $this->assertSame(1, $draft['count']);
        $this->assertSame('/accounting/journals', $draft['to']);
        $this->assertTrue(collect($items)->every(fn ($i) => str_starts_with($i['to'], '/')), 'drill-downs are internal routes');
        $this->assertContains('books_not_initialized', array_column($items, 'key'), 'companies without a ready book are flagged');
    }

    public function test_manager_section_lists_real_managers_and_never_claims_attendance(): void
    {
        $this->ceo();
        $lsit = $this->company('LSIT-AGENCY');
        $this->makeUser('m1@example.test', 'company_manager', AccessService::COMPANY, $lsit);
        $r = $this->ov()->assertOk();
        $this->assertSame('available', $r->json('managers.availability'));
        $this->assertCount(1, $r->json('managers.rows'));
        $this->assertArrayNotHasKey('checkin', $r->json('managers.rows.0'));
        $this->assertContains('checkin', $r->json('managers.unavailable_fields'));
        $this->assertSame(1, $r->json('companies.'.collect($r->json('companies'))->search(fn ($c) => $c['id'] === $lsit->uuid).'.managers.count'));
        $this->ov('company='.$this->company('DRIVING')->uuid)->assertJsonPath('managers.rows', []);
    }

    public function test_no_secrets_or_internal_ids_leak_in_the_payload(): void
    {
        $this->ceo();
        $this->makeUser('m2@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-AGENCY'));
        $json = json_encode($this->ov()->json());
        foreach (['password_hash', 'remember_token', 'two_factor_secret', 'api_token'] as $bad) {
            $this->assertStringNotContainsString($bad, $json);
        }
        $this->assertStringNotContainsString('"id":1,', $json);
    }
}
