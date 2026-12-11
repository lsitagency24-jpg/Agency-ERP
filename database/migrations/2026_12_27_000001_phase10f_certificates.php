<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Certificates (LSIT-010F-02). Additive only. Public tokens and certificate numbers are unique; one live certificate per student+course. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_certificate_templates', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('name', 120);
            $t->string('status', 10)->default('active'); // active | archived
            $t->timestamps();
        });

        Schema::create('edu_certificate_template_versions', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('template_id')->constrained('edu_certificate_templates')->cascadeOnDelete();
            $t->unsignedSmallInteger('version')->default(1);
            $t->string('source', 255);                 // "resource:certificate/master-v1.pdf" or a private-disk path
            $t->string('sha256', 64);
            $t->json('layout');                        // field coordinates, QR placement
            $t->string('status', 10)->default('active'); // active | archived
            $t->boolean('is_locked')->default(false);  // the built-in master cannot be edited
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['template_id', 'version']);
        });

        Schema::create('edu_certificate_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('prefix', 12)->default('LSIT');
            $t->unsignedTinyInteger('padding')->default(6);
            $t->unsignedBigInteger('next_number')->default(1);
            $t->json('policy')->nullable();   // eligibility and approval policy (no invented thresholds)
            $t->timestamps();
            $t->unique('company_id');
        });

        Schema::create('edu_certificates', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->constrained('branches');
            $t->foreignId('student_id')->constrained('edu_students');
            $t->foreignId('course_id')->constrained('courses');
            $t->foreignId('batch_id')->nullable()->constrained('class_batches')->nullOnDelete();
            $t->foreignId('template_version_id')->nullable()->constrained('edu_certificate_template_versions')->nullOnDelete();
            $t->string('code', 40)->nullable()->unique();          // public number, assigned at issue
            $t->string('public_token', 64)->nullable()->unique();  // random, QR URL only
            $t->string('status', 20)->default('draft');            // draft | awaiting_approval | issued | superseded | revoked
            $t->string('pdf_status', 10)->default('pending');      // pending | generated | failed
            $t->date('issue_date')->nullable();
            $t->json('snapshot')->nullable();                      // immutable data printed on the certificate
            $t->json('eligibility')->nullable();                   // evidence at the time of approval
            $t->string('pdf_path', 255)->nullable();
            $t->string('pdf_sha256', 64)->nullable();
            $t->unsignedInteger('pdf_size')->nullable();
            $t->string('pdf_error', 255)->nullable();
            $t->unsignedSmallInteger('version')->default(1);
            $t->foreignId('supersedes_id')->nullable()->constrained('edu_certificates')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('issued_by')->nullable()->constrained('users');
            $t->timestamp('issued_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users');
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 255)->nullable();          // internal only, never public
            $t->unsignedBigInteger('active_key')->nullable()->unique(); // = student id while draft/awaiting/issued; blocks duplicates
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'branch_id', 'issue_date']);
        });

        Schema::create('edu_certificate_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('certificate_id')->constrained('edu_certificates')->cascadeOnDelete();
            $t->string('action', 24);        // draft, submit, approve, issue, download, reprint, correct, supersede, revoke, pdf_failed
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('edu_certificate_corrections', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('certificate_id')->constrained('edu_certificates');
            $t->string('reason', 255);
            $t->json('changes')->nullable();
            $t->string('status', 10)->default('pending'); // pending | approved | rejected
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->foreignId('new_certificate_id')->nullable()->constrained('edu_certificates')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['edu_certificate_corrections', 'edu_certificate_events', 'edu_certificates', 'edu_certificate_sequences', 'edu_certificate_template_versions', 'edu_certificate_templates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
