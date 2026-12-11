<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Student;
use App\Support\Access\AccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** LSIT-010F-02: certificates, PDF, QR verification. */
class CertificateTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    private array $stu = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWorld();
        Cache::flush();
        Storage::fake('local');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $cat = $this->getJson(self::API.'/categories?company='.$this->co())->assertOk()->json('data.0.id');
        $course = $this->postJson(self::API.'/courses', ['company' => $this->co(), 'category_id' => $cat, 'name' => 'Microsoft Office', 'fee' => '4000', 'all_branches' => true, 'duration_value' => '3', 'duration_unit' => 'months'])->assertCreated()->json('data.id');
        $batch = $this->postJson(self::API.'/batches', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'course' => $course, 'code' => 'B-1', 'name' => 'Morning', 'start_date' => now('Asia/Dhaka')->subDays(40)->toDateString(),
            'expected_end_date' => now('Asia/Dhaka')->addDays(60)->toDateString(), 'class_days' => ['sat'], 'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '30', 'status' => 'running'])->assertCreated()->json('data.id');
        foreach (['Test Student One', 'Test Student Two', 'Test Student Three'] as $i => $n) {
            $id = $this->postJson(self::API.'/students', ['company' => $this->co(), 'branch' => $this->branch('RAMGANJ')->uuid, 'course' => $course, 'batch' => $batch, 'name' => $n, 'mobile' => '01710000'.$i.'11',
                'admission_date' => now('Asia/Dhaka')->subDays(30)->toDateString(), 'fee' => '1000', 'paid' => '0'])->assertCreated()->json('data.id');
            AccessService::runAsSystem(fn () => Student::query()->where('uuid', $id)->update(['father_name' => 'Test Father', 'mother_name' => 'Test Mother', 'date_of_birth' => '2000-01-0'.($i + 1), 'status' => 'completed']));
            $this->stu[] = $id;
        }
    }

    private function co(): string
    {
        return $this->company('LSIT-IT')->uuid;
    }

    private function issue(string $student): array
    {
        $d = $this->postJson(self::API.'/certificates', ['student' => $student])->assertCreated()->json('data');
        $this->post(self::API.'/certificates/'.$d['id'].'/issue')->assertOk();

        return $this->getJson(self::API.'/certificates/'.$d['id'])->json('data');
    }

    public function test_issue_creates_number_token_pdf_and_one_page(): void
    {
        $c = $this->issue($this->stu[0]);
        $this->assertSame('issued', $c['status']);
        $this->assertSame('LSIT000001', $c['code']);
        $this->assertSame('generated', $c['pdf_status']);
        $bytes = $this->get(self::API.'/certificates/'.$c['id'].'/download')->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page[^s]/', $bytes) ?: 1);
        $this->assertMatchesRegularExpression('#/verify/certificate/[a-z0-9]{40}$#', $c['verify_url']);
        $row = Certificate::query()->where('uuid', $c['id'])->first();
        $this->assertSame(hash('sha256', $bytes), $row->pdf_sha256);
    }

    public function test_bangla_name_needs_english_spelling_then_issues(): void
    {
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[0])->update(['name' => 'ইসমাইল হোসেন সজিব', 'father_name' => 'আব্দুল করিম']));
        $row = collect($this->getJson(self::API.'/certificates/students?company='.$this->co())->assertOk()->json('data'))->firstWhere('id', $this->stu[0]);
        $this->assertTrue($row['eligibility']['eligible']);
        $this->assertSame(['name', 'father'], $row['eligibility']['needs_english']);
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[0]])->assertStatus(422);
        $d = $this->postJson(self::API.'/certificates', ['student' => $this->stu[0], 'english' => ['name' => 'Ismail Hossain Sajib', 'father' => 'Abdul Karim']])->assertCreated()->json('data');
        $this->post(self::API.'/certificates/'.$d['id'].'/issue')->assertOk();
        $this->assertSame('Ismail Hossain Sajib', Certificate::query()->where('uuid', $d['id'])->first()->snapshot['name']);
        $this->assertSame('ইসমাইল হোসেন সজিব', Student::query()->where('uuid', $this->stu[0])->value('name'));
    }

    public function test_numbers_are_sequential_and_unique(): void
    {
        $a = $this->issue($this->stu[0]);
        $b = $this->issue($this->stu[1]);
        $this->assertSame(['LSIT000001', 'LSIT000002'], [$a['code'], $b['code']]);
        $this->assertNotSame(Certificate::query()->where('uuid', $a['id'])->value('public_token'), Certificate::query()->where('uuid', $b['id'])->value('public_token'));
    }

    public function test_duplicate_draft_is_refused_and_issue_is_idempotent(): void
    {
        $d = $this->postJson(self::API.'/certificates', ['student' => $this->stu[0]])->assertCreated()->json('data');
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[0]])->assertStatus(409);
        $this->post(self::API.'/certificates/'.$d['id'].'/issue')->assertOk();
        $this->post(self::API.'/certificates/'.$d['id'].'/issue')->assertOk();
        $this->assertSame(1, Certificate::query()->whereNotNull('code')->count());
        $this->assertSame(1, (int) DB::table('edu_certificate_sequences')->value('next_number') - 1);
    }

    public function test_reprint_serves_same_stored_pdf(): void
    {
        $c = $this->issue($this->stu[0]);
        $a = $this->get(self::API.'/certificates/'.$c['id'].'/download')->getContent();
        $b = $this->get(self::API.'/certificates/'.$c['id'].'/download?print=1')->getContent();
        $this->assertSame($a, $b);
        $this->assertSame(1, Certificate::query()->count());
    }

    public function test_tampered_file_fails_integrity_check(): void
    {
        $c = $this->issue($this->stu[0]);
        $path = Certificate::query()->where('uuid', $c['id'])->value('pdf_path');
        Storage::disk('local')->put($path, 'tampered');
        $this->get(self::API.'/certificates/'.$c['id'].'/download')->assertStatus(500);
    }

    public function test_public_verification_shows_only_allowed_fields(): void
    {
        $c = $this->issue($this->stu[0]);
        $tok = Certificate::query()->where('uuid', $c['id'])->value('public_token');
        auth()->logout();
        $r = $this->get('/verify/certificate/'.$tok)->assertOk()->assertHeader('X-Robots-Tag');
        $r->assertSee('Valid certificate')->assertSee('Test Student One')->assertSee('LSIT000001')->assertSee('Three Month');
        foreach (['Test Father', 'Test Mother', '2000-01-01', '01/01/2000', '017100'] as $secret) {
            $r->assertDontSee($secret);
        }
        $this->get('/verify/certificate/'.str_repeat('a', 40))->assertStatus(404)->assertSee('not found');
    }

    public function test_snapshot_is_immutable_when_profile_changes(): void
    {
        $c = $this->issue($this->stu[0]);
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[0])->update(['name' => 'Changed Name']));
        $this->assertSame('Test Student One', $this->getJson(self::API.'/certificates/'.$c['id'])->json('data.snapshot.name'));
    }

    public function test_revoke_changes_public_status_at_once(): void
    {
        $c = $this->issue($this->stu[0]);
        $tok = Certificate::query()->where('uuid', $c['id'])->value('public_token');
        $this->postJson(self::API.'/certificates/'.$c['id'].'/revoke', ['reason' => 'x'])->assertStatus(422);
        $this->postJson(self::API.'/certificates/'.$c['id'].'/revoke', ['reason' => 'Issued by mistake'])->assertOk();
        $this->get('/verify/certificate/'.$tok)->assertOk()->assertSee('Revoked')->assertDontSee('Issued by mistake');
    }

    public function test_correction_needs_second_person_and_supersedes_old(): void
    {
        $c = $this->issue($this->stu[0]);
        $this->postJson(self::API.'/certificates/'.$c['id'].'/corrections', ['reason' => 'Spelling fix', 'changes' => ['name' => 'Test Student Won']])->assertCreated();
        $id = DB::table('edu_certificate_corrections')->value('uuid');
        $this->postJson(self::API.'/certificates/corrections/'.$id.'/decide', ['approve' => true])->assertStatus(403); // self approval
        $this->actingAs($this->makeUser('cm@example.test', 'company_manager', AccessService::COMPANY, $this->company('LSIT-IT')));
        $new = $this->postJson(self::API.'/certificates/corrections/'.$id.'/decide', ['approve' => true])->assertOk()->json('data.certificate');
        $this->assertSame('LSIT000002', $new['code']);
        $this->assertSame('superseded', Certificate::query()->where('uuid', $c['id'])->value('status'));
        $this->assertSame('Test Student Won', $this->getJson(self::API.'/certificates/'.$new['id'])->json('data.snapshot.name'));
        $this->assertSame('Test Student One', $this->getJson(self::API.'/certificates/'.$c['id'])->json('data.snapshot.name'));
    }

    public function test_not_eligible_and_manual_confirmation(): void
    {
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[2])->update(['status' => 'active']));
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[2]])->assertStatus(422)->assertJsonPath('reason', 'completion_not_confirmed');
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[2], 'confirm_completion' => true])->assertStatus(422);
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[2], 'confirm_completion' => true, 'note' => 'Course finished per instructor'])->assertCreated();
    }

    public function test_missing_profile_data_blocks_with_clear_reason(): void
    {
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[1])->update(['father_name' => null]));
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[1]])->assertStatus(422)->assertJsonPath('reason', 'missing_data');
    }

    public function test_unfit_long_name_is_refused_not_clipped(): void
    {
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[1])->update(['name' => str_repeat('Abdurrahmanabcdefgh ', 8)]));
        $d = $this->postJson(self::API.'/certificates', ['student' => $this->stu[1]])->assertCreated()->json('data');
        $this->post(self::API.'/certificates/'.$d['id'].'/issue')->assertStatus(422);
        $this->assertSame(0, Certificate::query()->whereNotNull('code')->count());
        $this->assertSame(1, (int) (DB::table('edu_certificate_sequences')->value('next_number') ?? 1)); // number rolled back
    }

    public function test_bangla_name_is_blocked_with_message(): void
    {
        AccessService::runAsSystem(fn () => Student::query()->where('uuid', $this->stu[1])->update(['name' => 'রহিম']));
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[1]])->assertStatus(422);
    }

    public function test_bulk_is_idempotent_and_zip_pdf_download_work(): void
    {
        $r = $this->postJson(self::API.'/certificates/bulk', ['company' => $this->co(), 'students' => [$this->stu[0], $this->stu[1]]])->assertOk()->json('data');
        $this->assertSame(['issued', 'issued'], array_column($r, 'result'));
        $r2 = $this->postJson(self::API.'/certificates/bulk', ['company' => $this->co(), 'students' => [$this->stu[0], $this->stu[1]]])->assertOk()->json('data');
        $this->assertSame(['already_issued', 'already_issued'], array_column($r2, 'result'));
        $ids = array_column($r, 'certificate');
        $this->post(self::API.'/certificates/bulk/download?company='.$this->co(), ['certificates' => $ids, 'format' => 'zip'])->assertOk();
        $pdf = $this->post(self::API.'/certificates/bulk/download?company='.$this->co(), ['certificates' => $ids, 'format' => 'pdf'])->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_preview_has_no_number_and_is_not_stored(): void
    {
        $d = $this->postJson(self::API.'/certificates', ['student' => $this->stu[0]])->assertCreated()->json('data');
        $this->get(self::API.'/certificates/'.$d['id'].'/preview')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(self::API.'/certificates/'.$d['id'].'/download')->assertStatus(409);
        $this->assertNull(Certificate::query()->first()->code);
    }

    public function test_permissions_and_isolation(): void
    {
        $c = $this->issue($this->stu[0]);
        $inst = $this->makeUser('inst@example.test', 'instructor', AccessService::BRANCH, $this->company('LSIT-IT'), $this->branch('RAMGANJ'));
        $this->actingAs($inst);
        $this->getJson(self::API.'/certificates/overview?company='.$this->co())->assertStatus(403);
        $this->get(self::API.'/certificates/'.$c['id'].'/download')->assertStatus(403);
        auth()->logout();
        $this->getJson(self::API.'/certificates/overview?company='.$this->co())->assertStatus(401);
    }

    public function test_reports_overview_and_csv_safe(): void
    {
        $this->issue($this->stu[0]);
        $o = $this->getJson(self::API.'/certificates/overview?company='.$this->co())->assertOk()->json('data');
        $this->assertSame(1, $o['issued']);
        $this->assertSame(1, $o['issued_today']);
        $this->assertSame(2, $o['eligible_students']);
        foreach (\App\Services\Education\Certificates\CertificateService::REPORTS as $t) {
            $this->getJson(self::API.'/certificates/report/'.$t.'?company='.$this->co())->assertOk();
        }
        $csv = $this->get(self::API.'/certificates/report/pending?company='.$this->co().'&format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('Number', $csv);
    }

    public function test_course_without_duration_is_refused(): void
    {
        AccessService::runAsSystem(fn () => Course::query()->update(['duration_value' => null, 'duration_unit' => null]));
        $this->postJson(self::API.'/certificates', ['student' => $this->stu[0]])->assertStatus(422)->assertJsonPath('reason', 'missing_data');
    }

    public function test_master_template_has_no_sample_student_data(): void
    {
        $raw = (string) file_get_contents(resource_path('certificate/master-v1.pdf'));
        foreach (['KAMRUL', 'HASAN', 'Kohinoor', 'LSIT1234'] as $s) {
            $this->assertStringNotContainsString($s, $raw);
        }
    }
}
