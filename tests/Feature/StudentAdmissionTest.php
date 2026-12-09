<?php

namespace Tests\Feature;

use App\Models\SimpleAccount;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 10A: admission form, student profile, fee invoice and payments, lead source reaching the CRM dashboards. */
class StudentAdmissionTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        Storage::fake('local');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function course(string $fee = '4000'): string
    {
        $cat = $this->getJson(self::API.'/categories?company='.$this->co())->assertOk()->json('data.0.id');

        return $this->postJson(self::API.'/courses', ['company' => $this->co(), 'category_id' => $cat, 'name' => 'MS Office', 'fee' => $fee, 'all_branches' => true])->assertCreated()->json('data.id');
    }

    private function account(): string
    {
        return SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid');
    }

    private function src(string $name): string
    {
        return \App\Models\CrmSource::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => $name])->value('uuid');
    }

    private function admit(string $course, array $x = [])
    {
        return $this->postJson(self::API.'/students', $x + ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'course' => $course, 'name' => 'Rahim Uddin', 'mobile' => '01711112222',
            'admission_date' => now('Asia/Dhaka')->toDateString(), 'fee' => '4000', 'paid' => '1000', 'account_id' => $this->account(), 'payment_method' => 'cash', 'source' => $this->src('Facebook / Instagram')]);
    }

    public function test_admission_creates_serial_id_invoice_advance_and_due(): void
    {
        $c = $this->course();
        $a = $this->admit($c)->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^LSITMS-0001$/', $a['student_code']);
        $this->assertSame('4000.00', $a['fee']);
        $this->assertSame('1000.00', $a['paid']);
        $this->assertSame('3000.00', $a['due']);
        $this->assertNotNull($a['invoice']['number']);
        $this->assertCount(1, $a['payments']);
        $b = $this->admit($c, ['name' => 'Karim', 'mobile' => '01722223333', 'paid' => '0', 'account_id' => null, 'payment_method' => null])->assertCreated()->json('data');
        $this->assertSame('LSITMS-0002', $b['student_code']);
        $this->assertSame('4000.00', $b['due']);
    }

    public function test_fee_defaults_to_course_fee_and_advance_cannot_exceed_it(): void
    {
        $c = $this->course('2500');
        $this->admit($c, ['fee' => '', 'paid' => '0'])->assertCreated()->assertJsonPath('data.fee', '2500.00');
        $this->admit($c, ['mobile' => '01733334444', 'paid' => '9000'])->assertStatus(422)->assertJsonPath('code', 'overpaid');
        $this->admit($c, ['mobile' => '01733334445', 'account_id' => null])->assertStatus(422)->assertJsonPath('code', 'account_required');
    }

    public function test_lead_source_feeds_the_crm_dashboard_and_marks_the_lead_enrolled(): void
    {
        $c = $this->course();
        $this->admit($c)->assertCreated();
        $r = $this->getJson('/api/v1/crm/overview?company='.$this->co())->assertOk()->json();
        $o = $r['data'] + ['sources' => $r['sources']];
        $fb = collect($o['sources'])->firstWhere('name', 'Facebook / Instagram');
        $this->assertSame(1, $fb['leads']);
        $this->assertSame(1, $o['enrolled']);
        // an existing open lead with the same phone is enrolled instead of duplicated
        $lead = $this->postJson('/api/v1/crm/leads', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'name' => 'Sumi', 'phone' => '01755556666', 'source' => $this->src('WhatsApp')])->assertCreated()->json('data.id');
        $this->admit($c, ['name' => 'Sumi', 'mobile' => '01755556666', 'source' => $this->src('WhatsApp'), 'lead' => $lead, 'paid' => '0', 'account_id' => null])->assertCreated();
        $this->assertSame('enrolled', $this->getJson('/api/v1/crm/leads/'.$lead)->assertOk()->json('data.status'));
        $r = $this->getJson('/api/v1/crm/overview?company='.$this->co())->json();
        $o = $r['data'] + ['sources' => $r['sources']];
        $this->assertSame(2, $o['enrolled']);
        $this->assertSame(1, collect($o['sources'])->firstWhere('name', 'WhatsApp')['leads']);
    }

    public function test_later_payment_reduces_due_and_cannot_exceed_it(): void
    {
        $id = $this->admit($this->course())->assertCreated()->json('data.id');
        $p = $this->postJson(self::API."/students/$id/payments", ['amount' => '1500', 'account_id' => $this->account(), 'payment_method' => 'cash'])->assertCreated()->json('data');
        $this->assertSame('2500.00', $p['paid']);
        $this->assertSame('1500.00', $p['due']);
        $this->postJson(self::API."/students/$id/payments", ['amount' => '1500.01', 'account_id' => $this->account(), 'payment_method' => 'cash'])->assertStatus(422)->assertJsonPath('code', 'over_due');
        $this->postJson(self::API."/students/$id/payments", ['amount' => '1500', 'account_id' => $this->account(), 'payment_method' => 'cash'])->assertCreated()->assertJsonPath('data.due', '0.00');
    }

    public function test_duplicate_student_photo_and_update(): void
    {
        $c = $this->course();
        $id = $this->admit($c, ['photo' => UploadedFile::fake()->image('p.jpg', 200, 200)])->assertCreated()->assertJsonPath('data.has_photo', true)->json('data.id');
        $this->get(self::API."/students/$id/photo")->assertOk();
        $this->admit($c)->assertStatus(409)->assertJsonPath('code', 'duplicate_student');
        $this->postJson(self::API.'/students', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'course' => $c, 'name' => 'X', 'mobile' => '01766667777', 'admission_date' => now('Asia/Dhaka')->toDateString(),
            'photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);
        $this->postJson(self::API."/students/$id", ['father_name' => 'Abdul', 'address' => 'Ramganj'])->assertOk()->assertJsonPath('data.father_name', 'Abdul')->assertJsonPath('data.name', 'Rahim Uddin');
    }

    public function test_dashboard_and_ceo_overview_count_students(): void
    {
        $this->admit($this->course())->assertCreated();
        $d = $this->getJson(self::API.'/dashboard?company='.$this->co())->assertOk()->json('data');
        $this->assertSame(1, $d['cards']['students_total']['value']);
        $this->assertSame(1, $d['cards']['admissions_today']['value']);
        Cache::flush();
        $it = collect($this->getJson('/api/v1/ceo/overview?range=all_time')->assertOk()->json('companies'))->firstWhere('code', 'LSIT-IT');
        $this->assertSame(1, $it['education']['metrics']['students_total']);
    }

    public function test_permissions_and_branch_scope(): void
    {
        $c = $this->course();
        $this->actingAs($this->makeUser('rec@example.test', 'receptionist', AccessService::COMPANY, $this->company('LSIT-IT')));
        $this->admit($c)->assertStatus(403);
        $this->actingAs($this->makeUser('ao@example.test', 'admission_officer', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ')));
        $this->admit($c, ['branch' => $this->branch('CHATKHIL')->uuid])->assertStatus(422);
        $this->admit($c)->assertCreated();
        $this->actingAs($this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA')));
        $this->getJson(self::API.'/students?company='.$this->co())->assertStatus(422);
    }
}
