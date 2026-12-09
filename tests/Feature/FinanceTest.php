<?php

namespace Tests\Feature;

use App\Models\SimpleAccount;
use App\Models\SimpleCategory;
use App\Models\SimpleEntry;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** Phase 05: categories, payment accounts, approval gate, lifecycle, attachments, recurring, reports, CEO integration. */
class FinanceTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/finance';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        Storage::fake('local');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function ceo(): void
    {
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
    }

    private function cat(string $companyCode, string $kind, string $name): SimpleCategory
    {
        return SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company($companyCode)->id, 'kind' => $kind, 'name' => $name])->firstOrFail();
    }

    private function acc(string $companyCode, string $name = 'Cash in Hand'): SimpleAccount
    {
        return SimpleAccount::withoutGlobalScopes()->where(['company_id' => $this->company($companyCode)->id, 'name' => $name])->firstOrFail();
    }

    private function body(string $code, string $kind, string $amount, string $category, array $extra = []): array
    {
        return $extra + ['company' => $this->company($code)->uuid, 'entry_date' => '2026-01-10', 'amount' => $amount, 'category_id' => $this->cat($code, $kind, $category)->uuid, 'account_id' => $this->acc($code)->uuid];
    }

    private function income(string $code, string $amount, string $category, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::API.'/income', $this->body($code, 'income', $amount, $category, $extra));
    }

    private function expense(string $code, string $amount, string $category = 'Office Supplies', array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::API.'/expenses', $this->body($code, 'expense', $amount, $category, $extra));
    }

    private function sum(string $q = 'range=all_time'): array
    {
        return $this->getJson('/api/v1/simple-accounts/summary?'.$q)->assertOk()->json();
    }

    private function balance(string $code): string
    {
        return collect($this->getJson(self::API.'/dashboard')->json('data.balances'))->firstWhere('id', $this->acc($code)->uuid)['balance'];
    }

    public function test_templates_are_seeded_and_editable_without_code(): void
    {
        $this->assertSame(5, SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('LSIT-IT')->id, 'kind' => 'income'])->count());
        $this->assertSame(8, SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('LAND')->id, 'kind' => 'income'])->count());
        $this->assertSame(16, SimpleCategory::withoutGlobalScopes()->where(['company_id' => $this->company('DRIVING')->id, 'kind' => 'expense'])->count());
        $this->ceo();
        $r = $this->postJson(self::API.'/categories', ['company' => $this->company('DRIVING')->uuid, 'kind' => 'income', 'name' => 'Bike Training', 'name_bn' => 'বাইক প্রশিক্ষণ'])->assertCreated();
        $this->assertTrue(collect($this->getJson(self::API.'/options')->json('data.categories'))->contains('id', $r->json('data.id')));
        $this->incomeReady('DRIVING', 'Bike Training');
    }

    private function incomeReady(string $code, string $category): void
    {
        $this->income($code, '100.00', $category)->assertCreated();
        $this->assertSame('100.00', collect($this->getJson(self::API.'/reports?group=category&range=all_time')->json('rows'))->firstWhere('key.name', $category)['earned_income']);
    }

    public function test_category_rules_duplicates_cycles_and_archive(): void
    {
        $this->ceo();
        $company = $this->company('LSIT-IT')->uuid;
        $parent = $this->cat('LSIT-IT', 'income', 'Course Fees');
        $sub = $this->postJson(self::API.'/categories', ['company' => $company, 'kind' => 'income', 'name' => 'Web Course', 'parent' => $parent->uuid])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/categories', ['company' => $company, 'kind' => 'income', 'name' => 'Course Fees'])->assertStatus(422)->assertJsonPath('code', 'category_exists');
        $this->putJson(self::API.'/categories/'.$parent->uuid, ['parent' => $sub])->assertStatus(422)->assertJsonPath('code', 'category_cycle');
        $this->postJson(self::API.'/categories', ['company' => $company, 'kind' => 'income', 'name' => 'Deep', 'parent' => $sub])->assertStatus(422)->assertJsonPath('code', 'category_depth');
        // history stays valid after rename and archive
        $this->income('LSIT-IT', '500.00', 'Course Fees', ['subcategory_id' => $sub])->assertCreated();
        $this->putJson(self::API.'/categories/'.$parent->uuid, ['name' => 'Course Fees (new)'])->assertOk();
        $this->putJson(self::API.'/categories/'.$parent->uuid, ['status' => 'archived'])->assertOk();
        $this->assertSame('500.00', $this->getJson(self::API.'/reports?group=category&range=all_time')->json('totals.earned_income'));
        $this->income('LSIT-IT', '10.00', 'Course Fees (new)')->assertStatus(422)->assertJsonPath('code', 'invalid_category');
    }

    public function test_scenario_a_earned_course_fee_flows_to_branch_company_and_ceo(): void
    {
        $this->ceo();
        $b = $this->branch('RAMGANJ');
        $r = $this->income('LSIT-IT', '5000.00', 'Course Fees', ['branch' => $b->uuid, 'payment_method' => 'cash'])->assertCreated();
        $this->assertSame('posted', $r->json('data.posting_status'));
        $this->assertMatchesRegularExpression('/^INC-\d{2}-\d{6}$/', $r->json('data.txn_no'));
        $this->assertSame('5000.00', $this->sum('range=all_time&branch='.$b->uuid)['amounts']['collected']);
        $this->assertSame('5000.00', $this->sum('range=all_time&company='.$this->company('LSIT-IT')->uuid)['amounts']['collected']);
        $this->assertSame('5000.00', $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.amounts.collected'));
        $this->assertSame('5000.00', $this->balance('LSIT-IT'));
    }

    public function test_scenario_b_small_expense_is_recorded_and_paid(): void
    {
        $this->ceo();
        $this->income('LSIT-AGENCY', '4000.00', 'Website Development')->assertCreated();
        $r = $this->expense('LSIT-AGENCY', '2500.00')->assertCreated();
        $this->assertSame('posted', $r->json('data.posting_status'));
        $this->assertSame('1500.00', $this->balance('LSIT-AGENCY'));
        $this->assertSame('2500.00', $this->sum()['amounts']['expenses']);
    }

    public function test_scenario_c_above_limit_expense_stays_pending_until_approved(): void
    {
        $this->ceo();
        $this->income('LSIT-AGENCY', '10000.00', 'Website Development')->assertCreated();
        $mgr = $this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-AGENCY'));
        $this->actingAs($mgr);
        $id = $this->expense('LSIT-AGENCY', '8000.00')->assertCreated()->assertJsonPath('data.status', 'pending_approval')->json('data.id');
        $this->assertSame('0.00', $this->sum()['amounts']['expenses']);
        $this->assertSame('10000.00', $this->balance('LSIT-AGENCY'));
        $this->postJson(self::API."/transactions/$id/approve")->assertStatus(403);
        $this->assertSame(1, $this->getJson(self::API.'/dashboard')->json('data.pending_requests.count'));
        // the CEO sees it as a pending alert-count and can approve
        $this->actingAs($this->makeUser('ceo2@example.test', 'ceo'));
        $this->assertSame(1, $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.pending_requests.count'));
        $this->postJson(self::API."/transactions/$id/approve")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('8000.00', $this->sum()['amounts']['expenses']);
        $this->assertSame('2000.00', $this->balance('LSIT-AGENCY'));
        $this->postJson(self::API."/transactions/$id/approve")->assertStatus(409);
    }

    public function test_threshold_boundary_3000(): void
    {
        $this->ceo();
        $this->expense('LSIT-AGENCY', '3000.00')->assertCreated()->assertJsonPath('data.status', 'active');
        $this->expense('LSIT-AGENCY', '3000.01', 'Fuel')->assertCreated()->assertJsonPath('data.status', 'pending_approval');
    }

    public function test_splitting_is_flagged_and_blocked_from_payment(): void
    {
        $this->ceo();
        $this->expense('LSIT-AGENCY', '2000.00')->assertCreated()->assertJsonPath('data.status', 'active');
        $r = $this->expense('LSIT-AGENCY', '2000.00')->assertCreated();
        $r->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.split_flag', true);
        $this->assertSame('2000.00', $this->sum()['amounts']['expenses']);
    }

    public function test_reject_requires_reason_and_keeps_money_untouched(): void
    {
        $this->ceo();
        $id = $this->expense('LSIT-AGENCY', '9000.00')->assertCreated()->json('data.id');
        $this->postJson(self::API."/transactions/$id/reject", ['reason' => 'no'])->assertStatus(422);
        $this->postJson(self::API."/transactions/$id/reject", ['reason' => 'Not planned this month'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('0.00', $this->sum()['amounts']['expenses']);
        $this->postJson(self::API."/transactions/$id/submit")->assertStatus(409);
    }

    public function test_draft_is_excluded_then_submit_records_once(): void
    {
        $this->ceo();
        $id = $this->income('LSIT-AGENCY', '700.00', 'Graphic Design', ['action' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame('0.00', $this->sum()['amounts']['collected']);
        $this->putJson(self::API."/transactions/$id", ['amount' => '800.00'])->assertOk();
        $this->postJson(self::API."/transactions/$id/submit")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson(self::API."/transactions/$id/submit")->assertStatus(409);
        $this->assertSame('800.00', $this->sum()['amounts']['collected']);
        $this->putJson(self::API."/transactions/$id", ['amount' => '9.00'])->assertStatus(409)->assertJsonPath('code', 'not_draft');
    }

    public function test_scenario_d_government_fees_and_advances_are_not_revenue(): void
    {
        $this->ceo();
        $this->income('LAND', '20000.00', 'Namjari Services', ['nature' => 'government_fees'])->assertCreated();
        $this->income('LAND', '3000.00', 'Namjari Services', ['nature' => 'customer_advance'])->assertCreated();
        $this->income('LAND', '1500.00', 'Namjari Services')->assertCreated();
        $a = $this->sum()['amounts'];
        $this->assertSame('1500.00', $a['billed']);
        $this->assertSame('1500.00', $a['collected']);
        $this->assertSame('23000.00', $a['held']);
        $this->assertSame('0.00', $a['dues']);
        $this->assertSame('24500.00', $this->balance('LAND'));
        $this->income('LAND', '10.00', 'Namjari Services', ['nature' => 'owner_capital'])->assertStatus(422)->assertJsonPath('code', 'unsupported_nature');
    }

    public function test_unsupported_expense_natures_are_refused(): void
    {
        $this->ceo();
        foreach (['asset_purchase', 'owner_withdrawal', 'staff_advance'] as $n) {
            $this->expense('LSIT-AGENCY', '10.00', 'Fuel', ['nature' => $n])->assertStatus(422)->assertJsonPath('code', 'unsupported_nature');
        }
    }

    public function test_scenario_e_other_company_is_invisible_and_untouchable(): void
    {
        $this->ceo();
        $id = $this->income('LSIT-IT', '100.00', 'Course Fees')->assertCreated()->json('data.id');
        $this->expense('LSIT-IT', '9000.00')->assertCreated();
        $mgr = $this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-AGENCY'));
        $this->actingAs($mgr);
        $this->assertSame(0, $this->getJson(self::API.'/transactions')->json('meta.total'));
        $this->getJson(self::API."/transactions/$id")->assertStatus(404);
        $this->getJson(self::API."/transactions/$id/document")->assertStatus(404);
        $this->postJson(self::API."/transactions/$id/reverse", ['reason' => 'trying something'])->assertStatus(404);
        $this->income('LSIT-IT', '5.00', 'Course Fees')->assertStatus(422)->assertJsonPath('code', 'invalid_company');
        $this->postJson(self::API.'/categories', ['company' => $this->company('LSIT-IT')->uuid, 'kind' => 'income', 'name' => 'Hack'])->assertStatus(422);
        $this->assertTrue(collect($this->getJson(self::API.'/options')->json('data.accounts'))->every(fn ($a) => $a['company']['id'] === $this->company('LSIT-AGENCY')->uuid));
    }

    public function test_account_of_another_company_or_branch_is_rejected(): void
    {
        $this->ceo();
        $other = $this->acc('LSIT-IT');
        $this->postJson(self::API.'/income', $this->body('LSIT-AGENCY', 'income', '10.00', 'Graphic Design', ['account_id' => $other->uuid]))->assertStatus(422)->assertJsonPath('code', 'invalid_account');
        $ram = $this->branch('RAMGANJ');
        $bank = $this->postJson(self::API.'/accounts', ['company' => $this->company('LSIT-IT')->uuid, 'branch' => $ram->uuid, 'name' => 'Ramganj bKash', 'type' => 'bkash'])->assertCreated()->json('data.id');
        $chat = $this->branch('CHATKHIL');
        $this->income('LSIT-IT', '10.00', 'Course Fees', ['account_id' => $bank, 'branch' => $chat->uuid])->assertStatus(422)->assertJsonPath('code', 'invalid_account');
        $this->income('LSIT-IT', '10.00', 'Course Fees', ['account_id' => $bank, 'branch' => $ram->uuid])->assertCreated();
        $this->putJson(self::API."/accounts/$bank", ['status' => 'archived'])->assertOk();
        $this->income('LSIT-IT', '10.00', 'Course Fees', ['account_id' => $bank, 'branch' => $ram->uuid])->assertStatus(422);
    }

    public function test_idempotent_retry_creates_one_record(): void
    {
        $this->ceo();
        $k = ['idempotency_key' => 'retry-key-001'];
        $first = $this->income('LSIT-AGENCY', '300.00', 'Graphic Design', $k)->assertCreated();
        $second = $this->income('LSIT-AGENCY', '300.00', 'Graphic Design', $k)->assertOk();
        $this->assertTrue($second->json('duplicate'));
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, SimpleEntry::withoutGlobalScopes()->count());
        $this->assertSame('300.00', $this->sum()['amounts']['collected']);
    }

    public function test_posted_records_are_immutable_and_reversal_is_single(): void
    {
        $this->ceo();
        $id = $this->income('LSIT-AGENCY', '600.00', 'Graphic Design')->assertCreated()->json('data.id');
        $this->putJson(self::API."/transactions/$id", ['amount' => '1.00'])->assertStatus(409);
        $this->postJson(self::API."/transactions/$id/cancel", ['reason' => 'Trying to cancel'])->assertStatus(409)->assertJsonPath('code', 'not_cancellable');
        $this->deleteJson(self::API."/transactions/$id")->assertStatus(405);
        $this->postJson(self::API."/transactions/$id/reverse", ['reason' => 'abc'])->assertStatus(422);
        $this->postJson(self::API."/transactions/$id/reverse", ['reason' => 'Entered in wrong company'])->assertOk()->assertJsonPath('data.status', 'void');
        $this->postJson(self::API."/transactions/$id/reverse", ['reason' => 'Entered in wrong company'])->assertStatus(409);
        $this->assertSame('0.00', $this->sum()['amounts']['collected']);
        $this->assertSame('0.00', $this->balance('LSIT-AGENCY'));
    }

    public function test_correction_replaces_the_record_and_keeps_the_link(): void
    {
        $this->ceo();
        $id = $this->income('LSIT-AGENCY', '600.00', 'Graphic Design')->assertCreated()->json('data.id');
        $r = $this->postJson(self::API."/transactions/$id/correct", ['reason' => 'Amount was typed wrongly', 'amount' => '650.00', 'category_id' => $this->cat('LSIT-AGENCY', 'income', 'Graphic Design')->uuid, 'account_id' => $this->acc('LSIT-AGENCY')->uuid, 'entry_date' => '2026-01-10'])->assertCreated();
        $this->assertNotNull($r->json('data.corrects'));
        $this->assertSame('650.00', $this->sum()['amounts']['collected']);
        // a correction that would need approval leaves the original untouched
        $e = $this->expense('LSIT-AGENCY', '1000.00')->assertCreated()->json('data.id');
        $this->postJson(self::API."/transactions/$e/correct", ['reason' => 'Amount was typed wrongly', 'amount' => '9000.00', 'category_id' => $this->cat('LSIT-AGENCY', 'expense', 'Office Supplies')->uuid, 'account_id' => $this->acc('LSIT-AGENCY')->uuid, 'entry_date' => '2026-01-10'])->assertStatus(422)->assertJsonPath('code', 'correction_needs_approval');
        $this->assertSame('1000.00', $this->sum()['amounts']['expenses']);
    }

    public function test_exact_money_arithmetic(): void
    {
        $this->ceo();
        foreach (['0.10', '0.20', '0.01', '1234567.89'] as $a) {
            $this->income('LSIT-AGENCY', $a, 'Graphic Design')->assertCreated();
        }
        $this->assertSame('1234568.20', $this->sum()['amounts']['collected']);
        $this->income('LSIT-AGENCY', '1.005', 'Graphic Design')->assertStatus(422);
        $this->income('LSIT-AGENCY', '-5', 'Graphic Design')->assertStatus(422);
    }

    public function test_attachments_are_private_validated_and_scoped(): void
    {
        $this->ceo();
        $id = $this->expense('LSIT-AGENCY', '100.00')->assertCreated()->json('data.id');
        $png = UploadedFile::fake()->image('receipt.png', 20, 20);
        $f = $this->postJson(self::API."/transactions/$id/attachments", ['file' => $png])->assertCreated()->json('data.id');
        $this->postJson(self::API."/transactions/$id/attachments", ['file' => UploadedFile::fake()->createWithContent('evil.php', '<?php echo 1;')])->assertStatus(422);
        $this->postJson(self::API."/transactions/$id/attachments", ['file' => UploadedFile::fake()->createWithContent('fake.png', 'not really an image')])->assertStatus(422);
        $this->getJson(self::API."/transactions/$id/attachments/$f")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(1, count($this->getJson(self::API."/transactions/$id")->json('attachments')));
        $this->deleteJson(self::API."/transactions/$id/attachments/$f")->assertStatus(409);
        // guests and other companies cannot download
        $this->actingAs($this->makeUser('mgr@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        $this->getJson(self::API."/transactions/$id/attachments/$f")->assertStatus(404);
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson(self::API."/transactions/$id/attachments/$f")->assertStatus(401);
    }

    public function test_documents_never_claim_more_than_the_record(): void
    {
        $this->ceo();
        $paid = $this->income('LSIT-AGENCY', '100.00', 'Graphic Design')->json('data.id');
        $pend = $this->expense('LSIT-AGENCY', '9000.00')->json('data.id');
        $this->assertTrue($this->getJson(self::API."/transactions/$paid/document")->json('data.is_proof_of_payment'));
        $this->assertSame('money_receipt', $this->getJson(self::API."/transactions/$paid/document")->json('data.type'));
        $d = $this->getJson(self::API."/transactions/$pend/document")->json('data');
        $this->assertFalse($d['is_proof_of_payment']);
        $this->assertSame('pending_approval', $d['status_note']);
        $this->assertSame('expense_voucher', $d['type']);
    }

    public function test_recurring_creates_one_draft_per_due_date_and_never_posts(): void
    {
        $this->ceo();
        $r = $this->postJson(self::API.'/recurring-expenses', ['company' => $this->company('LSIT-AGENCY')->uuid, 'title' => 'Office rent', 'amount' => '15000.00', 'frequency' => 'monthly', 'next_due' => '2026-11-01',
            'category_id' => $this->cat('LSIT-AGENCY', 'expense', 'Office Rent')->uuid, 'account_id' => $this->acc('LSIT-AGENCY')->uuid])->assertCreated();
        $made = $this->postJson(self::API.'/recurring-expenses/generate')->json('data.drafts_created');
        $this->assertGreaterThanOrEqual(2, $made);
        $drafts = SimpleEntry::withoutGlobalScopes()->where('recurring_id', $r->json('data.id') ? '>' : '>', 0);
        $this->assertSame(0, (clone $drafts)->where('status', '!=', 'draft')->count());
        $this->assertSame($made, (clone $drafts)->count());
        $this->assertSame(0, $this->postJson(self::API.'/recurring-expenses/generate')->json('data.drafts_created'));
        $this->assertSame($made, SimpleEntry::withoutGlobalScopes()->where('recurring_id', '>', 0)->count());
        $this->assertSame('0.00', $this->sum()['amounts']['expenses']);
    }

    public function test_reports_reconcile_with_the_summary_and_show_pending_separately(): void
    {
        $this->ceo();
        $this->income('LSIT-AGENCY', '1000.00', 'Graphic Design')->assertCreated();
        $this->income('LSIT-AGENCY', '500.00', 'Website Development', ['received' => '200.00'])->assertCreated();
        $this->expense('LSIT-AGENCY', '400.00')->assertCreated();
        $this->expense('LSIT-AGENCY', '7000.00', 'Fuel')->assertCreated();
        $this->income('LSIT-AGENCY', '50.00', 'Graphic Design', ['action' => 'draft'])->assertCreated();
        foreach (['category', 'company', 'branch', 'manager', 'account'] as $g) {
            $t = $this->getJson(self::API."/reports?group=$g&range=all_time")->assertOk()->json('totals');
            $s = $this->sum()['amounts'];
            $this->assertSame($s['billed'], $t['earned_income'], $g);
            $this->assertSame($s['collected'], $t['receipts'], $g);
            $this->assertSame($s['expenses'], $t['expenses'], $g);
            $this->assertSame('7000.00', $t['pending_expenses'], $g);
            $this->assertSame('50.00', $t['draft_income'], $g);
        }
        $this->assertNull($this->getJson(self::API.'/reports?group=category&range=all_time')->json('totals.profit'));
    }

    public function test_cache_is_invalidated_and_scopes_do_not_leak(): void
    {
        $this->ceo();
        $this->income('LSIT-AGENCY', '100.00', 'Graphic Design')->assertCreated();
        $this->assertSame('100.00', $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.amounts.collected'));
        $this->income('LSIT-AGENCY', '25.00', 'Graphic Design')->assertCreated();
        $this->assertSame('125.00', $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.amounts.collected'));
        $this->expense('LSIT-AGENCY', '9000.00')->assertCreated();
        $this->assertSame(1, $this->getJson('/api/v1/ceo/overview?range=all_time')->json('simple.pending_requests.count'));
        $mgr = $this->makeUser('it@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT'));
        $this->actingAs($mgr);
        $this->getJson('/api/v1/ceo/overview?range=all_time')->assertStatus(403);
        $d = $this->getJson(self::API.'/dashboard')->json('data');
        $this->assertSame('0.00', $d['month']['collected']);
        $this->assertSame(0, $d['pending_requests']['count']);
        $this->assertSame(0, $this->getJson(self::API.'/reports?group=company&range=all_time')->json('totals.expenses') === '0.00' ? 0 : 1);
    }

    public function test_every_action_is_audited_and_the_chain_verifies(): void
    {
        $this->ceo();
        $id = $this->expense('LSIT-AGENCY', '9000.00')->json('data.id');
        $this->postJson(self::API."/transactions/$id/approve")->assertOk();
        $actions = \App\Models\AuditLog::query()->pluck('action')->all();
        foreach (['finance.expense.draft_created', 'finance.expense.approval_required', 'finance.expense.approved', 'finance.expense.posted'] as $a) {
            $this->assertContains($a, $actions);
        }
        $this->assertNull(app(\App\Services\AuditLogger::class)->verify());
    }

    public function test_guests_and_employees_are_refused(): void
    {
        $this->getJson(self::API.'/transactions')->assertStatus(401);
        $this->actingAs($this->makeUser('emp@example.test', 'employee', AccessService::COMPANY, $this->company('LSIT-AGENCY')));
        $this->getJson(self::API.'/transactions')->assertStatus(403);
        $this->postJson(self::API.'/income', [])->assertStatus(403);
    }
}
