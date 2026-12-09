<?php

namespace Tests\Feature;

use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10B step 3: campaigns, lead attribution, spend through Phase 05 expenses, cost per lead rules. */
class CrmMarketingTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/crm/campaigns';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function co(string $c = 'LSIT-IT'): string
    {
        return $this->company($c)->uuid;
    }

    private function campaign(array $x = []): string
    {
        return $this->postJson(self::API, $x + ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'Admission Boost', 'starts_on' => '2026-01-01', 'budget' => '10000'])->assertCreated()->json('data.id');
    }

    private function exp(array $x = []): array
    {
        $cid = SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'kind' => 'expense', 'name' => 'Advertising'])->value('uuid');
        $aid = SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid');

        return $x + ['entry_date' => '2026-01-10', 'amount' => '1000', 'category_id' => $cid, 'account_id' => $aid, 'idempotency_key' => 'k1'];
    }

    private function lead(string $camp, string $phone): string
    {
        $src = \App\Models\CrmSource::withoutGlobalScopes()->where('company_id', $this->company('LSIT-IT')->id)->value('uuid');

        return $this->postJson('/api/v1/crm/leads', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'Lead '.$phone, 'phone' => $phone, 'source' => $src, 'campaign' => $camp])->assertCreated()->json('data.id');
    }

    public function test_campaign_lifecycle_and_validation(): void
    {
        $id = $this->campaign();
        $this->assertSame('draft', $this->getJson(self::API.'/'.$id)->assertOk()->json('data.status'));
        $this->postJson(self::API, ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'Bad', 'starts_on' => '2026-02-01', 'ends_on' => '2026-01-01'])->assertStatus(422)->assertJsonPath('code', 'invalid_dates');
        $this->postJson(self::API.'/'.$id.'/status', ['status' => 'completed'])->assertStatus(422)->assertJsonPath('code', 'invalid_transition');
        $this->postJson(self::API.'/'.$id.'/status', ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->putJson(self::API.'/'.$id, ['name' => 'Renamed', 'budget' => '12000.50'])->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.budget', '12000.50');
        $this->postJson(self::API.'/'.$id.'/status', ['status' => 'completed'])->assertOk();
        $this->postJson(self::API.'/'.$id.'/expenses', $this->exp())->assertStatus(409)->assertJsonPath('code', 'campaign_closed');
    }

    public function test_lead_attribution_and_company_isolation(): void
    {
        $id = $this->campaign();
        $lead = $this->lead($id, '01711111111');
        $this->assertSame($id, $this->getJson('/api/v1/crm/leads/'.$lead)->assertOk()->json('data.campaign.id'));
        $this->assertSame(1, $this->getJson(self::API.'/'.$id)->json('data.leads'));
        $this->postJson('/api/v1/crm/leads', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'X', 'phone' => '01722222222', 'campaign' => 'nope'])->assertStatus(422)->assertJsonPath('code', 'invalid_campaign');
        $this->assertSame([], $this->getJson(self::API.'?company='.$this->co('WFA'))->json('data'));
    }

    public function test_spend_goes_through_phase_05_once_and_cost_per_lead_needs_valid_data(): void
    {
        $id = $this->campaign();
        $this->assertNull($this->getJson(self::API.'/'.$id)->json('data.cost_per_lead'));
        $this->assertSame('no_leads', $this->getJson(self::API.'/'.$id)->json('data.cost_per_lead_note'));
        $this->lead($id, '01711111111');
        $this->assertSame('no_recorded_spend', $this->getJson(self::API.'/'.$id)->json('data.cost_per_lead_note'));
        $this->lead($id, '01733333333');

        $first = $this->postJson(self::API.'/'.$id.'/expenses', $this->exp())->assertCreated();
        $again = $this->postJson(self::API.'/'.$id.'/expenses', $this->exp())->assertOk();
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertTrue($again->json('data.duplicate'));
        $d = $this->getJson(self::API.'/'.$id)->json('data');
        $this->assertSame('1000.00', $d['spent']);
        $this->assertSame('500.00', $d['cost_per_lead']);
        $this->assertCount(1, $d['expenses']);
        $this->assertSame(1, \App\Models\SimpleEntry::withoutGlobalScopes()->where('company_id', $this->company('LSIT-IT')->id)->where('kind', 'expense')->count());
        $this->assertSame('1000.00', $this->getJson(self::API.'/analytics?company='.$this->co())->json('data.spent'));
    }

    public function test_over_limit_expense_waits_for_approval_and_is_not_counted_as_spent(): void
    {
        $id = $this->campaign();
        $this->lead($id, '01711111111');
        $this->actingAs($this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        $r = $this->postJson(self::API.'/'.$id.'/expenses', $this->exp(['amount' => '5000', 'idempotency_key' => 'big']))->assertCreated();
        $this->assertSame('pending_approval', $r->json('data.status'));
        $d = $this->getJson(self::API.'/'.$id)->json('data');
        $this->assertSame('0.00', $d['spent']);
        $this->assertSame('5000.00', $d['pending']);
        $this->assertNull($d['cost_per_lead']);
    }

    public function test_link_existing_expense_only_once_and_unlink(): void
    {
        $a = $this->campaign();
        $b = $this->campaign(['name' => 'Second']);
        $entry = $this->postJson('/api/v1/finance/expenses', $this->exp(['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'idempotency_key' => 'plain']))->assertCreated()->json('data.id');
        $this->postJson(self::API.'/'.$a.'/expenses/link', ['entry' => $entry])->assertOk();
        $this->postJson(self::API.'/'.$b.'/expenses/link', ['entry' => $entry])->assertStatus(409)->assertJsonPath('code', 'already_linked');
        $this->assertSame('1000.00', $this->getJson(self::API.'/'.$a)->json('data.spent'));
        $this->assertSame('0.00', $this->getJson(self::API.'/'.$b)->json('data.spent'));
        $this->deleteJson(self::API.'/'.$a.'/expenses/'.$entry)->assertOk();
        $this->assertSame('0.00', $this->getJson(self::API.'/'.$a)->json('data.spent'));
    }

    public function test_permissions_are_enforced_on_the_server(): void
    {
        $id = $this->campaign();
        $this->actingAs($this->makeUser('rec@example.test', 'receptionist', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->getJson(self::API)->assertForbidden();
        $this->postJson(self::API, ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'X', 'starts_on' => '2026-01-01'])->assertForbidden();
        $this->actingAs($this->makeUser('mk@example.test', 'marketing_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('CHATKHIL')));
        $this->getJson(self::API.'/'.$id)->assertNotFound();
    }
}
