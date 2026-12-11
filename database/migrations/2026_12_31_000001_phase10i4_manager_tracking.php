<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** LSIT-010I-4: a branch manager can give their own attendance and daily report (a hidden staff row marked is_manager). Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('edu_staff', function (Blueprint $t) {
            $t->boolean('is_manager')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('edu_staff', function (Blueprint $t) {
            $t->dropColumn('is_manager');
        });
    }
};
