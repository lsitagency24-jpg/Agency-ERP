<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 05 (additive): categories, payment accounts, attachments, recurring templates, numbering, history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simple_categories', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->string('kind', 10); // income | expense
            $t->foreignId('parent_id')->nullable()->constrained('simple_categories');
            $t->string('name', 80);
            $t->string('name_bn', 120)->nullable();
            $t->string('description', 255)->nullable();
            $t->string('reporting_group', 60)->nullable();
            $t->string('source_module', 40)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('status', 10)->default('active'); // active | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'kind', 'parent_id', 'name'], 'simple_cat_unique');
        });

        Schema::create('simple_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->string('name', 80);
            $t->string('name_bn', 120)->nullable();
            $t->string('type', 20); // cash | office_cash | petty_cash | bank | bkash | nagad | rocket | other
            $t->string('currency', 3)->default('BDT');
            $t->bigInteger('opening_minor')->default(0);
            $t->string('status', 10)->default('active'); // active | archived
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });

        Schema::table('simple_entries', function (Blueprint $t) {
            $t->string('txn_no', 30)->nullable();
            $t->foreignId('category_id')->nullable()->constrained('simple_categories');
            $t->foreignId('subcategory_id')->nullable()->constrained('simple_categories');
            $t->string('nature', 24)->default('earned'); // income: earned|customer_advance|client_funds|government_fees|other_receipt; expense: expense
            $t->foreignId('account_id')->nullable()->constrained('simple_accounts');
            $t->string('payment_method', 20)->nullable();
            $t->string('reference', 80)->nullable();
            $t->string('idempotency_key', 64)->nullable();
            $t->foreignId('corrects_id')->nullable()->constrained('simple_entries');
            $t->string('approval', 12)->default('none'); // none | pending | approved | rejected
            $t->string('approval_note', 255)->nullable();
            $t->json('policy_snapshot')->nullable();
            $t->boolean('split_flag')->default(false);
            $t->foreignId('recurring_id')->nullable();
            $t->date('recurring_due')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->unique(['company_id', 'txn_no'], 'simple_txn_unique');
            $t->unique(['company_id', 'idempotency_key'], 'simple_idem_unique');
            $t->unique(['recurring_id', 'recurring_due'], 'simple_recurring_unique');
        });

        Schema::table('simple_payments', function (Blueprint $t) {
            $t->foreignId('account_id')->nullable()->constrained('simple_accounts');
            $t->string('payment_method', 20)->nullable();
        });

        Schema::create('simple_attachments', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('simple_entry_id')->constrained('simple_entries');
            $t->foreignId('company_id')->constrained('companies');
            $t->string('original_name', 120);
            $t->string('stored_path', 160);
            $t->string('mime', 60);
            $t->unsignedInteger('size_bytes');
            $t->string('sha256', 64);
            $t->foreignId('uploaded_by')->nullable()->constrained('users');
            $t->timestamp('removed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('simple_recurring', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 26)->unique();
            $t->foreignId('company_id')->constrained('companies');
            $t->foreignId('branch_id')->nullable()->constrained('branches');
            $t->foreignId('category_id')->nullable()->constrained('simple_categories');
            $t->foreignId('account_id')->nullable()->constrained('simple_accounts');
            $t->string('title', 120);
            $t->string('payee', 120)->nullable();
            $t->unsignedBigInteger('amount_minor');
            $t->string('frequency', 12); // weekly | monthly | quarterly | yearly
            $t->date('next_due');
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->string('status', 10)->default('active'); // active | paused
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
        });

        Schema::create('simple_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies');
            $t->string('prefix', 6);
            $t->unsignedSmallInteger('year');
            $t->unsignedInteger('last_no')->default(0);
            $t->unique(['company_id', 'prefix', 'year']);
        });

        Schema::create('simple_status_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('simple_entry_id')->constrained('simple_entries');
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20);
            $t->string('note', 255)->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->timestamp('created_at')->useCurrent();
        });
    }
};
