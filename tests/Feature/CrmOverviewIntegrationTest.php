<?php

namespace Tests\Feature;

use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10B step 4: the CRM feeds the CEO overview automatically from CrmQuery (no duplicate entry, no invented numbers). */
class CrmOverviewIntegrationTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const URL = '/api/v1/ceo/overview';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function src(string $name): string
    {
        return \App\Models\CrmSource::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => $name])->value('uuid');
    }

    private function lead(string $phone, string $source, string $branch = 'RAMGANJ', array $x = []): string
    {
        return $this->postJson('/api/v1/crm/leads', $x + ['company' => $this->company('LSIT-IT')->uuid, 'branch' => $this->branch($branch)->uuid, 'name' => 'L '.$phone, 'phone' => $phone, 'source' => $this->src($source)])->assertCreated()->json('data.id');
    }

    private function ov(): array
    {
        Cache::flush();

        return $this->getJson(self::URL.'?range=all_time')->assertOk()->json();
    }

    public function test_ceo_overview_shows_real_lead_figures_sources_and_branch_rows(): void
    {
        $this->lead('01711111111', 'Facebook / Instagram');
        $this->lead('01722222222', 'Facebook / Instagram');
        $this->lead('01733333333', 'WhatsApp', 'CHATKHIL');
        $r = $this->ov();
        $this->assertSame('available', $r['leads']['availability']);
        $this->assertSame(3, $r['leads']['metrics']['total']);
        $this->assertSame(3, $r['leads']['metrics']['unassigned']);
        $this->assertSame(3, $r['leads']['metrics']['awaiting_first_contact']);
        $this->assertSame(0, $r['leads']['metrics']['converted']);
        $this->assertSame('/education/crm', $r['leads']['drilldown']['to']);
        $src = collect($r['lead_sources']['sources'])->pluck('leads', 'key')->all();
        $this->assertSame(2, $src['facebook_instagram']);
        $this->assertSame(1, $src['whatsapp']);
        $it = collect($r['companies'])->firstWhere('code', 'LSIT-IT');
        $this->assertSame(3, $it['leads']['metrics']['total']);
        $rows = collect($r['branches']['rows'])->where('company.id', $this->company('LSIT-IT')->uuid)->keyBy('code');
        $this->assertSame(2, $rows['RAMGANJ']['leads']['metrics']['total']);
        $this->assertSame(1, $rows['CHATKHIL']['leads']['metrics']['total']);
    }

    public function test_overview_total_equals_crm_page_total_and_contact_clears_awaiting(): void
    {
        $id = $this->lead('01711111111', 'Facebook / Instagram');
        $this->lead('01722222222', 'WhatsApp');
        $crm = $this->getJson('/api/v1/crm/overview?company='.$this->company('LSIT-IT')->uuid)->assertOk()->json('data.total');
        $this->assertSame($crm, $this->ov()['leads']['metrics']['total']);
        $this->postJson('/api/v1/crm/leads/'.$id.'/activities', ['type' => 'call', 'text' => 'Talked'])->assertCreated();
        $this->assertSame(1, $this->ov()['leads']['metrics']['awaiting_first_contact']);
    }

    public function test_crm_overview_shows_leads_not_contacted_yet_and_matches_the_ceo_figure(): void
    {
        $id = $this->lead('01744444444', 'WhatsApp');
        $this->lead('01755555555', 'Phone Call');
        $u = '/api/v1/crm/overview?company='.$this->company('LSIT-IT')->uuid;
        $this->assertSame(2, $this->getJson($u)->assertOk()->json('data.awaiting_first_contact'));
        $this->postJson('/api/v1/crm/leads/'.$id.'/activities', ['type' => 'call', 'text' => 'Talked'])->assertCreated();
        $this->assertSame(1, $this->getJson($u)->json('data.awaiting_first_contact'));
        $this->assertSame(1, $this->ov()['leads']['metrics']['awaiting_first_contact']);
    }

    public function test_crm_overview_lists_every_active_source_including_zero_lead_ones(): void
    {
        $this->lead('01733333333', 'Facebook / Instagram');
        $rows = collect($this->getJson('/api/v1/crm/overview?company='.$this->company('LSIT-IT')->uuid)->assertOk()->json('sources'));
        // the catch-all "Unknown" source is shown only once it has leads
        $active = \App\Models\CrmSource::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'status' => 'active'])->where('canonical', '!=', 'unknown')->count();
        $this->assertCount($active, $rows);
        $this->assertSame(1, $rows->firstWhere('name', 'Facebook / Instagram')['leads']);
        $this->assertSame(0, $rows->firstWhere('name', 'WhatsApp')['leads']);
        $this->assertSame($this->src('Facebook / Instagram'), $rows->firstWhere('name', 'Facebook / Instagram')['id']);
    }

    public function test_cost_per_lead_on_ceo_overview_needs_real_spend_and_campaign_leads(): void
    {
        $camp = $this->postJson('/api/v1/crm/campaigns', ['company' => $this->company('LSIT-IT')->uuid, 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'C', 'starts_on' => '2026-01-01', 'budget' => '5000'])->assertCreated()->json('data.id');
        $this->lead('01711111111', 'Facebook / Instagram', 'RAMGANJ', ['campaign' => $camp]);
        $this->assertNull($this->ov()['lead_sources']['cost']['cost_per_lead']);
        $cid = SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'kind' => 'expense', 'name' => 'Advertising'])->value('uuid');
        $aid = SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid');
        $this->postJson('/api/v1/crm/campaigns/'.$camp.'/expenses', ['entry_date' => '2026-01-10', 'amount' => '800', 'category_id' => $cid, 'account_id' => $aid])->assertCreated();
        $c = $this->ov()['lead_sources']['cost'];
        $this->assertTrue($c['available']);
        $this->assertSame('800.00', $c['spent']);
        $this->assertSame('800.00', $c['cost_per_lead']);
    }

    public function test_ceo_overview_stays_closed_to_branch_staff(): void
    {
        $this->lead('01711111111', 'Facebook / Instagram', 'RAMGANJ');
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        Cache::flush();
        $this->getJson(self::URL.'?range=all_time')->assertForbidden();
    }

    public function test_education_dashboard_uses_the_same_lead_numbers(): void
    {
        $this->lead('01711111111', 'Facebook / Instagram');
        $this->lead('01722222222', 'WhatsApp', 'CHATKHIL');
        $d = $this->getJson('/api/v1/education/dashboard?company='.$this->company('LSIT-IT')->uuid)->assertOk()->json('data');
        $this->assertSame(2, $d['cards']['leads_total']['value']);
        $this->assertSame(2, $d['cards']['leads_today']['value']);
        $this->assertSame(2, $d['todays_work']['unassigned']);
        $this->assertSame(2, $d['lead_pipeline']['pipeline']['warm']);
        $one = $this->getJson('/api/v1/education/dashboard?company='.$this->company('LSIT-IT')->uuid.'&branch='.$this->branch('CHATKHIL')->uuid)->assertOk()->json('data');
        $this->assertSame(1, $one['cards']['leads_total']['value']);
    }
}
