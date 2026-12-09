<?php

namespace Tests\Feature;

use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Support\Access\AccessService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Marketing dashboard: real figures from campaign expenses, leads, visits and SMS records. */
class CrmMarketingOverviewTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Dhaka')->toDateString();
    }

    private function mk(): array
    {
        return $this->getJson('/api/v1/crm/campaigns/marketing?company='.$this->co())->assertOk()->json('data');
    }

    private function campaign(string $platform): string
    {
        $id = $this->postJson('/api/v1/crm/campaigns', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'C '.$platform, 'platform' => $platform, 'starts_on' => '2026-01-01', 'budget' => '50000'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/crm/campaigns/'.$id.'/status', ['status' => 'active'])->assertOk();

        return $id;
    }

    private function spend(string $camp, string $amount, string $key): void
    {
        $cid = SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'kind' => 'expense', 'name' => 'Advertising'])->value('uuid');
        $aid = SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid');
        $this->postJson('/api/v1/crm/campaigns/'.$camp.'/expenses', ['entry_date' => $this->today(), 'amount' => $amount, 'category_id' => $cid, 'account_id' => $aid, 'idempotency_key' => $key])->assertCreated();
    }

    public function test_empty_company_shows_zeros_and_no_invented_costs(): void
    {
        $m = $this->mk();
        $this->assertSame('0.00', $m['total']['ad_cost']);
        $this->assertSame(0, $m['total']['messages']);
        $this->assertNull($m['total']['cost_per_lead']);
        $this->assertNull($m['total']['cost_per_message']);
        $this->assertCount(12, $m['series']);
    }

    public function test_ad_cost_leads_visitors_messages_and_cost_rules(): void
    {
        $fb = $this->campaign('Facebook');
        $sms = $this->campaign('SMS');
        $this->spend($fb, '1000', 'a1');
        $this->spend($sms, '300', 'a2');
        $src = \App\Models\CrmSource::withoutGlobalScopes()->where('company_id', $this->company('LSIT-IT')->id)->value('uuid');
        $lead = fn (string $p, string $camp) => $this->postJson('/api/v1/crm/leads', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'L'.$p, 'phone' => $p, 'source' => $src, 'campaign' => $camp])->assertCreated();
        $lead('01711111111', $fb);
        $lead('01722222222', $fb);
        $this->postJson('/api/v1/crm/visitors', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'Visitor', 'phone' => '01733333333', 'visited_at' => CarbonImmutable::now('Asia/Dhaka')->subMinute()->format('Y-m-d H:i')])->assertSuccessful();
        $this->postJson('/api/v1/crm/campaigns/messages', ['company' => $this->co(), 'sent_on' => $this->today(), 'messages' => 600, 'campaign' => $sms])->assertCreated();

        $m = $this->mk();
        $this->assertSame('1300.00', $m['today']['ad_cost']);
        $this->assertSame('1300.00', $m['total']['ad_cost']);
        $this->assertSame(3, $m['today']['leads']); // two campaign leads + the visitor's lead
        $this->assertSame(1, $m['today']['visitors']);
        $this->assertSame(600, $m['month']['messages']);
        $this->assertSame('650.00', $m['today']['cost_per_lead']); // 1300 / 2 campaign leads
        $this->assertSame('0.50', $m['today']['cost_per_message']); // 300 SMS spend / 600 messages
    }

    public function test_message_records_are_validated_and_removable_with_audit(): void
    {
        $url = '/api/v1/crm/campaigns/messages';
        $this->postJson($url, ['company' => $this->co(), 'sent_on' => $this->today(), 'messages' => 0])->assertStatus(422)->assertJsonPath('code', 'invalid_messages');
        $this->postJson($url, ['company' => $this->co(), 'sent_on' => '2999-01-01', 'messages' => 5])->assertStatus(422)->assertJsonPath('code', 'invalid_date');
        $id = $this->postJson($url, ['company' => $this->co(), 'sent_on' => $this->today(), 'messages' => 40, 'note' => 'Eid offer'])->assertCreated()->json('data.id');
        $this->assertSame(40, $this->getJson($url.'?company='.$this->co())->assertOk()->json('data.0.messages'));
        $this->deleteJson($url.'/'.$id)->assertOk();
        $this->assertSame([], $this->getJson($url.'?company='.$this->co())->json('data'));
        $this->assertGreaterThan(0, \App\Models\AuditLog::query()->where('action', 'crm.messages.removed')->count());
    }

    public function test_branch_manager_can_read_but_not_add_messages(): void
    {
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, null, $this->branch('RAMGANJ')));
        $this->getJson('/api/v1/crm/campaigns/marketing?company='.$this->co())->assertOk();
        $this->postJson('/api/v1/crm/campaigns/messages', ['company' => $this->co(), 'sent_on' => $this->today(), 'messages' => 5])->assertStatus(403);
    }
}
