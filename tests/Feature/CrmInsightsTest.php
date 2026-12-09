<?php

namespace Tests\Feature;

use App\Models\CrmFollowup;
use App\Models\CrmLead;
use App\Services\Crm\CrmReportService;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10B step 4b: reports + CSV safety, notifications, manager review. */
class CrmInsightsTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/crm';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function src(string $n = 'Facebook / Instagram'): string
    {
        return \App\Models\CrmSource::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => $n])->value('uuid');
    }

    private function lead(string $phone, array $x = [], string $branch = 'RAMGANJ'): string
    {
        return $this->postJson(self::API.'/leads', $x + ['company' => $this->company('LSIT-IT')->uuid, 'branch' => $this->branch($branch)->uuid, 'name' => 'L '.$phone, 'phone' => $phone, 'source' => $this->src()])->assertCreated()->json('data.id');
    }

    public function test_reports_return_scoped_numbers_and_csv_is_formula_safe(): void
    {
        $this->lead('01711111111', ['name' => '=HYPERLINK("http://evil.test","x")']);
        $this->lead('01722222222', ['name' => '+cmd|calc']);
        $this->lead('01733333333', ['name' => '@SUM(A1)', 'source' => $this->src('WhatsApp')], 'CHATKHIL');
        $src = $this->getJson(self::API.'/reports/source_summary')->assertOk()->json('data');
        $this->assertSame(['source', 'leads', 'enrolled', 'lost', 'conversion_percent'], $src['columns']);
        $this->assertSame(2, collect($src['rows'])->firstWhere(0, 'Facebook / Instagram')[1]);
        $this->assertSame(1, collect($this->getJson(self::API.'/reports/branch_summary')->json('data.rows'))->firstWhere(0, $this->branch('CHATKHIL')->name)[1]);
        $csv = $this->get(self::API.'/reports/leads?format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd|calc", $csv);
        $this->assertStringContainsString("'@SUM(A1)", $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'crm.report.exported']);
        $this->assertSame("'=1+1", CrmReportService::safeCell('=1+1'));
        $this->assertSame('-5', CrmReportService::safeCell('-5'));
        $this->assertSame("'-1+2", CrmReportService::safeCell('-1+2'));
        $this->assertSame('', CrmReportService::safeCell(null));
        $this->getJson(self::API.'/reports/nope')->assertStatus(404);
    }

    public function test_report_permissions_and_branch_scope(): void
    {
        $this->lead('01711111111');
        $this->lead('01722222222', [], 'CHATKHIL');
        $this->actingAs($this->makeUser('rec@example.test', 'receptionist', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->getJson(self::API.'/reports/leads')->assertForbidden();
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $rows = $this->getJson(self::API.'/reports/leads')->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
    }

    public function test_notifications_are_created_once_and_only_for_the_owner(): void
    {
        $staff = $this->makeUser('fo@example.test', 'followup_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $id = $this->lead('01711111111', ['assigned_to' => $staff->uuid]);
        $lead = CrmLead::withoutGlobalScopes()->where('uuid', $id)->first();
        $this->postJson(self::API.'/followups', ['lead' => $id, 'due' => now('Asia/Dhaka')->addMinutes(20)->format('Y-m-d H:i'), 'method' => 'phone'])->assertCreated();
        $this->actingAs($staff);
        $a = $this->getJson(self::API.'/notifications')->assertOk()->json('data');
        $types = collect($a['items'])->pluck('type')->all();
        $this->assertContains('assigned', $types);
        $this->assertContains('followup_due', $types);
        $count = count($a['items']);
        $b = $this->getJson(self::API.'/notifications')->json('data');
        $this->assertCount($count, $b['items'], 'the same event is never announced twice');
        $this->assertGreaterThan(0, $b['unread']);
        $this->postJson(self::API.'/notifications/read', ['all' => true])->assertOk();
        $this->assertSame(0, $this->getJson(self::API.'/notifications')->json('data.unread'));
        // another staff member in another branch hears nothing about this lead
        $other = $this->makeUser('fo2@example.test', 'followup_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('CHATKHIL'));
        $this->actingAs($other);
        $this->assertSame([], $this->getJson(self::API.'/notifications')->json('data.items'));
        unset($lead);
    }

    public function test_overdue_followup_notifies_once_as_overdue(): void
    {
        $staff = $this->makeUser('fo@example.test', 'followup_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $id = $this->lead('01711111111', ['assigned_to' => $staff->uuid]);
        $this->postJson(self::API.'/followups', ['lead' => $id, 'due' => now('Asia/Dhaka')->addMinutes(30)->format('Y-m-d H:i'), 'method' => 'phone'])->assertCreated();
        CrmFollowup::withoutGlobalScopes()->update(['due_at' => now()->subHours(3)]);
        $this->actingAs($staff);
        $this->assertContains('followup_overdue', collect($this->getJson(self::API.'/notifications')->json('data.items'))->pluck('type')->all());
    }

    public function test_review_workflow_needs_submit_then_manager_decision_and_keeps_history(): void
    {
        $staff = $this->makeUser('ao@example.test', 'admission_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $id = $this->lead('01711111111', ['assigned_to' => $staff->uuid]);
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'approved'])->assertStatus(422)->assertJsonPath('code', 'invalid_transition');
        $this->actingAs($staff);
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'submitted'])->assertOk()->assertJsonPath('data.review_status', 'submitted');
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($this->makeUser('bm@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'returned'])->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'returned', 'note' => 'Add the course first'])->assertOk()->assertJsonPath('data.review_status', 'returned');
        $this->actingAs($staff);
        $this->assertContains('review_returned', collect($this->getJson(self::API.'/notifications')->json('data.items'))->pluck('type')->all());
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'submitted'])->assertOk();
        $this->actingAs($this->makeUser('bm2@example.test', 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->postJson(self::API.'/leads/'.$id.'/review', ['decision' => 'approved'])->assertOk();
        $detail = $this->getJson(self::API.'/leads/'.$id)->assertOk()->json();
        $this->assertSame('approved', $detail['data']['review_status']);
        $this->assertCount(4, $detail['reviews']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'crm.lead.review_approved']);
    }
}
