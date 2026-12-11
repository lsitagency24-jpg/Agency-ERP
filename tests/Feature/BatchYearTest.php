<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsWorld;
use Tests\TestCase;

/** An impossible year (typo such as 0206) is refused for batch dates. */
class BatchYearTest extends TestCase
{
    use BuildsWorld, RefreshDatabase;

    public function test_batch_with_year_0206_is_refused(): void
    {
        $this->seedWorld();
        $this->actingAs($this->makeUser('ceo@example.test', 'ceo'));
        $co = $this->company('LSIT-IT')->uuid;
        $cat = $this->getJson('/api/v1/education/categories?company='.$co)->json('data.0.id');
        $course = $this->postJson('/api/v1/education/courses', ['company' => $co, 'category_id' => $cat, 'name' => 'X', 'fee' => '100', 'all_branches' => true])->json('data.id');
        $body = ['company' => $co, 'branch' => $this->branch('RAMGANJ')->uuid, 'course' => $course, 'code' => 'B-9', 'name' => 'Evening', 'start_date' => '0206-11-03', 'expected_end_date' => '2027-03-30',
            'class_days' => ['tue'], 'class_time_start' => '10:00', 'class_time_end' => '12:00', 'capacity' => '15', 'status' => 'running'];
        $this->postJson('/api/v1/education/batches', $body)->assertStatus(422);
        $this->postJson('/api/v1/education/batches', ['start_date' => '2026-11-03'] + $body)->assertCreated();
    }
}
