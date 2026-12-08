<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 02 — additive only. Existing companies, branches, users and settings are untouched;
 * every new column is nullable or has a safe default.
 *
 * Status vocabulary (companies, branches): active | inactive | archived.
 *   inactive = temporarily suspended: no new operational records, still listed and reportable.
 *   archived = retired from daily use: hidden from default lists and switchers, history stays readable, restorable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_types', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name_bn');
            $table->text('description_bn')->nullable()->after('description');
            $table->string('status', 20)->default('active')->after('default_modules');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name_bn');
            $table->string('email')->nullable()->after('description');
            $table->string('phone', 40)->nullable()->after('email');
            $table->string('whatsapp', 40)->nullable()->after('phone');
            $table->string('website')->nullable()->after('whatsapp');
            $table->text('address')->nullable()->after('website');
            $table->date('established_on')->nullable()->after('address');
            $table->string('logo_path')->nullable()->after('established_on');
            $table->string('timezone', 64)->default('Asia/Dhaka')->after('functional_currency');
            $table->string('preferred_locale', 5)->nullable()->after('timezone');
            $table->foreignId('created_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->index(['status', 'business_type_id']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('branch_type', 30)->default('branch_office')->after('name_bn');
            $table->string('email')->nullable()->after('phone');
            $table->date('opened_on')->nullable()->after('email');
            $table->foreignId('created_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->index(['company_id', 'status']);
        });

        Schema::table('modules', function (Blueprint $table) {
            $table->string('family', 30)->nullable()->after('key')->index();
        });

        Schema::table('company_modules', function (Blueprint $table) {
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('company_modules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
        });
        Schema::table('modules', function (Blueprint $table) {
            $table->dropColumn('family');
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'status']);
            $table->dropConstrainedForeignId('updated_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['branch_type', 'email', 'opened_on']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['status', 'business_type_id']);
            $table->dropConstrainedForeignId('updated_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['description', 'email', 'phone', 'whatsapp', 'website', 'address', 'established_on', 'logo_path', 'timezone', 'preferred_locale']);
        });
        Schema::table('business_types', function (Blueprint $table) {
            $table->dropColumn(['description', 'description_bn', 'status']);
        });
    }
};
