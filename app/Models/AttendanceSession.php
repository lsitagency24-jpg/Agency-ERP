<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * One class taken: batch + date + slot. Deliberately NOT company-scoped by a global scope: instructors see only their own
 * batches, so AttendanceService applies the company, branch and own-batch rules to every query.
 */
class AttendanceSession extends Model
{
    use HasUuid;

    protected $table = 'edu_attendance_sessions';

    protected $fillable = ['company_id', 'branch_id', 'course_id', 'batch_id', 'session_date', 'slot', 'status', 'instructor_employee_id', 'taken_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'review_note', 'note'];

    protected function casts(): array
    {
        return ['session_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }
}
