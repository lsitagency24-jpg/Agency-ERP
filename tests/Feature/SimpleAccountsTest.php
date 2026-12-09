<?php

namespace Tests\Feature;

use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Simple income / expense accounts: totals, dues, scope, validation. */
class SimpleAccountsTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/simple-accounts';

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

    private function entry(string $companyCode, string $kind, string $amount, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::API.'/entries', $extra + ['company' => $this->company($companyCode)->uuid, 'kind' => $kind, 'entry_date' => '2026-01-10', 'amount' => $amount]);
    }

    private function sum(string $q = 'range=all_time'): array
    {
        return $this->getJson(self::API."/summary?$q")->assertOk()->json();
    }

    public function test_totals_income_collected_expenses_profit_and_dues(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '1000.00', ['received' => '600.00', 'category' => 'Visa'])->assertCreated();
        $this->entry('LSIT-AGENCY', 'income', '500.00', ['category' => 'Visa'])->assertCreated(); // fully received
        $this->entry('LSIT-AGENCY', 'expense', '400.00', ['category' => 'Rent'])->assertCreated();
        $a = $this->sum()['amounts'];
        $this->assertSame('1500.00', $a['billed']);
        $this->assertSame('1100.00', $a['collected']);
        $this->assertSame('400.00', $a['expenses']);
        $this->assertSame('700.00', $a['profit']);
        $this->assertSame('400.00', $a['dues']);
        $cats = collect($this->sum()['by_category'])->keyBy('category');
        $this->assertSame('1100.00', $cats['Visa']['amounts']['collected']);
        $this->assertSame('400.00', $cats['Rent']['amounts']['expenses']);
    }

    public function test_period_filter_uses_entry_date_and_payment_date(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '1000.00', ['received' => '0', 'entry_date' => '2026-01-05'])->assertCreated();
        $id = $this->getJson(self::API.'/entries?range=all_time')->json('data.0.id');
        $this->postJson(self::API."/entries/$id/payments", ['amount' => '300.00', 'paid_on' => '2026-02-10'])->assertOk();
        $jan = $this->sum('range=custom&from=2026-01-01&to=2026-01-31')['amounts'];
        $this->assertSame('1000.00', $jan['billed']);
        $this->assertSame('0.00', $jan['collected']);
        $this->assertSame('1000.00', $jan['dues']);
        $feb = $this->sum('range=custom&from=2026-02-01&to=2026-02-28')['amounts'];
        $this->assertSame('0.00', $feb['billed']);
        $this->assertSame('300.00', $feb['collected']);
        $this->assertSame('700.00', $feb['dues']);
    }

    public function test_receiving_a_payment_reduces_dues_and_cannot_exceed_them(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '1000.00', ['received' => '200.00'])->assertCreated();
        $id = $this->getJson(self::API.'/entries')->json('data.0.id');
        $this->postJson(self::API."/entries/$id/payments", ['amount' => '900.00', 'paid_on' => '2026-01-20'])->assertStatus(422)->assertJsonPath('code', 'over_due');
        $r = $this->postJson(self::API."/entries/$id/payments", ['amount' => '800.00', 'paid_on' => '2026-01-20'])->assertOk();
        $this->assertSame('0.00', $r->json('data.due'));
        $this->assertSame('0.00', $this->sum()['amounts']['dues']);
    }

    public function test_validation_rules(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '0')->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
        $this->entry('LSIT-AGENCY', 'income', '-5')->assertStatus(422);
        $this->entry('LSIT-AGENCY', 'income', '12.345')->assertStatus(422);
        $this->entry('LSIT-AGENCY', 'income', '100', ['received' => '200'])->assertStatus(422)->assertJsonPath('code', 'over_received');
        $this->entry('LSIT-AGENCY', 'income', '100', ['entry_date' => '2999-01-01'])->assertStatus(422)->assertJsonPath('code', 'future_date');
        $this->entry('LSIT-AGENCY', 'income', '100', ['entry_date' => '2026-02-30'])->assertStatus(422);
        $this->postJson(self::API.'/entries', ['company' => 'X', 'kind' => 'gift', 'entry_date' => '2026-01-01', 'amount' => '1'])->assertStatus(422);
        $this->assertSame('0.00', $this->sum()['amounts']['billed']);
    }

    public function test_void_removes_from_totals_and_needs_a_reason(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'expense', '250.00')->assertCreated();
        $id = $this->getJson(self::API.'/entries')->json('data.0.id');
        $this->postJson(self::API."/entries/$id/void", ['reason' => 'x'])->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->postJson(self::API."/entries/$id/void", ['reason' => 'Entered twice by mistake'])->assertOk()->assertJsonPath('data.status', 'void');
        $this->assertSame('0.00', $this->sum()['amounts']['expenses']);
        $this->postJson(self::API."/entries/$id/void", ['reason' => 'Entered twice by mistake'])->assertStatus(409);
        $this->assertSame(1, $this->getJson(self::API.'/entries?status=void')->json('meta.total'));
    }

    public function test_company_manager_sees_and_writes_only_their_company(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '1000.00')->assertCreated();
        $this->entry('LSIT-IT', 'income', '700.00')->assertCreated();
        $mgr = $this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-AGENCY'));
        $this->actingAs($mgr);
        $s = $this->sum();
        $this->assertSame('1000.00', $s['amounts']['billed']);
        $this->assertCount(1, $s['by_company']);
        $this->entry('LSIT-AGENCY', 'expense', '50.00')->assertCreated();
        $this->entry('LSIT-IT', 'expense', '50.00')->assertStatus(422)->assertJsonPath('code', 'invalid_company');
        $this->getJson(self::API.'/summary?range=all_time&company='.$this->company('LSIT-IT')->uuid)->assertStatus(422);
        $this->assertSame(2, $this->getJson(self::API.'/entries')->json('meta.total'));
    }

    public function test_branch_manager_must_pick_their_branch(): void
    {
        $this->ceo();
        $b = $this->branch('RAMGANJ');
        $mgr = $this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $b->company, $b);
        $this->actingAs($mgr);
        $this->entry('LSIT-IT', 'income', '100.00')->assertStatus(422)->assertJsonPath('code', 'branch_required');
        $this->entry('LSIT-IT', 'income', '100.00', ['branch' => $b->uuid])->assertCreated();
        $this->assertSame('100.00', $this->sum()['amounts']['billed']);
    }

    public function test_users_without_permission_are_refused(): void
    {
        $this->getJson(self::API.'/summary')->assertStatus(401);
        $this->actingAs($this->makeUser('emp@example.test', 'employee', AccessService::COMPANY, $this->company('LSIT-AGENCY')));
        $this->getJson(self::API.'/summary')->assertStatus(403);
        $this->entry('LSIT-AGENCY', 'income', '1.00')->assertStatus(403);
    }

    public function test_ceo_overview_carries_the_simple_totals(): void
    {
        $this->ceo();
        $this->entry('LSIT-AGENCY', 'income', '900.00', ['received' => '900.00'])->assertCreated();
        $this->entry('LSIT-AGENCY', 'expense', '250.00')->assertCreated();
        $o = $this->getJson('/api/v1/ceo/overview?range=all_time')->assertOk()->json('simple');
        $this->assertSame('available', $o['availability']);
        $this->assertSame('650.00', $o['amounts']['profit']);
        $c = collect($o['by_company'])->firstWhere('code', 'LSIT-AGENCY');
        $this->assertSame('900.00', $c['amounts']['collected']);
        // new entry shows up without waiting for the cache to expire
        $this->entry('LSIT-AGENCY', 'expense', '50.00')->assertCreated();
        $this->assertSame('600.00', $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.amounts.profit'));
    }
}
