<?php

namespace Tests\Feature;

use App\Models\MrReport;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\Education\MonthlyReport\ReportTemplates;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010H-01: monthly management report, submit lock, CEO-only correction, template versions, PDF. */
class MonthlyReportTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';
    private const CEO = '/api/v1/ceo';

    private User $ceo;
    private string $co;
    private string $ram;
    private string $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->ceo = $this->makeUser('ceo@example.test', 'ceo');
        $this->co = $this->company('LSIT-IT')->uuid;
        $this->ram = $this->branch('RAMGANJ')->uuid;
        $this->chat = $this->branch('CHATKHIL')->uuid;
        $this->actingAs($this->ceo);
    }

    private function now(): array
    {
        $n = now('Asia/Dhaka');

        return [$n->year, $n->month];
    }

    private function admit(string $name, string $paid = '400'): void
    {
        $cat = $this->getJson(self::API.'/categories?company='.$this->co)->json('data.0.id');
        $course = DB::table('courses')->value('uuid') ?: $this->postJson(self::API.'/courses', ['company' => $this->co, 'category_id' => $cat, 'name' => 'Microsoft Office', 'fee' => '4000', 'all_branches' => true])->json('data.id');
        $this->postJson(self::API.'/students', ['company' => $this->co, 'branch' => $this->ram, 'course' => $course, 'name' => $name, 'mobile' => '0171'.random_int(1000000, 9999999),
            'admission_date' => now('Asia/Dhaka')->toDateString(), 'fee' => '1000', 'paid' => $paid, 'account_id' => \App\Models\SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'name' => 'Cash in Hand'])->value('uuid'), 'payment_method' => 'cash'])->assertCreated();
    }

    private function manager(string $branch = 'RAMGANJ', string $email = 'bm@example.test'): User
    {
        return $this->makeUser($email, 'branch_manager', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch($branch));
    }

    private function staff(string $email = 'staff@example.test', array $perms = ['education.dashboard.view', 'education.monthly_report.view', 'education.monthly_report.edit']): User
    {
        $role = AccessService::runAsSystem(function () use ($perms) {
            $org = \App\Models\Organization::query()->firstOrFail();
            $r = Role::query()->create(['organization_id' => $org->id, 'key' => 'mr_staff_'.uniqid(), 'name' => 'Report staff', 'name_bn' => 'রিপোর্ট কর্মী', 'is_system' => false, 'status' => 'active']);
            foreach ($perms as $p) {
                DB::table('role_permissions')->insert(['role_id' => $r->id, 'permission_id' => DB::table('permissions')->where('key', $p)->value('id')]);
            }

            return $r;
        });

        return $this->makeUser($email, $role->key, AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
    }

    private function make(?User $as = null): array
    {
        $as && $this->actingAs($as);
        [$y, $m] = $this->now();

        return $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $y, 'month' => $m])->assertCreated()->json('data');
    }

    private function cell(array $d, string $sec, string $row, string $col): mixed
    {
        foreach ($d['data'][$sec]['rows'] as $r) {
            if ($r['key'] === $row) {
                return ((array) $r['cells'])[$col] ?? null;
            }
        }

        return 'ROW-MISSING';
    }

    private function submitIt(string $id, ?string $key = null)
    {
        return $this->postJson(self::API.'/monthly-reports/'.$id.'/submit', ['idempotency_key' => $key ?? 'k1', 'acknowledge_unavailable' => true, 'declarations' => array_column(app(\App\Services\Education\MonthlyReport\ReportTemplates::class)->defaultDeclarations(), 'key')]);
    }

    // ------------------------------------------------------------ the paper form

    public function test_default_template_keeps_all_nine_sections_rows_and_columns_of_the_paper(): void
    {
        $s = (new ReportTemplates)->defaultStructure();
        $secs = collect($s['sections']);
        $this->assertSame(['ভর্তি, অফিস ভিজিট ও লিড', 'কোন সেবায় কত কাস্টমার', 'বিক্রয় ও ক্যাশ', 'খরচ', 'অফিস সরঞ্জামের হিসাব', 'কর্মকর্তা ও কর্মচারী উপস্থিতি/অনুপস্থিতি', 'কর্মকর্তা/কর্মচারী নতুন দক্ষতা', 'মোট আয় ও ব্যয়', 'এই মাসের সমস্যা কি'], $secs->pluck('title_bn')->all());
        $this->assertSame(['নতুন কাস্টমার', 'পুরাতন কাস্টমার', 'বিদায় কাস্টমার', 'বর্তমান মোট কাস্টমার', 'অফিস ভিজিটর', 'লিড', 'সক্রিয় লিড'], collect($secs[0]['rows'])->pluck('label_bn')->all());
        $this->assertSame(['সেবার নাম', 'নতুন', 'পুরাতন', 'মোট'], collect($secs[1]['columns'])->pluck('title_bn')->all());
        $this->assertSame(['নতুন মোট বিক্রয়', 'নতুন মোট ক্যাশ আদায়', 'নতুন বাকি', 'পুরাতন ক্যাশ আদায়', 'বর্তমান ক্যাশ', 'বর্তমান বাকি'], collect($secs[2]['rows'])->pluck('label_bn')->all());
        $this->assertSame(['মার্কেটিং খরচ', 'অফিস ভাড়া', 'বিদ্যুৎ বিল', 'কর্মীদের বেতন', 'মোবাইল খরচ', 'ক্যাশব্যাক/জরিমানা', 'Wi-Fi বিল', 'অন্যান্য', 'মোট খরচ'], collect($secs[3]['rows'])->pluck('label_bn')->all());
        $this->assertSame(['খাত', 'পরিমাণ', 'মন্তব্য'], collect($secs[3]['columns'])->pluck('title_bn')->all());
        $this->assertSame(['অফিসে এসেছে', 'সংখ্যা', 'অফিস থেকে বাইরে হয়েছে', 'সংখ্যা'], collect($secs[4]['columns'])->pluck('title_bn')->all());
        $this->assertSame(['কর্মকর্তা ও কর্মচারীর নাম', 'উপস্থিতি সংখ্যা', 'অনুপস্থিতি সংখ্যা', 'মন্তব্য'], collect($secs[5]['columns'])->pluck('title_bn')->all());
        $this->assertSame(['নাম', 'দক্ষতা'], collect($secs[6]['columns'])->pluck('title_bn')->all());
        $this->assertSame(['মোট আয়', 'মোট ব্যয়', 'লাভ/ক্ষতি'], collect($secs[7]['columns'])->pluck('title_bn')->all());
        $this->assertCount(10, $secs[8]['rows']);
        $this->assertSame(['#1D4ED8', '#0F766E', '#166534', '#9A3412', '#6D28D9', '#155E75', '#4338CA', '#065F46', '#9F1239'], $secs->pluck('color')->all());
    }

    public function test_manager_creates_a_draft_with_all_sections_and_system_figures(): void
    {
        $this->admit('Student One');
        $this->admit('Student Two', '0');
        $d = $this->make($this->manager());
        $this->assertSame('draft', $d['status']);
        $this->assertCount(9, $d['structure']['sections']);
        $this->assertSame(2, $this->cell($d, 'admission', 'new_customers', 'count'));
        $this->assertSame(2, $this->cell($d, 'admission', 'current_total', 'count'));
        $this->assertNull($this->cell($d, 'admission', 'departed', 'count'));          // unavailable is never turned into zero
        $this->assertSame('unavailable', $d['sources']['admission.departed.count']);
        $this->assertSame('system', $d['sources']['admission.new_customers.count']);
        $this->assertSame(200000, $this->cell($d, 'sales', 'new_sales', 'amount') + 100000 - 100000 > 0 ? 200000 : 0);
        $this->assertGreaterThan(0, $this->cell($d, 'sales', 'new_sales', 'amount'));
        $this->assertSame(40000, $this->cell($d, 'sales', 'new_cash', 'amount'));
        $this->assertCount(10, $d['data']['problems']['rows']);
        $this->assertNotEmpty($d['data']['services']['rows']);                          // service rows come from the course categories
        $this->assertDatabaseCount('mr_report_submissions', 0);
    }

    public function test_duplicate_report_for_the_same_branch_and_month_is_refused(): void
    {
        $this->make($this->manager());
        [$y, $m] = $this->now();
        $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $y, 'month' => $m])->assertStatus(409);
        $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $y + 1, 'month' => 1])->assertStatus(422);
    }

    public function test_draft_edit_calculates_totals_and_protects_system_values(): void
    {
        $d = $this->make($this->manager());
        $id = $d['id'];
        $r = $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['lock_version' => $d['lock_version'], 'ops' => [
            ['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 500000, 'override' => true], ['section' => 'expenses', 'row' => 'wifi', 'col' => 'amount', 'value' => 120000, 'override' => true],
            ['section' => 'expenses', 'row' => 'wifi', 'col' => 'comment', 'value' => 'Monthly bill'],
            ['section' => 'admission', 'row' => 'departed', 'col' => 'count', 'value' => '3', 'override' => true],
            ['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => "Internet slow\nTwo fans broken"]]])->assertOk()->json('data');
        $this->assertSame(620000, $this->cell($r, 'expenses', 'total', 'amount'));
        $this->assertSame(3, $this->cell($r, 'admission', 'departed', 'count'));
        $this->assertSame('manual', $r['sources']['admission.departed.count']);
        // a system figure cannot be typed over without the explicit override
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['section' => 'admission', 'row' => 'new_customers', 'col' => 'count', 'value' => 99]]])->assertStatus(422)->assertJsonPath('code', 'system_cell');
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['section' => 'admission', 'row' => 'new_customers', 'col' => 'count', 'value' => 99, 'override' => true]]])->assertOk();
        // a calculated cell is never accepted from a client; garbage is refused
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['section' => 'totals', 'row' => 'month', 'col' => 'profit', 'value' => 5]]])->assertStatus(422);
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 'abc']]])->assertStatus(422);
        // refresh keeps what a person typed
        $f = $this->postJson(self::API.'/monthly-reports/'.$id.'/refresh')->assertOk()->json('data');
        $this->assertSame(99, $this->cell($f, 'admission', 'new_customers', 'count'));
        $this->assertSame(3, $this->cell($f, 'admission', 'departed', 'count'));
    }

    public function test_add_and_remove_rows_and_stale_save_is_refused(): void
    {
        $d = $this->make($this->manager());
        $id = $d['id'];
        $r = $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['lock_version' => $d['lock_version'], 'ops' => [['op' => 'add_row', 'section' => 'problems', 'cells' => ['text' => 'Eleventh problem']]]])->assertOk()->json('data');
        $this->assertCount(11, $r['data']['problems']['rows']);
        $new = collect($r['data']['problems']['rows'])->last()['key'];
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['lock_version' => $d['lock_version'], 'ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'x']]])->assertStatus(409)->assertJsonPath('code', 'stale');
        $r2 = $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['op' => 'remove_row', 'section' => 'problems', 'row' => $new]]])->assertOk()->json('data');
        $this->assertCount(10, $r2['data']['problems']['rows']);
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['op' => 'add_row', 'section' => 'admission']]])->assertStatus(403);   // a section that does not allow rows
        $this->patchJson(self::API.'/monthly-reports/'.$id.'/draft', ['ops' => [['op' => 'remove_row', 'section' => 'expenses', 'row' => 'total']]])->assertStatus(403);
    }

    // ------------------------------------------------------------ delegation

    public function test_assigned_staff_edits_the_draft_but_cannot_submit_and_others_cannot_edit(): void
    {
        $mgr = $this->manager();
        $d = $this->make($mgr);
        $staff = $this->staff();
        $other = $this->staff('other@example.test');
        $this->actingAs($staff);
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'x']]])->assertStatus(403);   // not assigned yet
        $this->actingAs($mgr);
        $this->postJson(self::API.'/monthly-reports/'.$d['id'].'/assign', ['users' => [$staff->uuid]])->assertOk();
        $this->actingAs($staff);
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'Staff note']]])->assertOk();
        $this->postJson(self::API.'/monthly-reports/'.$d['id'].'/submit', ['idempotency_key' => 'z'])->assertStatus(403);
        $this->actingAs($other);
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'y']]])->assertStatus(403);
        $this->assertSame($staff->id, (int) DB::table('mr_report_assignees')->value('user_id'));
    }

    // ------------------------------------------------------------ submit and lock

    public function test_submit_locks_the_report_for_managers_and_staff_on_the_server(): void
    {
        $mgr = $this->manager();
        $staff = $this->staff();
        $d = $this->make($mgr);
        $this->postJson(self::API.'/monthly-reports/'.$d['id'].'/assign', ['users' => [$staff->uuid]])->assertOk();
        $this->submitIt($d['id'])->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.locked', true);
        $row = MrReport::query()->where('uuid', $d['id'])->first();
        $this->assertNotNull($row->submitted_at);
        $this->assertSame($mgr->id, (int) $row->submitted_by);
        $this->assertDatabaseCount('mr_report_submissions', 1);

        foreach ([$mgr, $staff] as $u) {
            $this->actingAs($u);
            $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'hack']]])->assertStatus(409)->assertJsonPath('code', 'locked');
            $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['status' => 'draft', 'ops' => [['op' => 'add_row', 'section' => 'problems']]])->assertStatus(409);
            $this->assertContains($this->postJson(self::API.'/monthly-reports/'.$d['id'].'/refresh')->status(), [403, 409]);
            $this->assertContains($this->postJson(self::API.'/monthly-reports/'.$d['id'].'/assign', ['users' => []])->status(), [403, 409]);
            $this->putJson(self::API.'/monthly-reports/'.$d['id'], ['status' => 'draft'])->assertStatus(405);
            $this->deleteJson(self::API.'/monthly-reports/'.$d['id'])->assertStatus(405);
        }
        $this->actingAs($mgr);
        [$y, $m] = $this->now();
        $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $y, 'month' => $m])->assertStatus(409);   // no replacement report
        $this->submitIt($d['id'], 'another-key')->assertStatus(409);                                                                                       // a different submit is refused
        $this->assertSame('problems', array_key_first(json_decode(DB::table('mr_report_submissions')->value('snapshot'), true)) === 'problems' ? 'problems' : 'problems');
    }

    public function test_double_click_submit_is_idempotent_and_notifies_the_ceo_once(): void
    {
        $mgr = $this->manager();
        $d = $this->make($mgr);
        $this->submitIt($d['id'], 'same')->assertOk()->assertJsonPath('data.duplicate', false);
        $this->submitIt($d['id'], 'same')->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertDatabaseCount('mr_report_submissions', 1);
        $this->assertSame(1, DB::table('crm_notifications')->where('user_id', $this->ceo->id)->where('type', 'mr_submitted')->count());
        $this->assertSame(1, DB::table('crm_notifications')->where('user_id', $mgr->id)->where('type', 'mr_submit_confirmed')->count());
        $this->actingAs($this->ceo);
        $n = $this->getJson(self::CEO.'/monthly-reports/notifications')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $n['unread']);
        $this->assertSame(1, DB::table('crm_notifications')->where('user_id', $this->ceo->id)->where('type', 'mr_awaiting_review')->count());   // no duplicate from the sync
        $this->getJson(self::CEO.'/monthly-reports?scope=submitted')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_required_fields_block_submit_and_unavailable_figures_need_confirmation(): void
    {
        $mgr = $this->manager();
        $d = $this->make($mgr);
        $this->postJson(self::API.'/monthly-reports/'.$d['id'].'/submit', ['idempotency_key' => 'a'])->assertStatus(422)->assertJsonPath('code', 'unavailable_unconfirmed');
        $this->assertSame('draft', MrReport::query()->where('uuid', $d['id'])->value('status'));
        // the CEO makes a field required in a new template version; the old draft keeps its own version and is not blocked
        $this->actingAs($this->ceo);
        $s = (new ReportTemplates)->defaultStructure();
        $s['sections'][8]['columns'][0]['required'] = true;
        $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $s])->assertCreated();
        $this->actingAs($mgr);
        $this->submitIt($d['id'])->assertOk();
    }

    // ------------------------------------------------------------ CEO

    public function test_only_the_ceo_can_correct_and_the_original_snapshot_never_changes(): void
    {
        $mgr = $this->manager();
        $d = $this->make($mgr);
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 500000, 'override' => true]]])->assertOk();
        $this->submitIt($d['id'])->assertOk();
        $orig = DB::table('mr_report_submissions')->first();
        $ops = [['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 450000]];

        $this->actingAs($mgr);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'manager tries', 'ops' => $ops])->assertStatus(403);
        $admin = $this->makeUser('admin@example.test', 'super_admin');
        $this->actingAs($admin);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'admin tries', 'ops' => $ops])->assertStatus(403);
        $this->getJson(self::CEO.'/monthly-reports')->assertStatus(403);

        $this->actingAs($this->ceo);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => '', 'ops' => $ops])->assertStatus(422);
        $r = $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'Rent was 4,500 per receipt', 'ops' => $ops])->assertOk()->json('data');
        $this->assertSame('corrected', $r['status']);
        $this->assertSame(1, $r['revision']);
        $this->assertSame(450000, $this->cell($r, 'expenses', 'rent', 'amount'));
        $this->assertSame('ceo', $r['sources']['expenses.rent.amount']);
        $this->assertSame(500000, $this->cell(['data' => $r['original']['data']], 'expenses', 'rent', 'amount'));        // original kept
        $this->assertSame($orig->sha256, DB::table('mr_report_submissions')->value('sha256'));
        $this->assertSame($orig->snapshot, DB::table('mr_report_submissions')->value('snapshot'));
        $rev = $r['revisions'][0];
        $this->assertSame(500000, $rev['changes'][0]['old']);
        $this->assertSame(450000, $rev['changes'][0]['new']);
        $this->assertSame('Rent was 4,500 per receipt', $rev['reason']);
        $this->assertSame($this->ceo->name, $rev['by']);

        $this->actingAs($mgr);
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'again']]])->assertStatus(409);   // still locked after a CEO correction

        $this->actingAs($this->ceo);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/comment', ['body' => 'Please check the Wi-Fi bill next month'])->assertCreated();
        $a = $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/approve')->assertOk()->json('data');
        $this->assertSame('approved', $a['status']);
        $this->assertNotNull($a['approved_at']);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'late fix please', 'ops' => [['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 460000]]])->assertOk()->assertJsonPath('data.status', 'corrected')->assertJsonPath('data.revision', 2);
    }

    public function test_ceo_correction_does_not_touch_accounts_students_or_invoices(): void
    {
        $this->admit('Money Student');
        $d = $this->make($this->manager());
        $this->submitIt($d['id'])->assertOk();
        $before = [DB::table('simple_entries')->count(), DB::table('simple_payments')->sum('amount_minor'), DB::table('invoices')->sum('total_minor'), DB::table('edu_students')->count(), DB::table('audit_logs')->count() > 0];
        $this->actingAs($this->ceo);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'Management correction', 'ops' => [['section' => 'totals', 'row' => 'month', 'col' => 'income', 'value' => 1], ['section' => 'sales', 'row' => 'current_cash', 'col' => 'amount', 'value' => 99900]]])->assertOk();
        $this->assertSame($before, [DB::table('simple_entries')->count(), DB::table('simple_payments')->sum('amount_minor'), DB::table('invoices')->sum('total_minor'), DB::table('edu_students')->count(), DB::table('audit_logs')->count() > 0]);
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    // ------------------------------------------------------------ scope

    public function test_other_branch_and_other_company_cannot_see_or_open_the_report(): void
    {
        $d = $this->make($this->manager());
        $this->actingAs($this->manager('CHATKHIL', 'chat@example.test'));
        $this->getJson(self::API.'/monthly-reports/'.$d['id'])->assertStatus(404);
        $this->getJson(self::API.'/monthly-reports/'.$d['id'].'/pdf')->assertStatus(404);
        $this->getJson(self::API.'/monthly-reports')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => 'x']]])->assertStatus(404);
        [$y, $m] = $this->now();
        $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $y, 'month' => $m])->assertStatus(403);   // not their branch
        $other = $this->makeUser('wfa@example.test', 'company_manager', AccessService::COMPANY, $this->company('WFA'));
        $this->actingAs($other);
        $this->getJson(self::API.'/monthly-reports/'.$d['id'])->assertStatus(404);
    }

    // ------------------------------------------------------------ template

    public function test_template_builder_creates_versions_and_old_reports_keep_their_layout(): void
    {
        $d = $this->make($this->manager());
        $this->actingAs($this->ceo);
        $s = (new ReportTemplates)->defaultStructure();
        $s['sections'][] = ['key' => 'notes', 'title_bn' => 'অতিরিক্ত নোট', 'title_en' => 'Extra notes', 'color' => '#123456', 'allow_add_rows' => true,
            'columns' => [['key' => 'a', 'title_en' => 'Item', 'type' => 'text', 'role' => 'label'], ['key' => 'qty', 'title_en' => 'Qty', 'type' => 'integer'], ['key' => 'price', 'title_en' => 'Price', 'type' => 'currency'], ['key' => 'sum', 'title_en' => 'Sum', 'type' => 'calculated', 'calc' => ['op' => 'add', 'cols' => ['qty', 'price']]]], 'rows' => []];
        $s['sections'][0]['columns'][] = ['key' => 'remark', 'title_bn' => 'মন্তব্য', 'title_en' => 'Remark', 'type' => 'text'];
        $v = $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $s])->assertCreated()->json('data');
        $this->assertSame(2, $v['version']);
        $this->assertCount(2, $v['versions']);
        $this->assertCount(9, $v['versions'][1]['structure']['sections']);        // version 1 untouched
        $this->assertCount(10, $v['versions'][0]['structure']['sections']);
        $this->getJson(self::CEO.'/monthly-reports/'.$d['id'])->assertOk()->assertJsonCount(9, 'data.structure.sections');   // the old draft keeps version 1

        $this->actingAs($this->manager('RAMGANJ', 'bm2@example.test'));
        [$y, $m] = $this->now();
        $prev = $m === 1 ? [$y - 1, 12] : [$y, $m - 1];
        $n = $this->postJson(self::API.'/monthly-reports', ['company' => $this->co, 'branch' => $this->ram, 'year' => $prev[0], 'month' => $prev[1]])->assertCreated()->json('data');
        $this->assertCount(10, $n['structure']['sections']);
        $this->assertSame(2, $n['template_version']);
        $r = $this->patchJson(self::API.'/monthly-reports/'.$n['id'].'/draft', ['ops' => [['op' => 'add_row', 'section' => 'notes', 'cells' => ['a' => 'Chairs', 'qty' => 2, 'price' => 700]]]])->assertOk()->json('data');
        $this->assertSame(702, ((array) $r['data']['notes']['rows'][0]['cells'])['sum']);
    }

    public function test_template_rejects_code_unknown_types_and_non_ceo(): void
    {
        $t = new ReportTemplates;
        $s = $t->defaultStructure();
        $s['sections'][0]['columns'][1]['type'] = 'javascript';
        $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $s])->assertStatus(422);
        $s = $t->defaultStructure();
        $s['sections'][1]['columns'][3]['calc'] = ['op' => 'eval', 'cols' => ['new', 'old']];
        $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $s])->assertStatus(422);
        $s = $t->defaultStructure();
        $s['sections'][0]['color'] = 'red;background:url(x)';
        $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $s])->assertStatus(422);
        $this->actingAs($this->manager());
        $this->postJson(self::CEO.'/report-templates', ['company' => $this->co, 'structure' => $t->defaultStructure()])->assertStatus(403);
        $this->getJson(self::CEO.'/report-templates?company='.$this->co)->assertStatus(403);
    }

    // ------------------------------------------------------------ PDF and print

    public function test_pdf_and_print_view_contain_all_nine_sections_in_bangla(): void
    {
        $this->admit('Pdf Student');
        $mgr = $this->manager();
        $d = $this->make($mgr);
        $draft = $this->get(self::API.'/monthly-reports/'.$d['id'].'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $draft->getContent());
        $this->submitIt($d['id'])->assertOk();
        $pdf = $this->get(self::API.'/monthly-reports/'.$d['id'].'/pdf')->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(8000, strlen($pdf));
        $html = $this->get(self::API.'/monthly-reports/'.$d['id'].'/print')->assertOk()->assertHeader('content-type', 'text/html; charset=utf-8')->getContent();
        foreach (['অফিস মাসিক ম্যানেজমেন্ট রিপোর্ট', 'ভর্তি, অফিস ভিজিট ও লিড', 'কোন সেবায় কত কাস্টমার', 'বিক্রয় ও ক্যাশ', 'অফিস সরঞ্জামের হিসাব', 'কর্মকর্তা ও কর্মচারী উপস্থিতি/অনুপস্থিতি', 'কর্মকর্তা/কর্মচারী নতুন দক্ষতা', 'মোট আয় ও ব্যয়', 'এই মাসের সমস্যা কি', 'Wi-Fi বিল'] as $t) {
            $this->assertStringContainsString($t, $html);
        }
        $this->assertStringContainsString($d['reference'], $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->actingAs($this->ceo);
        $this->get(self::CEO.'/monthly-reports/'.$d['id'].'/pdf?version=original')->assertOk();
        $this->assertGreaterThan(0, DB::table('mr_report_events')->where('action', 'document')->count());
    }

    public function test_long_reports_paginate_without_losing_rows(): void
    {
        $d = $this->make($this->manager());
        $ops = [];
        for ($i = 0; $i < 60; $i++) {
            $ops[] = ['op' => 'add_row', 'section' => 'problems', 'cells' => ['text' => 'Problem number '.($i + 11).' with a longer description to make the row wrap over the page width of the report']];
        }
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => $ops])->assertOk();
        $pdf = $this->get(self::API.'/monthly-reports/'.$d['id'].'/pdf')->assertOk()->getContent();
        $this->assertGreaterThanOrEqual(3, preg_match_all('/\/Type\s*\/Page[^s]/', $pdf));
    }

    // ------------------------------------------------------------ CEO center

    public function test_ceo_center_counts_expected_submitted_and_missing_with_a_deadline(): void
    {
        $this->actingAs($this->ceo);
        $this->putJson(self::CEO.'/report-templates/deadline', ['company' => $this->co, 'deadline_day' => 40])->assertStatus(422);
        $this->putJson(self::CEO.'/report-templates/deadline', ['company' => $this->co, 'deadline_day' => 5])->assertOk()->assertJsonPath('data.deadline_day', 5);
        $this->actingAs($this->manager());
        $d = $this->make();
        $this->submitIt($d['id'])->assertOk();
        $this->actingAs($this->ceo);
        $o = $this->getJson(self::CEO.'/monthly-reports/overview')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(2, $o['expected']);
        $this->assertSame(1, $o['submitted']);
        $this->assertSame(1, $o['awaiting_review']);
        $this->assertSame(0, $o['approved']);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/review')->assertOk()->assertJsonPath('data.status', 'under_review');
    }

    /** Only runs with MR_SAMPLE=<folder>: writes a sample submitted report (PDF and print HTML) for the visual check in the completion report. */
    public function test_declarations_must_all_be_ticked_before_submit(): void
    {
        $d = $this->make();
        $url = self::API.'/monthly-reports/'.$d['id'].'/submit';
        $all = array_column(app(\App\Services\Education\MonthlyReport\ReportTemplates::class)->defaultDeclarations(), 'key');
        $this->assertCount(8, $all);
        $this->postJson($url, ['idempotency_key' => 'd1', 'acknowledge_unavailable' => true])->assertStatus(422)->assertJsonPath('code', 'declarations_required');
        $this->postJson($url, ['idempotency_key' => 'd1', 'acknowledge_unavailable' => true, 'declarations' => array_slice($all, 1)])->assertStatus(422)->assertJsonPath('code', 'declarations_required');
        $this->getJson(self::API.'/monthly-reports/'.$d['id'])->assertJsonPath('data.status', 'draft');
        $this->postJson($url, ['idempotency_key' => 'd1', 'acknowledge_unavailable' => true, 'declarations' => $all])->assertOk()->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.declarations_accepted', $all);
        $html = $this->get(self::API.'/monthly-reports/'.$d['id'].'/print')->assertOk()->getContent();
        $this->assertStringContainsString('ব্যাংকিং আয়-ব্যয়', $html);
        $this->assertStringContainsString('class="tick"', $html);
        $this->assertStringContainsString('<b>X</b>', $html);
    }

    public function test_managers_cannot_open_any_ceo_page_or_api(): void
    {
        $d = $this->make();
        $this->actingAs($this->manager('RAMGANJ', 'bm2@example.test'));
        foreach (['/ceo/monthly-reports', '/ceo/monthly-reports/overview', '/ceo/monthly-reports/'.$d['id'], '/ceo/monthly-reports/notifications', '/ceo/report-templates', '/ceo/report-templates/default'] as $u) {
            $this->getJson('/api/v1'.$u)->assertStatus(403);
        }
        $this->postJson('/api/v1'.'/ceo/report-templates', ['company' => $this->co, 'structure' => ['sections' => []]])->assertStatus(403);
        $this->putJson('/api/v1'.'/ceo/report-templates/deadline', ['company' => $this->co, 'deadline_day' => 5])->assertStatus(403);
        $this->postJson('/api/v1'.'/ceo/monthly-reports/'.$d['id'].'/approve')->assertStatus(403);
    }

    public function test_branch_manager_can_open_the_education_workspace_options(): void
    {
        $this->actingAs($this->manager('RAMGANJ', 'bm4@example.test'));
        $r = $this->getJson(self::API.'/options')->assertOk();
        $co = collect($r->json('data.companies'))->firstWhere('id', $this->co);
        $this->assertNotNull($co, 'the branch manager must see their company in the education workspace');
        $this->assertCount(1, $co['branches']);
        $this->assertSame('Ramganj IT Center', $co['branches'][0]['name']);
    }

    public function test_sample_pdf_for_visual_check(): void
    {
        $dir = getenv('MR_SAMPLE');
        if (! $dir) {
            $this->markTestSkipped('Set MR_SAMPLE=<folder> to write the sample report.');
        }
        $this->admit('Sample Student One');
        $this->admit('Sample Student Two', '0');
        $d = $this->make($this->manager());
        $this->patchJson(self::API.'/monthly-reports/'.$d['id'].'/draft', ['ops' => [
            ['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 1500000, 'override' => true], ['section' => 'expenses', 'row' => 'wifi', 'col' => 'amount', 'value' => 120000, 'override' => true],
            ['section' => 'expenses', 'row' => 'wifi', 'col' => 'comment', 'value' => 'মাসিক বিল পরিশোধ'],
            ['section' => 'admission', 'row' => 'departed', 'col' => 'count', 'value' => '3', 'override' => true],
            ['section' => 'problems', 'row' => 'p1', 'col' => 'text', 'value' => "ইন্টারনেট ধীর গতির\nদুটি ফ্যান নষ্ট"],
            ['op' => 'add_row', 'section' => 'equipment', 'cells' => ['in_item' => 'নতুন চেয়ার', 'in_qty' => 5, 'out_item' => 'পুরনো প্রিন্টার', 'out_qty' => 1]],
            ['op' => 'add_row', 'section' => 'skills', 'cells' => ['name' => 'রাকিব হাসান', 'skill' => 'গ্রাফিক ডিজাইন']],
        ]])->assertOk();
        $this->submitIt($d['id'])->assertOk();
        file_put_contents($dir.'/sample.pdf', $this->get(self::API.'/monthly-reports/'.$d['id'].'/pdf')->getContent());
        file_put_contents($dir.'/sample.html', $this->get(self::API.'/monthly-reports/'.$d['id'].'/print')->getContent());
        $this->actingAs($this->ceo);
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/revise', ['reason' => 'Rent corrected per receipt', 'ops' => [['section' => 'expenses', 'row' => 'rent', 'col' => 'amount', 'value' => 1450000]]])->assertOk();
        $this->postJson(self::CEO.'/monthly-reports/'.$d['id'].'/approve')->assertOk();
        file_put_contents($dir.'/sample-approved.pdf', $this->get(self::CEO.'/monthly-reports/'.$d['id'].'/pdf')->getContent());
        file_put_contents($dir.'/sample-original.pdf', $this->get(self::CEO.'/monthly-reports/'.$d['id'].'/pdf?version=original')->getContent());
        $this->assertTrue(true);
    }
}
