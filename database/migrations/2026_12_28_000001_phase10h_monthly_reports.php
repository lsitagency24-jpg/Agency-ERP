<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Monthly management report (LSIT-010H-01). Additive only. Template versions and submissions are immutable by service rule. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mr_templates', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('name', 120);
            $t->unsignedTinyInteger('deadline_day')->nullable(); // day of the next month; null = no deadline configured (never invented)
            $t->timestamps();
            $t->unique('company_id');
        });

        Schema::create('mr_template_versions', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('template_id')->constrained('mr_templates')->cascadeOnDelete();
            $t->unsignedSmallInteger('version');
            $t->json('structure');                       // sections, columns, rows, calculations (data, never code)
            $t->string('status', 10)->default('published'); // published | archived
            $t->foreignId('published_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['template_id', 'version']);
        });

        Schema::create('mr_reports', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->string('reference', 40)->unique();
            $t->foreignId('template_version_id')->constrained('mr_template_versions');
            $t->string('status', 12)->default('draft'); // draft | submitted | under_review | corrected | approved | archived
            $t->json('data');                            // current values: section -> rows -> cells (money in integer minor units)
            $t->json('sources');                         // "section.row.col" -> system | manual | ceo | unavailable
            $t->unsignedSmallInteger('revision')->default(0); // number of CEO corrections
            $t->unsignedInteger('lock_version')->default(1);  // optimistic concurrency for drafts
            $t->date('period_from');
            $t->date('period_to');
            $t->timestamp('refreshed_at')->nullable();
            $t->foreignId('prepared_by')->nullable()->constrained('users');
            $t->foreignId('responsible_user_id')->nullable()->constrained('users');
            $t->foreignId('submitted_by')->nullable()->constrained('users');
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->string('active_key', 60)->nullable()->unique(); // company:branch:year:month while not archived: one official report per period
            $t->timestamps();
            $t->index(['company_id', 'year', 'month']);
            $t->index(['branch_id', 'status']);
        });

        Schema::create('mr_report_assignees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('mr_reports')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users');
            $t->foreignId('added_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['report_id', 'user_id']);
        });

        Schema::create('mr_report_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->unique()->constrained('mr_reports');
            $t->json('snapshot');                        // the exact submitted values (never updated)
            $t->json('sources');
            $t->json('structure');                       // the exact layout at submission
            $t->json('declarations')->nullable();       // the checklist the manager ticked at submission
            $t->string('sha256', 64);
            $t->foreignId('submitted_by')->constrained('users');
            $t->string('idempotency_key', 80)->nullable();
            $t->timestamp('submitted_at');
        });

        Schema::create('mr_report_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('mr_reports');
            $t->unsignedSmallInteger('revision');
            $t->foreignId('user_id')->constrained('users');
            $t->string('reason', 255);
            $t->json('changes');                         // [{path, old, new}]
            $t->json('data');                            // full values after this revision
            $t->json('sources');
            $t->timestamp('created_at');
            $t->unique(['report_id', 'revision']);
        });

        Schema::create('mr_report_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('mr_reports');
            $t->foreignId('user_id')->constrained('users');
            $t->text('body');
            $t->timestamp('created_at');
        });

        Schema::create('mr_report_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('mr_reports');
            $t->string('action', 40);
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at');
            $t->index(['report_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['mr_report_events', 'mr_report_comments', 'mr_report_revisions', 'mr_report_submissions', 'mr_report_assignees', 'mr_reports', 'mr_template_versions', 'mr_templates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
