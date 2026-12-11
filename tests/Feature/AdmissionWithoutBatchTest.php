<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** A student can be admitted without a batch and given one later; the list can show who is waiting. */
class AdmissionWithoutBatchTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    private const API = '/api/v1/education';

    public function test_admit_without_batch_then_give_batch_later(): void
    {
        $this->seedWorld();
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $co = $this->company('LSIT-IT')->uuid;
        $branch = $this->branch('RAMGANJ')->uuid;
        $cat = $this->getJson(self::API.'/categories?company='.$co)->json('data.0.id');
        $course = $this->postJson(self::API.'/courses', ['company' => $co, 'category_id' => $cat, 'name' => 'Office', 'fee' => '4000', 'all_branches' => true])->json('data.id');
        $sid = $this->postJson(self::API.'/students', ['company' => $co, 'branch' => $branch, 'course' => $course, 'name' => 'No Batch Yet', 'mobile' => '01712345678',
            'admission_date' => now('Asia/Dhaka')->toDateString(), 'fee' => '1000', 'paid' => '0'])->assertCreated()->assertJsonPath('data.batch', null)->json('data.id');
        $this->getJson(self::API.'/students?company='.$co.'&no_batch=1')->assertOk()->assertJsonCount(1, 'data');

        $batch = $this->postJson(self::API.'/batches', ['company' => $co, 'branch' => $branch, 'course' => $course, 'code' => 'B-1', 'name' => 'Evening', 'start_date' => now('Asia/Dhaka')->toDateString(),
            'expected_end_date' => now('Asia/Dhaka')->addDays(60)->toDateString(), 'class_days' => ['sat'], 'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '15', 'status' => 'running'])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/students/'.$sid, ['batch' => $batch])->assertOk()->assertJsonPath('data.batch.id', $batch);
        $this->getJson(self::API.'/students?company='.$co.'&no_batch=1')->assertOk()->assertJsonCount(0, 'data');
    }
}
