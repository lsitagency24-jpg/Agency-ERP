<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->char('base_currency', 3)->default('BDT');
            $table->string('timezone', 64)->default('Asia/Dhaka');
            $table->string('default_locale', 5)->default('en');
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });

        Schema::create('business_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->json('default_modules')->nullable();
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('business_type_id')->constrained('business_types')->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->char('functional_currency', 3)->default('BDT');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->boolean('is_primary_unit')->default(false);
            $table->string('address')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'code']);
            // Required so that child tables can reference (company_id, id) and never cross companies.
            $table->unique(['company_id', 'id']);
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->timestamps();

            $table->foreign(['company_id', 'branch_id'])
                ->references(['company_id', 'id'])->on('branches')->restrictOnDelete();
            $table->index(['company_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('business_types');
        Schema::dropIfExists('organizations');
    }
};
