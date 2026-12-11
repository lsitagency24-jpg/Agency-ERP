<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Student attendance (LSIT-010E): one session per batch, date and class slot; one record per student. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_attendance_sessions', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('course_id')->constrained('courses');
            $t->foreignId('batch_id')->constrained('class_batches');
            $t->date('session_date');
            $t->string('slot', 12)->default('main'); // main | s2 | s3 (more than one class a day)
            $t->string('status', 12)->default('draft'); // draft | submitted | reviewed | returned
            $t->foreignId('instructor_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('taken_by')->nullable()->constrained('users');
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['batch_id', 'session_date', 'slot'], 'att_session_unique');
            $t->index(['company_id', 'session_date']);
            $t->index(['branch_id', 'session_date']);
        });

        Schema::create('edu_attendance_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('session_id')->constrained('edu_attendance_sessions')->cascadeOnDelete();
            $t->foreignId('student_id')->constrained('edu_students');
            $t->string('status', 8); // present | absent | late | leave
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['session_id', 'student_id'], 'att_record_unique');
            $t->index('student_id');
        });

        Schema::create('edu_attendance_corrections', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('session_id')->constrained('edu_attendance_sessions')->cascadeOnDelete();
            $t->foreignId('requested_by')->constrained('users');
            $t->string('reason', 255);
            $t->json('changes'); // [{student_id, student_code, from, to}]
            $t->string('status', 10)->default('pending'); // pending | approved | rejected
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('edu_attendance_corrections');
        Schema::dropIfExists('edu_attendance_records');
        Schema::dropIfExists('edu_attendance_sessions');
    }
};
