<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    protected $table = 'edu_attendance_records';

    protected $fillable = ['session_id', 'student_id', 'status', 'note'];
}
