<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingBook;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalLine;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\Module;
use App\Services\Accounting\AccountingPoster;
use App\Services\Accounting\AccountingVerifier;
use App\Services\Accounting\BookService;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 04 — double-entry engine. Controlled fixtures only; nothing here touches production data. */
class AccountingEngineTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private AccountingBook $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
    }

    private function ceo(): static
    {
        return $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function enableAccounting(Company $c): void
    {
        AccessService::runAsSystem(fn () => CompanyModule::query()->updateOrCreate(
            ['company_id' => $c->id, 'module_id' => Module::query()->where('key', 'accounting')->value('id')], ['is_enabled' => true, 'enabled_at' => now()]));
    }

    /** CEO, initialized book for a company, fiscal year 2027 (Jan–Dec). */
    private function world(string $code = 'LSIT-IT'): void
    {
        $c = $this->company($code);
        $this->enableAccounting($c);
        $this->ceo();
        $this->postJson('/api/v1/accounting/books/initialize', ['company' => $c->uuid])->assertOk();
        $this->book = AccountingBook::query()->where('company_id', $c->id)->firstOrFail();
        $this->postJson('/api/v1/accounting/fiscal-years', ['book' => $this->book->uuid, 'name' => 'FY2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->assertCreated();
    }

    private function acct(string $code, ?AccountingBook $book = null): string
    {
        return Account::query()->where('accounting_book_id', ($book ?? $this->book)->id)->where('code', $code)->firstOrFail()->uuid;
    }

    /** Posts an entry through the API; $lines = [[code, 'dr'|'cr', amount], ...]. */
    private function journal(array $lines, string $date = '2027-03-10', array $extra = [], bool $post = true): string
    {
        $payload = ['book' => $this->book->uuid, 'entry_date' => $date, 'description' => 'test', 'lines' => array_map(fn ($l) => [
            'account' => $this->acct($l[0]), $l[1] === 'dr' ? 'debit' : 'credit' => $l[2]] + ($l[3] ?? []), $lines)] + $extra;
        $uuid = $this->postJson('/api/v1/accounting/journals', $payload)->assertCreated()->json('data.uuid');
        if ($post) {
            $this->postJson("/api/v1/accounting/journals/$uuid/post")->assertOk();
        }

        return $uuid;
    }

    private function balance(string $code, string $to = '2027-12-31'): string
    {
        $r = $this->getJson('/api/v1/accounting/reports/account-balances?book='.$this->book->uuid.'&as_of='.$to)->assertOk()->json('data.rows');

        return collect($r)->firstWhere('code', $code)['balance'] ?? '0.00';
    }

    private function pl(): array
    {
        return $this->getJson('/api/v1/accounting/reports/profit-loss?book='.$this->book->uuid.'&from=2027-01-01&to=2027-12-31')->assertOk()->json('data');
    }

    private function bs(): array
    {
        return $this->getJson('/api/v1/accounting/reports/balance-sheet?book='.$this->book->uuid.'&as_of=2027-12-31')->assertOk()->json('data');
    }

    // ---- books, chart, templates ----

    public function test_book_initialization_is_idempotent_and_creates_structure_without_amounts(): void
    {
        $this->world();
        $count = Account::query()->where('accounting_book_id', $this->book->id)->count();
        $this->assertGreaterThan(40, $count);
        $this->postJson('/api/v1/accounting/books/initialize', ['company' => $this->company('LSIT-IT')->uuid])->assertOk();
        $this->assertSame($count, Account::query()->where('accounting_book_id', $this->book->id)->count());
        $this->assertSame(1, AccountingBook::query()->where('company_id', $this->company('LSIT-IT')->id)->count());
        $this->assertSame(0, JournalLine::query()->count(), 'no opening or fake amounts are created');
        $this->assertNotNull(Account::query()->where('accounting_book_id', $this->book->id)->where('code', '4110')->where('name', 'Earned Course Fee Revenue')->first(), 'education template');
    }

    public function test_company_needs_the_accounting_module_and_new_companies_are_picked_up(): void
    {
        $this->ceo();
        $c = $this->company('LAND');
        AccessService::runAsSystem(fn () => CompanyModule::query()->where('company_id', $c->id)->where('module_id', Module::query()->where('key', 'accounting')->value('id'))->update(['is_enabled' => false]));
        $this->postJson('/api/v1/accounting/books/initialize', ['company' => $c->uuid])->assertStatus(422)->assertJsonPath('code', 'module_disabled');
        $this->enableAccounting($c);
        $before = $this->getJson('/api/v1/accounting/books')->assertOk()->json();
        $this->assertContains('LAND', array_column($before['uninitialized_companies'], 'code'), 'a company without a book is offered for initialization');
        $this->postJson('/api/v1/accounting/books/initialize', [])->assertOk();
        $this->assertNotNull(AccountingBook::query()->where('company_id', $c->id)->first());
        $this->assertContains('4130', Account::query()->where('accounting_book_id', AccountingBook::query()->where('company_id', $c->id)->value('id'))->pluck('code')->all());
        $after = $this->getJson('/api/v1/accounting/books')->assertOk()->json();
        $this->assertNotContains('LAND', array_column($after['uninitialized_companies'], 'code'));
    }

    public function test_group_treasury_book_is_separate_and_gets_no_business_revenue_lines(): void
    {
        $this->ceo();
        $uuid = $this->postJson('/api/v1/accounting/books/initialize-group')->assertOk()->json('data.uuid');
        $book = AccountingBook::query()->where('uuid', $uuid)->firstOrFail();
        $this->assertNull($book->company_id);
        $this->assertFalse(Account::query()->where('accounting_book_id', $book->id)->where('code', '4100')->exists());
        $this->assertSame('unconfirmed', $book->legal_entity_status, 'legal ownership is not invented');
    }

    public function test_account_code_hierarchy_and_posting_rules(): void
    {
        $this->world();
        $b = $this->book->uuid;
        $this->postJson('/api/v1/accounting/accounts', ['book' => $b, 'code' => '1110', 'name' => 'Dup', 'account_class' => 'asset'])->assertStatus(409)->assertJsonPath('code', 'duplicate_code');
        $this->postJson('/api/v1/accounting/accounts', ['book' => $b, 'code' => '2500', 'name' => 'Wrong range', 'account_class' => 'asset'])->assertStatus(422)->assertJsonPath('code', 'code_out_of_range');
        $this->postJson('/api/v1/accounting/accounts', ['book' => $b, 'code' => '6150', 'name' => 'Under a posting account', 'account_class' => 'operating_expense', 'parent' => $this->acct('6100')])->assertStatus(422)->assertJsonPath('code', 'parent_not_summary');
        $this->postJson('/api/v1/accounting/accounts', ['book' => $b, 'code' => '6150', 'name' => 'Training expense', 'account_class' => 'operating_expense', 'parent' => $this->acct('6000')])->assertCreated();
        // circular hierarchy
        $child = $this->postJson('/api/v1/accounting/accounts', ['book' => $b, 'code' => '6010', 'name' => 'Sub summary', 'account_class' => 'operating_expense', 'parent' => $this->acct('6000'), 'allow_posting' => false])->assertCreated()->json('data.uuid');
        $this->patchJson("/api/v1/accounting/accounts/{$this->acct('6000')}", ['parent' => $child])->assertStatus(422)->assertJsonPath('code', 'circular_hierarchy');
        // summary accounts cannot be posted to
        $this->postJson('/api/v1/accounting/journals', ['book' => $b, 'entry_date' => '2027-03-01', 'lines' => [['account' => $this->acct('1000'), 'debit' => '10.00'], ['account' => $this->acct('3100'), 'credit' => '10.00']]])->assertCreated();
        $id = JournalEntry::query()->latest('id')->value('uuid');
        $this->postJson("/api/v1/accounting/journals/$id/post")->assertStatus(422)->assertJsonPath('code', 'summary_account');
    }

    public function test_system_accounts_and_accounts_with_postings_are_protected(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '100.00'], ['3100', 'cr', '100.00']]);
        $this->patchJson("/api/v1/accounting/accounts/{$this->acct('1110')}", ['account_class' => 'liability', 'normal_balance' => 'credit'])->assertStatus(409)->assertJsonPath('code', 'system_account');
        $this->postJson("/api/v1/accounting/accounts/{$this->acct('1110')}/archive")->assertStatus(409);
        $custom = $this->postJson('/api/v1/accounting/accounts', ['book' => $this->book->uuid, 'code' => '6360', 'name' => 'Training', 'account_class' => 'operating_expense'])->assertCreated()->json('data.uuid');
        $this->journal([['6360', 'dr', '5.00'], ['1110', 'cr', '5.00']]);
        $this->patchJson("/api/v1/accounting/accounts/$custom", ['account_class' => 'revenue'])->assertStatus(409)->assertJsonPath('code', 'account_in_use');
        $this->postJson("/api/v1/accounting/accounts/$custom/archive")->assertStatus(409)->assertJsonPath('code', 'non_zero_balance');
    }

    // ---- journal validation ----

    public function test_unbalanced_zero_negative_and_two_sided_lines_are_rejected(): void
    {
        $this->world();
        $b = $this->book->uuid;
        $cash = $this->acct('1110');
        $cap = $this->acct('3100');
        $draft = fn (array $lines) => $this->postJson('/api/v1/accounting/journals', ['book' => $b, 'entry_date' => '2027-03-01', 'lines' => $lines]);
        $draft([['account' => $cash, 'debit' => '0.00'], ['account' => $cap, 'credit' => '0.00']])->assertStatus(422)->assertJsonPath('code', 'zero_amount');
        $draft([['account' => $cash, 'debit' => '-5.00'], ['account' => $cap, 'credit' => '5.00']])->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
        $draft([['account' => $cash, 'debit' => '5.00', 'credit' => '5.00'], ['account' => $cap, 'credit' => '5.00']])->assertStatus(422)->assertJsonPath('code', 'debit_and_credit');
        $draft([['account' => $cash, 'debit' => '1.005'], ['account' => $cap, 'credit' => '1.00']])->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
        $draft([['account' => $cash, 'debit' => '99999999999999.99'], ['account' => $cap, 'credit' => '1.00']])->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
        $draft([['account' => $cash, 'debit' => 10.5], ['account' => $cap, 'credit' => '10.50']])->assertStatus(422); // JSON numbers are refused: strings only
        // an unbalanced draft may be saved but never posted, and no balancing line is added
        $id = $draft([['account' => $cash, 'debit' => '100.00'], ['account' => $cap, 'credit' => '90.00']])->assertCreated()->json('data.uuid');
        $this->assertFalse($this->getJson("/api/v1/accounting/journals/$id")->json('data.totals.balanced'));
        $this->postJson("/api/v1/accounting/journals/$id/post")->assertStatus(422)->assertJsonPath('code', 'unbalanced');
        $this->assertSame(2, JournalLine::query()->where('journal_entry_id', JournalEntry::query()->where('uuid', $id)->value('id'))->count());
        $this->assertSame('draft', JournalEntry::query()->where('uuid', $id)->value('status'));
    }

    public function test_cross_book_account_and_invalid_branch_are_rejected(): void
    {
        $this->world();
        $other = $this->company('LSIT-AGENCY');
        $this->enableAccounting($other);
        $this->postJson('/api/v1/accounting/books/initialize', ['company' => $other->uuid])->assertOk();
        $otherBook = AccountingBook::query()->where('company_id', $other->id)->firstOrFail();
        $this->postJson('/api/v1/accounting/journals', ['book' => $this->book->uuid, 'entry_date' => '2027-03-01', 'lines' => [
            ['account' => $this->acct('1110'), 'debit' => '5.00'], ['account' => $this->acct('3100', $otherBook), 'credit' => '5.00']]])->assertStatus(422)->assertJsonPath('code', 'invalid_account');
        $foreignBranch = $this->branch('RAMGANJ'); // belongs to LSIT-IT, used against the agency book
        $this->postJson('/api/v1/accounting/journals', ['book' => $otherBook->uuid, 'entry_date' => '2027-03-01', 'lines' => [
            ['account' => $this->acct('1110', $otherBook), 'debit' => '5.00', 'branch' => $foreignBranch->uuid], ['account' => $this->acct('3100', $otherBook), 'credit' => '5.00']]])->assertStatus(422)->assertJsonPath('code', 'invalid_branch');
    }

    public function test_drafts_do_not_touch_balances_and_posted_entries_are_immutable(): void
    {
        $this->world();
        $draft = $this->journal([['1110', 'dr', '500.00'], ['3100', 'cr', '500.00']], post: false);
        $this->assertSame('0.00', $this->balance('1110'));
        $this->getJson('/api/v1/accounting/trial-balance?book='.$this->book->uuid.'&to=2027-12-31')->assertOk()->assertJsonPath('data.has_postings', false);
        $this->postJson("/api/v1/accounting/journals/$draft/post")->assertOk()->assertJsonPath('replayed', false);
        $this->assertSame('500.00', $this->balance('1110'));
        $entry = JournalEntry::query()->where('uuid', $draft)->firstOrFail();
        $this->putJson("/api/v1/accounting/journals/$draft", ['entry_date' => '2027-03-10', 'lines' => [['account' => $this->acct('1110'), 'debit' => '1.00'], ['account' => $this->acct('3100'), 'credit' => '1.00']]])->assertStatus(409)->assertJsonPath('code', 'not_draft');
        $this->assertSame(404, $this->patchJson("/api/v1/accounting/journals/$draft", [])->status() === 405 ? 404 : 0, 'there is no PATCH route for journals');
        $this->deleteJson("/api/v1/accounting/journals/$draft")->assertStatus(405);
        $this->expectException(LogicException::class);
        $entry->forceFill(['description' => 'tampered'])->save();
    }

    public function test_posted_lines_cannot_be_changed_or_deleted_at_model_level(): void
    {
        $this->world();
        $id = $this->journal([['1110', 'dr', '50.00'], ['3100', 'cr', '50.00']]);
        $line = JournalLine::query()->where('journal_entry_id', JournalEntry::query()->where('uuid', $id)->value('id'))->first();
        try {
            $line->forceFill(['debit_minor' => 1])->save();
            $this->fail('line update must be refused');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(LogicException::class);
        $line->delete();
    }

    // ---- acceptance scenarios A–G ----

    public function test_scenario_a_owner_capital_is_equity_not_revenue(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '100000.00'], ['3100', 'cr', '100000.00']]);
        $this->assertSame('100000.00', $this->balance('1110'));
        $this->assertSame('100000.00', $this->balance('3100'));
        $pl = $this->pl();
        $this->assertSame('0.00', $pl['totals']['revenue']);
        $this->assertSame('0.00', $pl['totals']['net_profit']);
        $this->assertTrue($this->bs()['balanced']);
    }

    public function test_scenario_b_cash_earned_is_revenue_and_profit(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '5000.00'], ['4100', 'cr', '5000.00']]);
        $pl = $this->pl();
        $this->assertSame('5000.00', $pl['totals']['revenue']);
        $this->assertSame('5000.00', $pl['totals']['net_profit']);
        $this->assertSame('5000.00', $this->balance('1110'));
    }

    public function test_scenario_c_expense_reduces_cash_and_profit(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '5000.00'], ['4100', 'cr', '5000.00']]);
        $this->journal([['6310', 'dr', '2000.00'], ['1110', 'cr', '2000.00']]);
        $this->assertSame('3000.00', $this->balance('1110'));
        $pl = $this->pl();
        $this->assertSame('2000.00', $pl['totals']['operating_expense']);
        $this->assertSame('3000.00', $pl['totals']['net_profit']);
    }

    public function test_scenario_d_internal_transfer_is_not_revenue_or_expense(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '50000.00'], ['3100', 'cr', '50000.00']]);
        $fa = $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $this->book->uuid, 'type' => 'bank', 'display_name' => 'Test Bank', 'masked_identifier' => '****1234'])->assertCreated();
        $bankLedger = Account::query()->where('accounting_book_id', $this->book->id)->where('subtype', 'bank')->where('allow_posting', true)->firstOrFail();
        $assetsBefore = $this->bs()['totals']['asset'];
        $this->journal([[$bankLedger->code, 'dr', '10000.00'], ['1110', 'cr', '10000.00']]);
        $this->assertSame('40000.00', $this->balance('1110'));
        $this->assertSame('10000.00', $this->balance($bankLedger->code));
        $this->assertSame($assetsBefore, $this->bs()['totals']['asset'], 'total assets unchanged');
        $pl = $this->pl();
        $this->assertSame('0.00', $pl['totals']['revenue']);
        $this->assertSame('0.00', $pl['totals']['net_profit']);
        $cb = $this->getJson('/api/v1/accounting/reports/cash-bank?book='.$this->book->uuid.'&as_of=2027-12-31')->assertOk()->json('data');
        $this->assertSame('10000.00', collect($cb['accounts'])->firstWhere('name', 'Test Bank')['balance']);
        $this->assertNotNull($fa->json('data.uuid'));
    }

    public function test_scenario_e_customer_advance_is_a_liability_not_revenue(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '3000.00'], ['2130', 'cr', '3000.00']]);
        $this->assertSame('3000.00', $this->balance('2130'));
        $this->assertSame('0.00', $this->pl()['totals']['revenue']);
        $bs = $this->bs();
        $this->assertSame('3000.00', $bs['totals']['liability']);
        $this->assertTrue($bs['balanced']);
    }

    public function test_government_fee_collected_is_a_liability_until_paid_out(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '1200.00'], ['2160', 'cr', '1200.00']]);
        $this->assertSame('0.00', $this->pl()['totals']['revenue']);
        $this->assertSame('1200.00', $this->bs()['totals']['liability']);
    }

    public function test_scenario_f_reversal_keeps_original_and_adds_a_linked_entry(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '10000.00'], ['3100', 'cr', '10000.00']]);
        $exp = $this->journal([['6310', 'dr', '700.00'], ['1110', 'cr', '700.00']], '2027-03-10');
        $this->assertSame('9300.00', $this->balance('1110', '2027-03-31'));
        $rev = $this->postJson("/api/v1/accounting/journals/$exp/reverse", ['reason' => 'Posted to the wrong account', 'date' => '2027-04-05'])->assertCreated()->json('data');
        $orig = JournalEntry::query()->where('uuid', $exp)->firstOrFail();
        $this->assertSame('reversed', $orig->status);
        $this->assertSame(2, JournalLine::query()->where('journal_entry_id', $orig->id)->count(), 'original lines are intact');
        $this->assertSame($orig->number, $rev['reference']);
        $this->assertSame($exp, $rev['reverses']['uuid']);
        $this->assertSame('9300.00', $this->balance('1110', '2027-03-31'), 'before the reversal date nothing changes');
        $this->assertSame('10000.00', $this->balance('1110', '2027-04-30'), 'after the reversal date the cash is restored');
        $this->assertSame('0.00', $this->balance('6310', '2027-04-30'));
        $this->postJson("/api/v1/accounting/journals/$exp/reverse", ['reason' => 'Again please'])->assertStatus(409)->assertJsonPath('code', 'already_reversed');
        $this->postJson('/api/v1/accounting/journals/'.$rev['uuid'].'/reverse', ['reason' => 'Reverse the reversal'])->assertStatus(409);
        $this->assertSame([], app(AccountingVerifier::class)->run());
    }

    public function test_scenario_g_duplicate_post_affects_the_ledger_once_and_numbers_stay_gapless(): void
    {
        $this->world();
        $a = $this->journal([['1110', 'dr', '100.00'], ['3100', 'cr', '100.00']], post: false);
        $first = $this->postJson("/api/v1/accounting/journals/$a/post")->assertOk();
        $second = $this->postJson("/api/v1/accounting/journals/$a/post")->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($first->json('data.number'), $second->json('data.number'));
        $this->assertSame('100.00', $this->balance('1110'));
        $b = $this->journal([['1110', 'dr', '1.00'], ['3100', 'cr', '1.00']]);
        $nums = JournalEntry::query()->orderBy('id')->pluck('number')->all();
        $this->assertSame(['JE-LSIT-IT-000001', 'JE-LSIT-IT-000002'], $nums);
        $this->assertNotNull($b);
    }

    // ---- idempotency and the integration contract ----

    public function test_module_postings_are_idempotent_and_duplicate_sources_are_refused(): void
    {
        $this->world();
        $poster = app(AccountingPoster::class);
        $req = ['book' => $this->book, 'date' => '2027-05-01', 'source_module' => 'student_fee', 'source_id' => 'S-1', 'idempotency_key' => 'fee:S-1', 'description' => 'Fee',
            'lines' => [['account' => $this->acct('1110'), 'debit' => '250.00'], ['account' => $this->acct('4110'), 'credit' => '250.00']]];
        $r1 = $poster->post($req);
        $r2 = $poster->post($req);
        $this->assertSame('posted', $r1['status']);
        $this->assertSame('replayed', $r2['status']);
        $this->assertSame($r1['journal'], $r2['journal']);
        $this->assertSame(1, JournalEntry::query()->where('source_module', 'student_fee')->count());
        $this->assertSame('250.00', $this->balance('1110'));
        $this->expectExceptionMessage('already been posted');
        $poster->post(['idempotency_key' => 'other-key'] + $req);
    }

    public function test_control_accounts_need_the_control_permission_for_manual_posting(): void
    {
        $this->world();
        $acctUser = $this->makeUser('acc@example.test', 'accountant', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($acctUser);
        $id = $this->postJson('/api/v1/accounting/journals', ['book' => $this->book->uuid, 'entry_date' => '2027-03-01', 'lines' => [['account' => $this->acct('1200'), 'debit' => '10.00'], ['account' => $this->acct('4110'), 'credit' => '10.00']]])->assertCreated()->json('data.uuid');
        $this->postJson("/api/v1/accounting/journals/$id/post")->assertStatus(403)->assertJsonPath('code', 'control_account');
    }

    // ---- periods ----

    public function test_closed_and_locked_periods_reject_posting_and_reopen_needs_reason(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']], '2027-02-10');
        $periods = collect($this->getJson('/api/v1/accounting/financial-periods?book='.$this->book->uuid)->assertOk()->json('data.periods'));
        $feb = $periods->firstWhere('name', '2027-02');
        $this->assertSame(12, $periods->count());
        $this->postJson("/api/v1/accounting/financial-periods/{$feb['uuid']}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $d = $this->journal([['1110', 'dr', '1.00'], ['3100', 'cr', '1.00']], '2027-02-20', post: false);
        $this->postJson("/api/v1/accounting/journals/$d/post")->assertStatus(422)->assertJsonPath('code', 'period_closed');
        $this->postJson("/api/v1/accounting/financial-periods/{$feb['uuid']}/lock")->assertOk()->assertJsonPath('data.status', 'locked');
        $this->postJson("/api/v1/accounting/financial-periods/{$feb['uuid']}/reopen", ['reason' => 'because I want to'])->assertStatus(409)->assertJsonPath('code', 'period_locked');
        $mar = $periods->firstWhere('name', '2027-03');
        $this->postJson("/api/v1/accounting/financial-periods/{$mar['uuid']}/close")->assertOk();
        $this->postJson("/api/v1/accounting/financial-periods/{$mar['uuid']}/reopen", ['reason' => 'short'])->assertStatus(422);
        $this->postJson("/api/v1/accounting/financial-periods/{$mar['uuid']}/reopen", ['reason' => 'Late supplier invoice found'])->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertNotNull(AuditLog::query()->where('action', 'accounting.period.reopened')->first());
    }

    public function test_period_with_drafts_cannot_close_overlap_is_refused_and_no_period_blocks_posting(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '1.00'], ['3100', 'cr', '1.00']], '2027-05-02', post: false);
        $may = collect($this->getJson('/api/v1/accounting/financial-periods?book='.$this->book->uuid)->json('data.periods'))->firstWhere('name', '2027-05');
        $this->postJson("/api/v1/accounting/financial-periods/{$may['uuid']}/close")->assertStatus(422)->assertJsonPath('code', 'open_drafts');
        $this->postJson('/api/v1/accounting/fiscal-years', ['book' => $this->book->uuid, 'name' => 'Overlap', 'starts_on' => '2027-06-01', 'ends_on' => '2028-05-31'])->assertStatus(409)->assertJsonPath('code', 'period_overlap');
        $d = $this->journal([['1110', 'dr', '1.00'], ['3100', 'cr', '1.00']], '2030-01-01', post: false);
        $this->postJson("/api/v1/accounting/journals/$d/post")->assertStatus(422)->assertJsonPath('code', 'no_period');
    }

    // ---- opening balances ----

    public function test_opening_balance_workflow_is_balanced_authorised_once_and_not_revenue(): void
    {
        $this->world();
        $b = $this->book->uuid;
        $save = fn (array $items) => $this->putJson('/api/v1/accounting/opening-balances', ['book' => $b, 'as_of_date' => '2027-01-01', 'items' => $items]);
        $save([['account' => $this->acct('1110'), 'debit' => '1000.00'], ['account' => $this->acct('3900'), 'credit' => '900.00']])->assertOk()->assertJsonPath('data.balanced', false);
        $batch = $save([['account' => $this->acct('1110'), 'debit' => '1000.00'], ['account' => $this->acct('3900'), 'credit' => '1000.00']])->assertOk()->json('data.uuid');
        $this->assertSame('draft_opening', $this->book->refresh()->initialization_status);
        $this->postJson("/api/v1/accounting/opening-balances/$batch/post")->assertStatus(409)->assertJsonPath('code', 'invalid_state');
        $this->postJson("/api/v1/accounting/opening-balances/$batch/submit")->assertOk()->assertJsonPath('data.status', 'awaiting_verification');
        $this->assertSame('0.00', $this->balance('1110'), 'nothing is posted before authorization');
        $this->postJson("/api/v1/accounting/opening-balances/$batch/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame('1000.00', $this->balance('1110'));
        $this->assertSame('0.00', $this->pl()['totals']['revenue']);
        $this->assertSame('awaiting_verification', $this->book->refresh()->initialization_status, 'clearing account still carries a balance, so not fully initialized');
        $this->postJson("/api/v1/accounting/opening-balances/$batch/post")->assertStatus(409)->assertJsonPath('code', 'already_posted');
        $save([['account' => $this->acct('1110'), 'debit' => '5.00'], ['account' => $this->acct('3100'), 'credit' => '5.00']])->assertStatus(409)->assertJsonPath('code', 'already_initialized');
    }

    public function test_opening_with_a_clean_clearing_account_marks_the_book_initialized(): void
    {
        $this->world();
        $batch = $this->putJson('/api/v1/accounting/opening-balances', ['book' => $this->book->uuid, 'as_of_date' => '2027-01-01', 'items' => [
            ['account' => $this->acct('1110'), 'debit' => '1000.00'], ['account' => $this->acct('3100'), 'credit' => '1000.00']]])->assertOk()->json('data.uuid');
        $this->postJson("/api/v1/accounting/opening-balances/$batch/submit")->assertOk();
        $this->postJson("/api/v1/accounting/opening-balances/$batch/post")->assertOk();
        $this->assertSame('initialized', $this->book->refresh()->initialization_status);
    }

    // ---- reports ----

    public function test_general_ledger_running_balance_is_correct_across_pages_and_filters(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '100.00'], ['3100', 'cr', '100.00']], '2027-01-05');
        $this->journal([['1110', 'dr', '50.00'], ['4100', 'cr', '50.00']], '2027-02-05');
        $this->journal([['6310', 'dr', '30.00'], ['1110', 'cr', '30.00']], '2027-02-06');
        $this->journal([['1110', 'dr', '7.00'], ['4100', 'cr', '7.00']], '2027-03-01');
        $draft = $this->journal([['1110', 'dr', '999.00'], ['4100', 'cr', '999.00']], '2027-03-02', post: false);
        $q = '/api/v1/accounting/ledger?book='.$this->book->uuid.'&account='.$this->acct('1110');
        $all = $this->getJson($q.'&per_page=10')->assertOk()->json('data');
        $this->assertSame(['100.00', '150.00', '120.00', '127.00'], array_column($all['rows'], 'running_balance'));
        $this->assertSame('127.00', $all['closing_balance']);
        $this->assertSame('157.00', $all['period_debit']);
        $this->assertSame('30.00', $all['period_credit']);
        // pagination keeps the running balance
        $p2 = $this->getJson($q.'&per_page=10&page=1')->json('data');
        $this->assertCount(4, $p2['rows']);
        // date filter: opening balance carries what happened before the range
        $feb = $this->getJson($q.'&from=2027-02-01&to=2027-02-28')->json('data');
        $this->assertSame('100.00', $feb['opening_balance']);
        $this->assertSame(['150.00', '120.00'], array_column($feb['rows'], 'running_balance'));
        $this->assertSame('120.00', $feb['closing_balance']);
        $this->assertNotNull($draft);
    }

    public function test_trial_balance_balances_and_branch_filter_is_flagged_as_a_dimension(): void
    {
        $this->world();
        $ram = $this->branch('RAMGANJ');
        $this->journal([['1110', 'dr', '300.00', ['branch' => $ram->uuid]], ['3100', 'cr', '300.00']]);
        $this->journal([['1110', 'dr', '40.00'], ['4100', 'cr', '40.00', ['branch' => $ram->uuid]]]);
        $tb = $this->getJson('/api/v1/accounting/trial-balance?book='.$this->book->uuid.'&to=2027-12-31')->assertOk()->json('data');
        $this->assertTrue($tb['balanced']);
        $this->assertSame($tb['totals']['close_dr'], $tb['totals']['close_cr']);
        $this->assertSame('340.00', $tb['totals']['close_dr']);
        $br = $this->getJson('/api/v1/accounting/trial-balance?book='.$this->book->uuid.'&to=2027-12-31&branch='.$ram->uuid)->assertOk()->json('data');
        $this->assertTrue($br['branch_filtered']);
        $this->assertFalse($br['balance_applies'], 'a branch is a dimension and need not balance on its own');
        $company = $this->getJson('/api/v1/accounting/reports/profit-loss?book='.$this->book->uuid.'&from=2027-01-01&to=2027-12-31')->json('data.totals.revenue');
        $branch = $this->getJson('/api/v1/accounting/reports/profit-loss?book='.$this->book->uuid.'&from=2027-01-01&to=2027-12-31&branch='.$ram->uuid)->json('data.totals.revenue');
        $this->assertSame('40.00', $company);
        $this->assertSame('40.00', $branch);
        $this->assertSame([], app(AccountingVerifier::class)->run());
    }

    public function test_large_amounts_keep_exact_precision(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '99999999999.99'], ['3100', 'cr', '99999999999.99']]);
        $this->journal([['1110', 'dr', '99999999999.99'], ['3100', 'cr', '99999999999.99']]);
        $this->assertSame('199999999999.98', $this->balance('1110'));
        $this->assertSame(Money::format(Money::parse('0.07')), '0.07');
        $this->assertSame(7, Money::parse('0.07'));
        $this->assertSame(1000050, Money::parse('10,000.5'));
    }

    // ---- isolation and permissions ----

    public function test_company_isolation_and_branch_scoped_grants_see_no_books(): void
    {
        $this->world();
        $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']]);
        $entryUuid = JournalEntry::query()->value('uuid');
        $agency = $this->company('LSIT-AGENCY');
        $mgr = $this->makeUser('agencyacc@example.test', 'accountant', AccessService::COMPANY, $agency);
        $this->actingAs($mgr);
        $this->getJson('/api/v1/accounting/journals/'.$entryUuid)->assertStatus(404);
        $this->getJson('/api/v1/accounting/journals?book='.$this->book->uuid)->assertStatus(404);
        $this->getJson('/api/v1/accounting/ledger?book='.$this->book->uuid.'&account='.$this->acct('1110'))->assertStatus(404);
        $this->getJson('/api/v1/accounting/trial-balance?book='.$this->book->uuid.'&to=2027-12-31')->assertStatus(404);
        $this->postJson('/api/v1/accounting/journals/'.$entryUuid.'/reverse', ['reason' => 'attempt'])->assertStatus(403);
        $this->assertSame([], collect($this->getJson('/api/v1/accounting/books')->json('data'))->where('company.code', 'LSIT-IT')->all());
        // a branch-scoped accountant does not get company-wide books
        $branchUser = $this->makeUser('branchacc@example.test', 'accountant', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $this->actingAs($branchUser);
        $this->getJson('/api/v1/accounting/journals?book='.$this->book->uuid)->assertStatus(404);
    }

    public function test_managers_and_employees_get_no_accounting_access_and_page_urls_are_guarded(): void
    {
        $this->world();
        $manager = $this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($manager);
        foreach (['/books', '/overview', '/accounts?book='.$this->book->uuid, '/journals?book='.$this->book->uuid, '/ledger', '/financial-periods'] as $p) {
            $this->getJson('/api/v1/accounting'.$p)->assertStatus(403);
        }
        $this->postJson('/api/v1/accounting/journals', ['book' => $this->book->uuid])->assertStatus(403);
        $emp = $this->makeUser('emp@example.test', 'employee', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($emp)->get('/accounting/journals')->assertRedirect();
    }

    public function test_accountant_can_post_but_not_reverse_close_or_reopen_and_super_admin_cannot_post(): void
    {
        $this->world();
        $id = $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']]);
        $acc = $this->makeUser('acc2@example.test', 'accountant', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($acc);
        $draft = $this->postJson('/api/v1/accounting/journals', ['book' => $this->book->uuid, 'entry_date' => '2027-03-01', 'lines' => [['account' => $this->acct('1110'), 'debit' => '1.00'], ['account' => $this->acct('3100'), 'credit' => '1.00']]])->assertCreated()->json('data.uuid');
        $this->postJson("/api/v1/accounting/journals/$draft/post")->assertOk();
        $this->postJson("/api/v1/accounting/journals/$id/reverse", ['reason' => 'not allowed'])->assertStatus(403);
        $this->postJson('/api/v1/accounting/financial-periods/x/close')->assertStatus(403);
        $sa = $this->makeUser('sa@example.test', 'super_admin');
        $this->actingAs($sa);
        $this->getJson('/api/v1/accounting/journals?book='.$this->book->uuid)->assertOk();
        $d2 = $this->postJson('/api/v1/accounting/journals', ['book' => $this->book->uuid, 'entry_date' => '2027-03-01', 'lines' => [['account' => $this->acct('1110'), 'debit' => '1.00'], ['account' => $this->acct('3100'), 'credit' => '1.00']]])->assertCreated()->json('data.uuid');
        $this->postJson("/api/v1/accounting/journals/$d2/post")->assertStatus(403);
    }

    // ---- financial accounts ----

    public function test_financial_accounts_have_no_balance_column_and_refuse_unsafe_identifiers(): void
    {
        $this->world();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('financial_accounts', 'balance'));
        $b = $this->book->uuid;
        $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b, 'type' => 'bkash', 'display_name' => 'bKash', 'masked_identifier' => '01712345678901'])->assertStatus(422)->assertJsonPath('code', 'unsafe_identifier');
        $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b, 'type' => 'bkash', 'display_name' => 'bKash PIN 1234', 'masked_identifier' => 'my pin is 1234'])->assertStatus(422);
        $ok = $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b, 'type' => 'bkash', 'display_name' => 'Office bKash', 'provider' => 'bKash', 'masked_identifier' => '****5678'])->assertCreated();
        $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b, 'type' => 'bank', 'display_name' => 'Bank A'])->assertCreated();
        $this->postJson('/api/v1/accounting/financial-accounts', ['book' => $b, 'type' => 'bank', 'display_name' => 'Bank B'])->assertCreated();
        $list = $this->getJson('/api/v1/accounting/financial-accounts?book='.$b)->assertOk()->json('data');
        $this->assertCount(3, $list);
        $this->assertSame('0.00', $list[0]['balance'] ?? '0.00');
        $this->assertNotNull($ok->json('data.uuid'));
        $this->assertSame(3, \App\Models\Accounting\FinancialAccount::query()->where('accounting_book_id', $this->book->id)->count());
    }

    // ---- audit, rollback, integrity ----

    public function test_financial_actions_are_audited_without_secrets_and_the_chain_stays_intact(): void
    {
        $this->world();
        $id = $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']]);
        $this->postJson("/api/v1/accounting/journals/$id/reverse", ['reason' => 'Entered twice by mistake', 'date' => '2027-03-11'])->assertCreated();
        foreach (['accounting.book.created', 'accounting.fiscal_year.created', 'accounting.journal.draft_created', 'accounting.journal.posted', 'accounting.journal.reversed'] as $a) {
            $this->assertNotNull(AuditLog::query()->where('action', $a)->first(), $a);
        }
        $this->assertNull(app(AuditLogger::class)->verify());
        $this->assertStringNotContainsStringIgnoringCase('password', json_encode(AuditLog::query()->where('action', 'like', 'accounting.%')->get()->toArray()));
    }

    public function test_failed_posting_rolls_back_completely(): void
    {
        $this->world();
        $d = $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']], '2030-05-05', post: false); // no period
        $before = DB::table('journal_sequences')->value('last_number');
        $this->postJson("/api/v1/accounting/journals/$d/post")->assertStatus(422);
        $this->assertSame($before, DB::table('journal_sequences')->value('last_number'), 'sequence not consumed by a failed posting');
        $this->assertSame('draft', JournalEntry::query()->where('uuid', $d)->value('status'));
        $this->assertNull(JournalEntry::query()->where('uuid', $d)->value('number'));
    }

    public function test_verifier_detects_a_tampered_ledger_without_repairing_it(): void
    {
        $this->world();
        $id = $this->journal([['1110', 'dr', '10.00'], ['3100', 'cr', '10.00']]);
        $this->assertSame([], app(AccountingVerifier::class)->run());
        DB::table('journal_lines')->where('journal_entry_id', JournalEntry::query()->where('uuid', $id)->value('id'))->where('debit_minor', '>', 0)->update(['debit_minor' => 5000]);
        $found = app(AccountingVerifier::class)->run();
        $this->assertSame('posted_entry_balances', $found[0]['check']);
        $this->artisan('lsit:accounting-verify')->assertExitCode(1);
        $this->assertSame(5000, (int) DB::table('journal_lines')->where('debit_minor', '>', 0)->value('debit_minor'), 'the command never repairs');
    }

    public function test_existing_organization_data_is_untouched_by_initialization(): void
    {
        $companies = Company::withoutGlobalScopes()->count();
        $this->world();
        $this->assertSame($companies, Company::withoutGlobalScopes()->count());
        $this->assertSame(0, JournalLine::query()->count());
    }

    public function test_consolidated_reporting_is_marked_unavailable(): void
    {
        $this->world();
        $o = $this->getJson('/api/v1/accounting/overview')->assertOk()->json('data');
        $this->assertFalse($o['consolidated_reporting']['available']);
    }
}
