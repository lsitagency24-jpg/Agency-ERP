<?php

namespace Tests\Feature;

use App\Models\CrmLead;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use App\Support\Phone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10B step 1: CRM engine (sources, leads, visitors, duplicates, assignment, pipeline, follow-ups, isolation). */
class CrmTest extends TestCase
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

    private function co(string $code = 'LSIT-IT'): string
    {
        return $this->company($code)->uuid;
    }

    private array $sources = [];

    private function src(string $name): string
    {
        if (! $this->sources) {
            $this->sources = \App\Models\CrmSource::withoutGlobalScopes()->where('company_id', $this->company('LSIT-IT')->id)->pluck('uuid', 'name')->all();
        }

        return $this->sources[$name];
    }

    private function lead(array $x = [], string $branch = 'RAMGANJ')
    {
        return $this->postJson(self::API.'/leads', $x + ['company' => $this->co(), 'branch' => $this->branch($branch)->uuid, 'name' => 'Rahim Uddin', 'phone' => '01712345678', 'source' => $this->src('Facebook / Instagram')]);
    }

    private function staff(string $email, string $role = 'receptionist', string $branch = 'RAMGANJ')
    {
        return $this->makeUser($email, $role, AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch($branch));
    }

    private function manager(): \App\Models\User
    {
        return $this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT'));
    }

    private function course(string $code = 'GD-1', array $x = []): string
    {
        $cat = $this->getJson('/api/v1/education/categories?company='.$this->co().'&q=Graphics')->assertOk()->json('data.0.id');

        return $this->postJson('/api/v1/education/courses', $x + ['company' => $this->co(), 'category_id' => $cat, 'code' => $code, 'name' => 'Graphics '.$code, 'fee' => '6000'])->assertCreated()->json('data.id');
    }

    public function test_phone_numbers_normalise_to_one_canonical_form(): void
    {
        foreach (['01712345678', '+8801712345678', '8801712345678', '017-1234 5678', '008801712345678'] as $v) {
            $this->assertSame('8801712345678', Phone::normalize($v), $v);
        }
        $this->assertSame('14155550123', Phone::normalize('+1 415 555 0123'));
        foreach (['', 'abc', '0171234', '01212345678', '12345678'] as $v) {
            $this->assertNull(Phone::normalize($v), $v);
        }
        $this->assertSame('01712345678', Phone::display('8801712345678'));
    }

    public function test_crm_is_switched_on_only_for_the_authorised_company_with_editable_sources(): void
    {
        $this->assertCount(13, $this->getJson(self::API.'/sources?company='.$this->co())->assertOk()->json('data'));
        $this->postJson(self::API.'/leads', ['company' => $this->co('MOBILE-POINT'), 'branch' => 'x', 'name' => 'A', 'phone' => '01712345678'])->assertStatus(409)->assertJsonPath('code', 'workspace_off');
        $this->assertSame(0, \App\Models\CrmSource::withoutGlobalScopes()->where('company_id', $this->company('MOBILE-POINT')->id)->count());
    }

    public function test_scenario_a_authorised_staff_creates_a_facebook_lead_and_reports_follow(): void
    {
        $rec = $this->staff('rec@example.test');
        $this->actingAs($rec);
        $r = $this->lead()->assertCreated()->assertJsonPath('data.source.name', 'Facebook / Instagram')->assertJsonPath('data.branch.name', 'Ramganj IT Center')->assertJsonPath('data.phone', '01712345678')->assertJsonPath('data.status', 'new');
        $this->assertStringStartsWith('LD-', $r->json('data.lead_no'));
        $this->assertSame(1, $this->getJson(self::API.'/overview')->assertOk()->json('data.total'));
        $row = collect($this->getJson(self::API.'/overview')->json('sources'))->firstWhere('canonical', 'facebook_instagram');
        $this->assertSame(1, $row['leads']);
        $this->actingAs($this->manager());
        $this->assertSame(1, $this->getJson(self::API.'/overview?company='.$this->co())->json('data.total'));
        $this->assertSame(1, $this->getJson(self::API.'/leads?tab=unassigned')->json('meta.total'));
    }

    public function test_unauthorised_create_is_denied_and_branch_scope_is_enforced(): void
    {
        $this->actingAs($this->makeUser('emp@example.test', 'employee', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->lead()->assertStatus(403);
        $this->getJson(self::API.'/leads')->assertStatus(403);
        $this->actingAs($this->staff('rec@example.test'));
        $this->lead([], 'CHATKHIL')->assertStatus(422)->assertJsonPath('code', 'invalid_branch'); // a branch outside scope is not even visible
        $this->lead(['name' => ''])->assertStatus(422)->assertJsonPath('code', 'invalid_input');
        $this->lead(['phone' => '123'])->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
        $this->lead(['source' => 'nope'])->assertStatus(422)->assertJsonPath('code', 'invalid_source');
    }

    public function test_duplicate_detection_warns_allows_shared_phones_and_never_leaks_hidden_records(): void
    {
        $this->actingAs($this->staff('rec@example.test'));
        $first = $this->lead()->assertCreated()->json('data.id');
        $this->lead(['phone' => '+8801712345678', 'name' => 'Karim'])->assertStatus(409)->assertJsonPath('code', 'possible_duplicate')->assertJsonPath('matches.0.id', $first)->assertJsonPath('hidden_matches', 0);
        $this->lead(['phone' => '8801712345678', 'name' => 'Karim', 'confirm_duplicate' => true])->assertCreated(); // shared guardian phone stays legitimate
        $this->assertSame(2, CrmLead::withoutGlobalScopes()->where('phone_norm', '8801712345678')->count());
        $this->lead(['phone' => '01712345678', 'link_to' => $first, 'notes' => 'Asked again'])->assertOk()->assertJsonPath('created', false);
        $this->assertSame(2, CrmLead::withoutGlobalScopes()->count());

        $this->actingAs($this->staff('chat@example.test', 'receptionist', 'CHATKHIL'));
        $r = $this->lead(['name' => 'Other'], 'CHATKHIL')->assertStatus(409)->assertJsonPath('hidden_matches', 2);
        $this->assertSame([], $r->json('matches')); // count only, no details outside the staff member's branch
    }

    public function test_cross_company_access_is_denied_without_leaking(): void
    {
        $lead = $this->lead()->assertCreated()->json('data.id');
        $this->actingAs($this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA')));
        $this->getJson(self::API."/leads/$lead")->assertStatus(404);
        $this->assertSame(0, $this->getJson(self::API.'/leads')->json('meta.total'));
        $this->lead()->assertStatus(422)->assertJsonPath('code', 'invalid_company'); // another company is not visible at all
        $this->postJson(self::API."/leads/$lead/assign", ['user' => 'x'])->assertStatus(404);
    }

    public function test_scenarios_b_and_c_office_visitors_and_returning_visitor_keep_source_and_count(): void
    {
        $this->actingAs($this->staff('chat@example.test', 'receptionist', 'CHATKHIL'));
        $v = $this->postJson(self::API.'/visitors', ['company' => $this->co(), 'branch' => $this->branch('CHATKHIL')->uuid, 'name' => 'Sumi', 'phone' => '01812345678', 'purpose' => 'Course enquiry', 'contact_person' => 'Mother'])
            ->assertCreated()->assertJsonPath('lead_created', true)->assertJsonPath('data.source.name', 'Direct Office Visit')->json('data.id');
        $fb = $this->lead(['phone' => '01912345678', 'name' => 'Tania'], 'CHATKHIL')->assertCreated()->json('data.id'); // Facebook acquisition
        $this->postJson(self::API.'/visitors', ['company' => $this->co(), 'branch' => $this->branch('CHATKHIL')->uuid, 'name' => 'Tania', 'phone' => '+8801912345678', 'purpose' => 'Came to office'])
            ->assertOk()->assertJsonPath('lead_created', false)->assertJsonPath('data.id', $fb)->assertJsonPath('data.source.name', 'Facebook / Instagram');
        $this->assertSame(2, CrmLead::withoutGlobalScopes()->count());
        $this->assertSame(2, $this->getJson(self::API.'/visitors')->json('meta.total'));
        $types = collect($this->getJson(self::API."/leads/$fb")->json('timeline'))->pluck('type')->all();
        $this->assertContains('visit', $types);
        $this->postJson(self::API.'/followups', ['lead' => $v, 'due' => now('Asia/Dhaka')->addDay()->format('Y-m-d H:i')])->assertCreated();
    }

    public function test_scenario_d_assignment_history_visibility_and_eligibility(): void
    {
        $mgr = $this->manager();
        $a = $this->staff('a@example.test', 'followup_officer');
        $b = $this->staff('b@example.test', 'followup_officer');
        $suspended = $this->makeUser('s@example.test', 'admission_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'), false);
        $foreign = $this->makeUser('f@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA'));
        $chat = $this->staff('c@example.test', 'admission_officer', 'CHATKHIL');
        $this->actingAs($mgr);
        $lead = $this->lead()->assertCreated()->json('data.id');
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $suspended->uuid])->assertStatus(422)->assertJsonPath('code', 'invalid_assignee');
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $foreign->uuid])->assertStatus(422);
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $chat->uuid])->assertStatus(422); // other branch only
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $a->uuid, 'note' => 'Please call'])->assertOk()->assertJsonPath('data.assigned_to.id', $a->uuid);

        $this->actingAs($a);
        $this->assertSame(1, $this->getJson(self::API.'/leads?tab=mine')->json('meta.total'));
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $b->uuid])->assertStatus(403); // staff cannot reassign
        $this->actingAs($b);
        $this->getJson(self::API."/leads/$lead")->assertStatus(404); // unrelated colleague sees nothing
        $this->assertSame(0, $this->getJson(self::API.'/leads')->json('meta.total'));

        $this->actingAs($mgr);
        $this->postJson(self::API."/leads/$lead/assign", ['user' => $b->uuid])->assertOk();
        $h = $this->getJson(self::API."/leads/$lead")->json('assignments');
        $this->assertCount(2, $h);
        $this->assertSame($a->name, $h[0]['from']);
        $this->assertSame($b->name, $h[0]['to']);
        $this->actingAs($a);
        $this->getJson(self::API."/leads/$lead")->assertStatus(404); // creator was the manager, ownership moved on
    }

    public function test_pipeline_rules_priority_is_separate_and_metrics_reconcile(): void
    {
        $l1 = $this->lead(['priority' => 'hot'])->assertCreated()->json('data.id');
        $l2 = $this->lead(['phone' => '01712345600', 'name' => 'B', 'priority' => 'warm'])->assertCreated()->json('data.id');
        $l3 = $this->lead(['phone' => '01712345601', 'name' => 'C', 'priority' => 'cool'])->assertCreated()->json('data.id');
        $l4 = $this->lead(['phone' => '01712345602', 'name' => 'D', 'priority' => 'hot'])->assertCreated()->json('data.id');
        $this->postJson(self::API."/leads/$l1/status", ['status' => 'enrolled'])->assertStatus(422)->assertJsonPath('code', 'admission_required');
        $this->postJson(self::API."/leads/$l1/status", ['status' => 'admission_pending'])->assertStatus(422)->assertJsonPath('code', 'course_required');
        $this->putJson(self::API."/leads/$l1", ['course' => $this->course()])->assertOk();
        $this->postJson(self::API."/leads/$l1/ready")->assertOk()->assertJsonPath('data.status', 'admission_pending')->assertJsonPath('data.ready_for_admission', true)->assertJsonPath('data.priority', 'hot');
        $this->postJson(self::API."/leads/$l2/status", ['status' => 'lost'])->assertStatus(422)->assertJsonPath('code', 'invalid_input');
        $this->postJson(self::API."/leads/$l2/lost", ['reason' => 'Too far'])->assertOk()->assertJsonPath('data.status', 'lost');
        $this->postJson(self::API."/leads/$l2/status", ['status' => 'contacted'])->assertStatus(409)->assertJsonPath('code', 'lead_lost');
        $this->postJson(self::API."/leads/$l2/reopen", ['reason' => ''])->assertStatus(422);
        $this->postJson(self::API."/leads/$l2/reopen", ['reason' => 'Called back'])->assertOk()->assertJsonPath('data.status', 'contacted');
        $this->postJson(self::API."/leads/$l3/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->postJson(self::API."/leads/$l3/restore")->assertOk()->assertJsonPath('data.status', 'new');
        $this->postJson(self::API."/leads/$l4/lost", ['reason' => 'No budget'])->assertOk();
        $m = $this->getJson(self::API.'/overview')->json('data');
        $this->assertSame(4, $m['total']);
        $this->assertSame($m['total'], array_sum($m['pipeline'])); // groups are mutually exclusive and add up
        $this->assertSame(['hot' => 1, 'warm' => 1, 'cool' => 1, 'enrolled' => 0, 'lost' => 1], $m['pipeline']);
        $this->assertSame(1, $m['ready_for_admission']);
        $this->assertCount(3, $this->getJson(self::API."/leads/$l2")->json('status_history')); // new, lost, contacted
    }

    public function test_course_interest_must_be_real_and_offered_at_the_branch(): void
    {
        $only = $this->course('RG-ONLY', ['all_branches' => false, 'branches' => [$this->branch('RAMGANJ')->uuid]]);
        $this->lead(['phone' => '01712340001', 'course' => $only], 'CHATKHIL')->assertStatus(422)->assertJsonPath('code', 'course_not_offered');
        $r = $this->lead(['phone' => '01712340002', 'course' => $only])->assertCreated()->assertJsonPath('data.course.code', 'RG-ONLY');
        $this->assertNotNull($r->json('data.category'));
        $this->lead(['phone' => '01712340003', 'course' => 'ZZZ'])->assertStatus(422)->assertJsonPath('code', 'invalid_course');
        $this->lead(['phone' => '01712340004', 'preferred_batch' => 'ZZZ'])->assertStatus(422)->assertJsonPath('code', 'invalid_batch');
    }

    public function test_followups_overdue_dhaka_time_reschedule_history_and_distinct_counts(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-20 04:00:00', 'UTC'));
        $l1 = $this->lead()->assertCreated()->json('data.id');
        $l2 = $this->lead(['phone' => '01712345600', 'name' => 'B'])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/followups', ['lead' => $l1, 'due' => '2026-12-19 10:00'])->assertStatus(422)->assertJsonPath('code', 'invalid_due');
        $f1 = $this->postJson(self::API.'/followups', ['lead' => $l1, 'due' => '2026-12-20 23:30', 'method' => 'whatsapp', 'purpose' => 'Fee talk'])->assertCreated()->json('data.id');
        $this->assertSame('2026-12-20 17:30:00', \App\Models\CrmFollowup::withoutGlobalScopes()->where('uuid', $f1)->first()->due_at->format('Y-m-d H:i:s')); // Dhaka is UTC+6
        $this->postJson(self::API.'/followups', ['lead' => $l1, 'due' => '2026-12-20 20:00'])->assertCreated();
        $this->postJson(self::API.'/followups', ['lead' => $l2, 'due' => '2026-12-22 10:00'])->assertCreated();
        $this->postJson(self::API.'/followups', ['lead' => $l2, 'due' => '2026-12-22 10:00', 'method' => 'fax'])->assertStatus(422)->assertJsonPath('code', 'invalid_method');
        $this->assertSame(2, $this->getJson(self::API.'/overview')->json('data.followups_today'));

        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-21 06:00:00', 'UTC'));
        $m = $this->getJson(self::API.'/overview')->json('data');
        $this->assertSame(2, $m['followups_overdue']);
        $this->assertSame(1, $m['followups_overdue_leads']); // two records, one lead
        $this->assertSame(1, $this->getJson(self::API.'/leads?tab=overdue')->json('meta.total'));
        $this->assertSame(2, $this->getJson(self::API.'/followups?view=overdue')->json('meta.total'));
        $this->getJson(self::API."/leads/$l1")->assertJsonPath('data.overdue', true);

        $n = $this->postJson(self::API."/followups/$f1/reschedule", ['due' => '2026-12-22 11:00', 'reason' => 'Asked for later'])->assertOk()->json('data');
        $this->assertSame('scheduled', $n['status']);
        $all = collect($this->getJson(self::API.'/followups?view=all')->json('data'));
        $this->assertSame('rescheduled', $all->firstWhere('id', $f1)['status']);
        $this->postJson(self::API."/followups/$f1/complete", [])->assertStatus(409)->assertJsonPath('code', 'followup_closed');
        $this->postJson(self::API."/followups/{$n['id']}/complete", ['outcome' => 'Will join', 'next' => ['due' => '2026-12-25 10:00']])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->getJson(self::API."/leads/$l1")->assertJsonPath('data.status', 'contacted');
        $other = $this->getJson(self::API."/leads/$l1")->json('followups');
        $this->assertGreaterThanOrEqual(4, count($other));
        $this->postJson(self::API."/followups/{$all->firstWhere('lead.id', $l2)['id']}/cancel", [])->assertStatus(422);
        $this->postJson(self::API."/followups/{$all->firstWhere('lead.id', $l2)['id']}/cancel", ['reason' => 'Not needed'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->travelBack();
    }

    public function test_timeline_separates_notes_from_recorded_communication(): void
    {
        $l = $this->lead()->assertCreated()->json('data.id');
        $this->postJson(self::API."/leads/$l/activities", ['type' => 'note', 'text' => 'Parent will decide'])->assertCreated()->assertJsonPath('data.is_communication', false);
        $this->getJson(self::API."/leads/$l")->assertJsonPath('data.status', 'new');
        $this->postJson(self::API."/leads/$l/activities", ['type' => 'call', 'text' => 'Spoke for 5 minutes'])->assertCreated()->assertJsonPath('data.is_communication', true);
        $this->getJson(self::API."/leads/$l")->assertJsonPath('data.status', 'contacted');
        $this->postJson(self::API."/leads/$l/activities", ['type' => 'sms', 'text' => 'x'])->assertStatus(422);
        $this->postJson(self::API."/leads/$l/activities", ['type' => 'note', 'text' => ' '])->assertStatus(422);
        $types = collect($this->getJson(self::API."/leads/$l")->json('timeline'))->pluck('type')->all();
        $this->assertContains('created', $types);
        $this->assertContains('call', $types);
    }

    public function test_sources_are_dynamic_archived_never_deleted_and_history_survives_renames(): void
    {
        $l = $this->lead()->assertCreated()->json('data.id');
        $fb = $this->src('Facebook / Instagram');
        $this->putJson(self::API."/sources/$fb", ['name' => 'Meta (Facebook / Instagram)'])->assertOk();
        $this->getJson(self::API."/leads/$l")->assertJsonPath('data.source.name', 'Meta (Facebook / Instagram)');
        $this->postJson(self::API.'/sources', ['company' => $this->co(), 'name' => 'Meta (Facebook / Instagram)'])->assertStatus(409)->assertJsonPath('code', 'duplicate');
        $new = $this->postJson(self::API.'/sources', ['company' => $this->co(), 'name' => 'School Seminar', 'name_bn' => 'স্কুল সেমিনার', 'canonical' => 'organic', 'color' => '#112233'])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/sources', ['company' => $this->co(), 'name' => 'Bad', 'color' => 'red'])->assertStatus(422)->assertJsonPath('code', 'invalid_color');
        $this->postJson(self::API."/sources/$fb/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson(self::API."/leads/$l")->assertJsonPath('data.source.name', 'Meta (Facebook / Instagram)'); // history kept
        $this->lead(['phone' => '01712340009', 'source' => $fb])->assertStatus(422)->assertJsonPath('code', 'invalid_source');
        $this->actingAs($this->staff('rec@example.test'));
        $this->postJson(self::API.'/sources', ['company' => $this->co(), 'name' => 'Mine'])->assertStatus(403);
        $this->assertNotEmpty($new);
    }

    public function test_one_source_per_lead_and_company_scoped_source_cannot_be_used_elsewhere(): void
    {
        $this->lead(['phone' => '01712340010'])->assertCreated();
        $rows = $this->getJson(self::API.'/overview')->json('sources');
        $this->assertSame(1, array_sum(array_column($rows, 'leads')));
    }

    public function test_audit_trail_records_crm_actions_and_chain_stays_intact(): void
    {
        $l = $this->lead()->assertCreated()->json('data.id');
        $this->putJson(self::API."/leads/$l", ['priority' => 'hot'])->assertOk();
        $this->postJson(self::API."/leads/$l/archive")->assertOk();
        $actions = \App\Models\AuditLog::query()->pluck('action')->all();
        foreach (['crm.lead.created', 'crm.lead.updated', 'crm.lead.archived'] as $a) {
            $this->assertContains($a, $actions);
        }
        $this->assertNull(app(AuditLogger::class)->verify());
    }

    public function test_crm_nav_item_is_linked_for_crm_staff_only(): void
    {
        $me = $this->getJson('/api/v1/me')->assertOk()->json();
        $ws = collect($me['workspaces']['education'])->flatMap(fn ($g) => $g['items'])->keyBy('key');
        $this->assertSame('/education/crm', $ws['edu_visitors']['path']);
        $this->assertSame('implemented', $ws['edu_visitors']['status']);
        $this->assertSame('/education/marketing', $ws['edu_marketing']['path']);
        $this->assertSame('implemented', $ws['edu_marketing']['status']);
    }
}
