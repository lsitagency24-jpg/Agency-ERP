<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Exams and results (LSIT-010F-01). Additive only. Marks are exact decimals (2 places); no floats. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_exam_categories', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('code', 30);
            $t->string('name', 120);
            $t->string('name_bn', 120)->nullable();
            $t->string('status', 10)->default('active'); // active | archived
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->json('course_ids')->nullable();      // null = every course; else course uuids
            $t->json('defaults')->nullable();        // pass_percent, components template
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });

        Schema::create('edu_grading_policies', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('name', 120);
            $t->string('status', 10)->default('active'); // active | archived
            $t->date('effective_from')->nullable();
            $t->boolean('is_default')->default(false);
            $t->json('course_ids')->nullable();
            $t->timestamps();
        });

        Schema::create('edu_grading_ranges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('policy_id')->constrained('edu_grading_policies')->cascadeOnDelete();
            $t->decimal('min_percent', 5, 2);
            $t->decimal('max_percent', 5, 2); // upper bound is exclusive, except the range that ends at 100 (inclusive)
            $t->string('grade', 12);
            $t->decimal('grade_point', 4, 2)->nullable();
            $t->boolean('is_pass')->default(true);
            $t->unsignedSmallInteger('sort_order')->default(0);
        });

        Schema::create('edu_exams', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('course_id')->constrained('courses');
            $t->foreignId('batch_id')->constrained('class_batches');
            $t->foreignId('category_id')->nullable()->constrained('edu_exam_categories')->nullOnDelete();
            $t->foreignId('grading_policy_id')->nullable()->constrained('edu_grading_policies')->nullOnDelete();
            $t->string('code', 40);
            $t->string('name', 160);
            $t->date('exam_date');
            $t->string('start_time', 5)->nullable();
            $t->string('end_time', 5)->nullable();
            $t->string('venue', 120)->nullable();
            $t->foreignId('examiner_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->decimal('pass_percent', 5, 2)->default(40);
            $t->text('instructions')->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('draft');            // draft | scheduled | in_progress | completed | cancelled
            $t->string('result_status', 12)->default('not_started'); // not_started | entry | submitted | review | returned | approved | published
            $t->json('snapshot')->nullable();                       // finalized components, grading ranges, pass rules
            $t->timestamp('finalized_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->foreignId('retake_of_exam_id')->nullable()->constrained('edu_exams')->nullOnDelete();
            $t->string('attempt_type', 12)->default('regular');     // regular | retake | improvement
            $t->unsignedSmallInteger('attempt_no')->default(1);
            $t->foreignId('submitted_by')->nullable()->constrained('users');
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users');
            $t->timestamp('published_at')->nullable();
            $t->unsignedInteger('version')->default(1);             // optimistic lock for concurrent edits
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->index(['company_id', 'branch_id', 'exam_date']);
            $t->index(['batch_id', 'exam_date']);
        });

        Schema::create('edu_exam_components', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('edu_exams')->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('kind', 12)->default('custom'); // theory | practical | viva | assignment | project | custom
            $t->decimal('max_marks', 7, 2);
            $t->decimal('pass_marks', 7, 2)->nullable();
            $t->boolean('required')->default(true);
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->foreignId('examiner_employee_id')->nullable()->constrained('employees')->nullOnDelete();
        });

        Schema::create('edu_exam_roster', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('edu_exams')->cascadeOnDelete();
            $t->foreignId('student_id')->constrained('edu_students');
            $t->string('student_code', 30);
            $t->string('student_name', 160);
            $t->string('enrollment_status', 12)->nullable();
            $t->boolean('eligible')->default(true);
            $t->string('attendance', 10)->nullable(); // present | absent | excused | null = not marked
            $t->string('remarks', 255)->nullable();
            $t->string('removed_reason', 255)->nullable();
            $t->unique(['exam_id', 'student_id']);
        });

        Schema::create('edu_exam_marks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('edu_exams')->cascadeOnDelete();
            $t->foreignId('student_id')->constrained('edu_students');
            $t->foreignId('component_id')->constrained('edu_exam_components')->cascadeOnDelete();
            $t->string('attendance', 10)->nullable(); // component level: present | absent | excused | null
            $t->decimal('marks', 7, 2)->nullable();   // null = not entered (never silently zero)
            $t->timestamps();
            $t->unique(['exam_id', 'student_id', 'component_id'], 'exam_mark_unique');
        });

        Schema::create('edu_exam_results', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->string('reference', 80)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('exam_id')->constrained('edu_exams');
            $t->foreignId('student_id')->constrained('edu_students');
            $t->unsignedSmallInteger('revision')->default(1);
            $t->boolean('is_current')->default(true);
            $t->string('outcome', 12);   // pass | fail | absent
            $t->string('attendance', 10)->nullable();
            $t->decimal('obtained', 8, 2)->nullable();
            $t->decimal('maximum', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->string('grade', 12)->nullable();
            $t->decimal('grade_point', 4, 2)->nullable();
            $t->json('components'); // per component marks as published (history is kept in each revision)
            $t->foreignId('correction_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['exam_id', 'student_id', 'revision']);
            $t->index(['exam_id', 'is_current']);
        });

        Schema::create('edu_exam_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('edu_exams')->cascadeOnDelete();
            $t->string('action', 16);
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12)->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('edu_exam_schedule_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('edu_exams')->cascadeOnDelete();
            $t->date('old_date');
            $t->string('old_start', 5)->nullable();
            $t->string('old_end', 5)->nullable();
            $t->date('new_date');
            $t->string('new_start', 5)->nullable();
            $t->string('new_end', 5)->nullable();
            $t->string('reason', 255);
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('edu_exam_corrections', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('exam_id')->constrained('edu_exams');
            $t->foreignId('student_id')->constrained('edu_students');
            $t->foreignId('result_id')->constrained('edu_exam_results');
            $t->string('reason', 255);
            $t->json('changes'); // [{component_id, name, from, to}]
            $t->string('status', 10)->default('pending'); // pending | approved | rejected
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->foreignId('new_result_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['edu_exam_corrections', 'edu_exam_schedule_changes', 'edu_exam_reviews', 'edu_exam_results', 'edu_exam_marks', 'edu_exam_roster', 'edu_exam_components', 'edu_exams', 'edu_grading_ranges', 'edu_grading_policies', 'edu_exam_categories'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
