<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 04 — central double-entry accounting. Additive only: no existing table is changed except the
 * module registry row for "accounting" (planned → implemented). All money is stored as integer minor
 * units (BDT: 1 taka = 100 paisa) in the accounting book's base currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_books', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('company_id')->nullable()->unique()->constrained('companies')->restrictOnDelete(); // null = group treasury book
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('kind', 20); // company | group_treasury
            $t->char('base_currency', 3)->default('BDT');
            $t->string('legal_entity_status', 30)->default('unconfirmed'); // owner has not confirmed: unconfirmed | separate_legal_entity | operating_unit
            $t->string('initialization_status', 30)->default('not_configured'); // not_configured | draft_opening | awaiting_verification | initialized
            $t->date('opening_date')->nullable();
            $t->string('status', 20)->default('active');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('chart_of_accounts', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('chart_of_accounts')->restrictOnDelete();
            $t->string('code', 20);
            $t->string('name');
            $t->string('name_bn')->nullable();
            $t->string('account_class', 20); // asset|liability|equity|revenue|direct_cost|operating_expense|other
            $t->string('subtype', 40)->nullable();
            $t->string('normal_balance', 6); // debit | credit
            $t->boolean('allow_posting')->default(true);
            $t->boolean('is_control')->default(false);
            $t->boolean('is_system')->default(false);
            $t->text('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['accounting_book_id', 'code']);
            $t->index(['accounting_book_id', 'account_class']);
        });

        Schema::create('fiscal_years', function (Blueprint $t) {
            $t->id();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->string('name', 60);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['accounting_book_id', 'name']);
        });

        Schema::create('financial_periods', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->restrictOnDelete();
            $t->string('name', 60);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('status', 10)->default('open'); // open | closed | locked
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->text('reopen_reason')->nullable();
            $t->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reopened_at')->nullable();
            $t->timestamps();
            $t->index(['accounting_book_id', 'starts_on', 'ends_on']);
            $t->unique(['accounting_book_id', 'starts_on']);
        });

        Schema::create('journal_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('accounting_book_id')->unique()->constrained('accounting_books')->restrictOnDelete();
            $t->unsignedBigInteger('last_number')->default(0);
            $t->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $t->foreignId('financial_period_id')->nullable()->constrained('financial_periods')->restrictOnDelete();
            $t->string('number', 40)->nullable(); // assigned at posting only, so numbers stay gapless
            $t->date('entry_date');
            $t->date('posted_date')->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('source_module', 40)->default('manual');
            $t->string('source_id', 64)->nullable();
            $t->string('idempotency_key', 100)->nullable();
            $t->text('description')->nullable();
            $t->string('status', 12)->default('draft'); // draft | posted | reversed | cancelled
            $t->boolean('is_opening')->default(false);
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->foreignId('reverses_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $t->foreignId('reversed_by_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $t->text('correction_reason')->nullable();
            $t->timestamps();
            $t->unique(['accounting_book_id', 'number']);
            $t->unique(['accounting_book_id', 'idempotency_key'], 'je_book_idem_unique');
            $t->unique(['accounting_book_id', 'source_module', 'source_id'], 'je_book_source_unique');
            $t->index(['accounting_book_id', 'status', 'entry_date']);
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            // Base-currency amounts (the book's currency). Exactly one of the two is non-zero.
            $t->unsignedBigInteger('debit_minor')->default(0);
            $t->unsignedBigInteger('credit_minor')->default(0);
            // Foreign-currency metadata. Foreign posting is not enabled yet (planned); these stay null for BDT.
            $t->char('currency', 3)->default('BDT');
            $t->unsignedBigInteger('transaction_amount_minor')->nullable();
            $t->decimal('exchange_rate', 18, 8)->nullable();
            $t->string('description')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->index(['accounting_book_id', 'account_id']);
            $t->index(['journal_entry_id', 'position']);
            $t->index('branch_id');
        });

        Schema::create('financial_accounts', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $t->foreignId('account_id')->unique()->constrained('chart_of_accounts')->restrictOnDelete();
            $t->string('type', 30);
            $t->string('display_name');
            $t->string('provider', 100)->nullable();
            $t->string('masked_identifier', 32)->nullable(); // last digits only, never a full number
            $t->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->char('currency', 3)->default('BDT');
            $t->string('status', 12)->default('active');
            $t->text('description')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['accounting_book_id', 'type']);
        });

        Schema::create('opening_balance_batches', function (Blueprint $t) {
            $t->id();
            $t->char('uuid', 26)->unique();
            $t->foreignId('accounting_book_id')->constrained('accounting_books')->restrictOnDelete();
            $t->date('as_of_date');
            $t->string('status', 24)->default('draft'); // draft | awaiting_verification | posted | cancelled
            $t->text('notes')->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $t->unsignedTinyInteger('posted_marker')->nullable(); // 1 only when posted; unique per book => one opening per book
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
            $t->unique(['accounting_book_id', 'posted_marker'], 'ob_book_posted_unique');
        });

        Schema::create('opening_balance_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('opening_balance_batch_id')->constrained('opening_balance_batches')->cascadeOnDelete();
            $t->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $t->unsignedBigInteger('debit_minor')->default(0);
            $t->unsignedBigInteger('credit_minor')->default(0);
            $t->string('memo')->nullable();
            $t->timestamps();
        });

        // The accounting module becomes real in this phase (it stays switched off per company until an administrator enables it).
        DB::table('modules')->where('key', 'accounting')->update(['status' => 'implemented']);
    }

    public function down(): void
    {
        DB::table('modules')->where('key', 'accounting')->update(['status' => 'planned']);
        foreach (['opening_balance_items', 'opening_balance_batches', 'financial_accounts', 'journal_lines', 'journal_entries', 'journal_sequences', 'financial_periods', 'fiscal_years', 'chart_of_accounts', 'accounting_books'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
