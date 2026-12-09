<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\SimpleAccount;
use App\Models\SimpleEntry;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 06 step 1: parties, invoices, customer payments, advances, receivables. Built on Simple Accounts (cash basis). */
class BillingTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/finance';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function acc(string $code): SimpleAccount
    {
        return SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company($code)->id, 'name' => 'Cash in Hand'])->firstOrFail();
    }

    private function party(string $code = 'LSIT-AGENCY', string $name = 'Rahim Traders', array $extra = []): string
    {
        return $this->postJson(self::API.'/parties', $extra + ['company' => $this->company($code)->uuid, 'name' => $name, 'phone' => '01711000000'])->assertCreated()->json('data.id');
    }

    private function invoice(string $partyId, string $price = '20000', array $extra = [], string $code = 'LSIT-AGENCY')
    {
        return $this->postJson(self::API.'/invoices', $extra + ['company' => $this->company($code)->uuid, 'party' => $partyId, 'invoice_date' => '2026-01-10', 'due_date' => '2026-02-10',
            'items' => [['description' => 'Website', 'quantity' => '1', 'unit_price' => $price]]]);
    }

    private function issued(string $partyId, string $price = '20000', string $code = 'LSIT-AGENCY'): string
    {
        $id = $this->invoice($partyId, $price, [], $code)->assertCreated()->json('data.id');
        $this->postJson(self::API."/invoices/$id/issue")->assertOk()->assertJsonPath('data.status', 'issued');

        return $id;
    }

    private function pay(string $partyId, string $amount, array $allocs = [], array $extra = [], string $code = 'LSIT-AGENCY')
    {
        return $this->postJson(self::API.'/payments', $extra + ['company' => $this->company($code)->uuid, 'party' => $partyId, 'received_on' => '2026-01-15', 'amount' => $amount, 'account_id' => $this->acc($code)->uuid, 'payment_method' => 'cash', 'allocations' => $allocs]);
    }

    private function inv(string $id): array
    {
        return $this->getJson(self::API."/invoices/$id")->assertOk()->json('data');
    }

    private function sum(): array
    {
        return $this->getJson('/api/v1/simple-accounts/summary?range=all_time')->assertOk()->json('amounts');
    }

    private function balance(string $code): string
    {
        return collect($this->getJson(self::API.'/dashboard')->json('data.balances'))->firstWhere('id', $this->acc($code)->uuid)['balance'];
    }

    public function test_party_is_company_scoped_with_unique_codes_and_duplicate_detection(): void
    {
        $a = $this->party();
        $this->postJson(self::API.'/parties', ['company' => $this->company('LSIT-AGENCY')->uuid, 'name' => 'rahim traders'])->assertStatus(409)->assertJsonPath('code', 'duplicate_party');
        $this->postJson(self::API.'/parties', ['company' => $this->company('LSIT-AGENCY')->uuid, 'name' => 'Another', 'phone' => '01711000000'])->assertStatus(409);
        $this->party('LSIT-AGENCY', 'rahim traders', ['force' => true]);
        $this->party('WFA', 'Rahim Traders'); // same name in another company is fine
        $codes = $this->getJson(self::API.'/parties?company='.$this->company('LSIT-AGENCY')->uuid)->json('data.*.code');
        $this->assertSame(count($codes), count(array_unique($codes)));
        $this->postJson(self::API."/parties/$a/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->invoice($a)->assertStatus(422); // archived customer cannot be invoiced
    }

    public function test_invoice_totals_are_exact_integers_and_validated_on_the_server(): void
    {
        $p = $this->party();
        $r = $this->invoice($p, '0.10', ['discount' => '0.05', 'items' => [['description' => 'A', 'quantity' => '3', 'unit_price' => '0.10'], ['description' => 'B', 'quantity' => '1.5', 'unit_price' => '33.33', 'discount' => '0.01']]])->assertCreated();
        $this->assertSame('50.24', $r->json('data.total')); // 0.30 + (49.995->50.00 -0.01 = 49.99) = 50.29, minus 0.05 discount
        $this->assertSame('0.30', $r->json('data.items.0.line_total'));
        $this->invoice($p, '10', ['discount' => '99'])->assertStatus(422)->assertJsonPath('code', 'discount_too_large');
        $this->invoice($p, 'abc')->assertStatus(422);
        $this->invoice($p, '10', ['items' => [['description' => 'x', 'quantity' => '-1', 'unit_price' => '5']]])->assertStatus(422);
        $this->invoice($p, '10', ['due_date' => '2026-01-01'])->assertStatus(422)->assertJsonPath('code', 'due_before_invoice');
    }

    public function test_draft_does_not_touch_the_books_and_issue_creates_numbered_receivable(): void
    {
        $p = $this->party();
        $id = $this->invoice($p)->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.accounting', 'unposted')->json('data.id');
        $this->assertNull($this->inv($id)['number']);
        $this->assertSame('0.00', $this->sum()['billed']);
        $this->postJson(self::API."/invoices/$id/issue")->assertOk();
        $d = $this->inv($id);
        $this->assertMatchesRegularExpression('/^INV-\d{2}-000001$/', $d['number']);
        $this->assertSame('posted', $d['accounting']);
        $this->assertSame('unpaid', $d['payment_status']);
        $s = $this->sum();
        $this->assertSame('20000.00', $s['billed']);
        $this->assertSame('0.00', $s['collected']); // cash basis: nothing collected yet, so no income yet
        $this->assertSame('20000.00', $s['dues']);
        $this->postJson(self::API."/invoices/$id/issue")->assertStatus(409);
        $this->putJson(self::API."/invoices/$id", ['party' => $p, 'invoice_date' => '2026-01-10', 'items' => [['description' => 'x', 'unit_price' => '1']]])->assertStatus(409)->assertJsonPath('code', 'not_draft');
    }

    public function test_numbers_are_unique_and_sequential_per_company(): void
    {
        $p = $this->party();
        $n = [$this->inv($this->issued($p))['number'], $this->inv($this->issued($p))['number']];
        $this->assertSame(['000001', '000002'], array_map(fn ($x) => substr($x, -6), $n));
        $pw = $this->party('WFA');
        $this->assertSame('000001', substr($this->inv($this->issued($pw, '100', 'WFA'))['number'], -6)); // separate sequence per company
        $this->assertSame(3, Invoice::withoutGlobalScopes()->count());
    }

    public function test_scenarios_partial_then_final_payment_without_recounting_income(): void
    {
        $p = $this->party();
        $id = $this->issued($p);
        $this->pay($p, '8000', [['invoice' => $id, 'amount' => '8000']])->assertCreated();
        $d = $this->inv($id);
        $this->assertSame(['partial', '12000.00', '8000.00'], [$d['payment_status'], $d['outstanding'], $d['paid']]);
        $this->assertSame('8000.00', $this->sum()['collected']);
        $this->assertSame('8000.00', $this->balance('LSIT-AGENCY'));
        $this->pay($p, '12000', [['invoice' => $id, 'amount' => '12000']])->assertCreated();
        $d = $this->inv($id);
        $this->assertSame(['paid', '0.00'], [$d['payment_status'], $d['outstanding']]);
        $s = $this->sum();
        $this->assertSame(['20000.00', '20000.00', '0.00'], [$s['billed'], $s['collected'], $s['dues']]);
        $this->assertSame('20000.00', $this->balance('LSIT-AGENCY'));
        $this->assertCount(2, $d['payments']);
    }

    public function test_one_payment_across_invoices_and_over_allocation_is_refused(): void
    {
        $p = $this->party();
        $a = $this->issued($p, '5000');
        $b = $this->issued($p, '3000');
        $this->pay($p, '9000', [['invoice' => $a, 'amount' => '5000'], ['invoice' => $b, 'amount' => '3000']])->assertStatus(422)->assertJsonPath('code', 'unallocated_remainder');
        $this->pay($p, '7000', [['invoice' => $a, 'amount' => '5000'], ['invoice' => $b, 'amount' => '3000']])->assertStatus(422)->assertJsonPath('code', 'over_allocated');
        $this->pay($p, '8000', [['invoice' => $a, 'amount' => '6000'], ['invoice' => $b, 'amount' => '2000']])->assertStatus(422)->assertJsonPath('code', 'over_due');
        $this->assertSame('0.00', $this->sum()['collected']); // nothing partially committed
        $this->pay($p, '8000', [['invoice' => $a, 'amount' => '5000'], ['invoice' => $b, 'amount' => '3000']])->assertCreated();
        $this->assertSame('0.00', $this->sum()['dues']);
        $this->pay($p, '100', [['invoice' => $a, 'amount' => '50'], ['invoice' => $a, 'amount' => '50']])->assertStatus(422)->assertJsonPath('code', 'duplicate_allocation');
    }

    public function test_cross_customer_and_cross_company_allocation_is_refused(): void
    {
        $p1 = $this->party('LSIT-AGENCY', 'One');
        $p2 = $this->party('LSIT-AGENCY', 'Two', ['phone' => '01800000000']);
        $inv = $this->issued($p1);
        $this->pay($p2, '100', [['invoice' => $inv, 'amount' => '100']])->assertStatus(422)->assertJsonPath('code', 'invalid_invoice');
        $this->pay($p1, '100', [['invoice' => $inv, 'amount' => '100']], [], 'WFA')->assertStatus(422);
        $this->postJson(self::API.'/payments', ['company' => $this->company('LSIT-AGENCY')->uuid, 'party' => $p1, 'received_on' => '2026-01-15', 'amount' => '100', 'account_id' => $this->acc('WFA')->uuid, 'allocations' => [['invoice' => $inv, 'amount' => '100']]])->assertStatus(422)->assertJsonPath('code', 'invalid_account');
    }

    public function test_customer_advance_is_not_income_until_applied_and_account_balance_counts_it_once(): void
    {
        $p = $this->party();
        $r = $this->pay($p, '5000', [], ['keep_advance' => true])->assertCreated();
        $rid = $r->json('data.id');
        $this->assertSame('5000.00', $r->json('data.advance_available'));
        $s = $this->sum();
        $this->assertSame('0.00', $s['collected']); // not earned
        $this->assertSame('5000.00', $this->balance('LSIT-AGENCY')); // but the cash is in the account
        $inv = $this->issued($p, '3000');
        $this->postJson(self::API."/payments/$rid/apply-advance", ['invoice' => $inv, 'amount' => '4000'])->assertStatus(422)->assertJsonPath('code', 'over_due');
        $this->postJson(self::API."/payments/$rid/apply-advance", ['invoice' => $inv, 'amount' => '3000'])->assertOk()->assertJsonPath('data.advance_available', '2000.00');
        $this->assertSame('paid', $this->inv($inv)['payment_status']);
        $this->assertSame('3000.00', $this->sum()['collected']); // now earned
        $this->assertSame('5000.00', $this->balance('LSIT-AGENCY')); // no second cash receipt
        $this->postJson(self::API."/payments/$rid/apply-advance", ['invoice' => $inv, 'amount' => '1'])->assertStatus(422);
        $this->assertSame('2000.00', $this->getJson(self::API."/parties/$p")->json('data.balances.advance'));
    }

    public function test_duplicate_payment_request_has_one_financial_effect(): void
    {
        $p = $this->party();
        $id = $this->issued($p);
        $body = ['idempotency_key' => 'pay-1'];
        $first = $this->pay($p, '1000', [['invoice' => $id, 'amount' => '1000']], $body)->assertCreated();
        $second = $this->pay($p, '1000', [['invoice' => $id, 'amount' => '1000']], $body)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame($first->json('data.number'), $second->json('data.number'));
        $this->assertSame('1000.00', $this->sum()['collected']);
    }

    public function test_receivables_aging_uses_real_due_dates(): void
    {
        $p = $this->party();
        $this->issued($p, '1000'); // due 2026-02-10
        $nodue = $this->postJson(self::API.'/invoices', ['company' => $this->company('LSIT-AGENCY')->uuid, 'party' => $p, 'invoice_date' => '2026-01-10', 'items' => [['description' => 'x', 'unit_price' => '500']]])->json('data.id');
        $this->postJson(self::API."/invoices/$nodue/issue")->assertOk();
        $r = $this->getJson(self::API.'/receivables?as_of=2026-03-15')->assertOk()->json('data'); // 33 days past 2026-02-10
        $this->assertSame(['1500.00', '1000.00'], [$r['total_outstanding'], $r['overdue']]);
        $this->assertSame(['500.00', '0.00', '1000.00', '0.00', '0.00'], array_values($r['aging']));
        $r = $this->getJson(self::API.'/receivables?as_of=2026-02-01')->json('data');
        $this->assertSame('0.00', $r['overdue']);
        $this->assertSame('1500.00', $r['aging']['not_due']);
    }

    public function test_company_isolation_for_parties_invoices_payments_and_receivables(): void
    {
        $p = $this->party();
        $id = $this->issued($p);
        $rid = $this->pay($p, '100', [['invoice' => $id, 'amount' => '100']])->json('data.id');
        $mgr = $this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA'));
        $this->actingAs($mgr);
        $this->getJson(self::API."/parties/$p")->assertStatus(404);
        $this->getJson(self::API."/invoices/$id")->assertStatus(404);
        $this->getJson(self::API."/invoices/$id/document")->assertStatus(404);
        $this->getJson(self::API."/payments/$rid")->assertStatus(404);
        $this->getJson(self::API."/parties/$p/statement")->assertStatus(404);
        $this->postJson(self::API."/invoices/$id/issue")->assertStatus(404);
        $this->assertSame(0, $this->getJson(self::API.'/invoices')->json('meta.total'));
        $this->assertSame('0.00', $this->getJson(self::API.'/receivables')->json('data.total_outstanding'));
        $this->postJson(self::API.'/parties', ['company' => $this->company('LSIT-AGENCY')->uuid, 'name' => 'Intruder'])->assertStatus(422)->assertJsonPath('code', 'invalid_company');
        $this->pay($p, '10', [], ['keep_advance' => true], 'LSIT-AGENCY')->assertStatus(422)->assertJsonPath('code', 'invalid_company');
    }

    public function test_statement_reconciles_with_invoices_and_payments(): void
    {
        $p = $this->party();
        $id = $this->issued($p, '1000');
        $this->pay($p, '400', [['invoice' => $id, 'amount' => '400']]);
        $this->pay($p, '100', [], ['keep_advance' => true]);
        $s = $this->getJson(self::API."/parties/$p/statement")->assertOk()->json('data');
        $this->assertSame('500.00', $s['closing_balance']); // 1000 billed - 400 - 100 advance
        $this->assertSame('600.00', $s['party']['balances']['outstanding']);
        $this->assertSame('100.00', $s['party']['balances']['advance']);
    }

    public function test_ceo_overview_shows_receivables_and_advances_automatically(): void
    {
        $p = $this->party();
        $this->issued($p, '2000');
        $this->pay($p, '300', [], ['keep_advance' => true]);
        Cache::flush();
        $s = $this->getJson('/api/v1/ceo/overview?range=all_time')->assertOk()->json('simple');
        $this->assertSame('2000.00', $s['receivables']['total']);
        $this->assertSame(1, $s['receivables']['count']);
        $this->assertSame('300.00', $s['customer_advances']);
        $this->assertSame('2000.00', $s['amounts']['dues']);
    }

    public function test_document_cancel_audit_and_permissions(): void
    {
        $p = $this->party();
        $draft = $this->invoice($p)->json('data.id');
        $this->postJson(self::API."/invoices/$draft/cancel", ['reason' => 'abc'])->assertStatus(422);
        $this->postJson(self::API."/invoices/$draft/cancel", ['reason' => 'Created by mistake'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson(self::API."/invoices/$draft/issue")->assertStatus(409);
        $id = $this->issued($p);
        $doc = $this->getJson(self::API."/invoices/$id/document")->assertOk()->json('data');
        $this->assertSame('Rahim Traders', $doc['customer']['name']);
        $this->assertSame('20000.00', $doc['total']);
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'finance.invoice.issued')->exists());
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'finance.party.created')->exists());
        $emp = $this->makeUser('emp@example.test', 'employee', AccessService::COMPANY, $this->company('LSIT-AGENCY'));
        $this->actingAs($emp);
        $this->getJson(self::API.'/invoices')->assertStatus(403);
        $this->getJson(self::API.'/receivables')->assertStatus(403);
        $this->assertSame(1, SimpleEntry::withoutGlobalScopes()->count());
    }
}
