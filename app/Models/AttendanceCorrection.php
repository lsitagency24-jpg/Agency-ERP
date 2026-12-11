<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;

class AttendanceCorrection extends Model
{
    use HasUuid;

    protected $table = 'edu_attendance_corrections';

    protected $fillable = ['company_id', 'branch_id', 'session_id', 'requested_by', 'reason', 'changes', 'status', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'decided_at' => 'datetime'];
    }
}
