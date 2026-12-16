<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 10 (10-R1): the estimate unit, Sprints on/off (existing projects on) and Done clearing days. Resumes after a partial run. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('projects', 'estimate_unit') || Schema::table('projects', fn (Blueprint $t) => $t->string('estimate_unit', 6)->default('points'));
        Schema::hasColumn('projects', 'sprints_enabled') || Schema::table('projects', fn (Blueprint $t) => $t->boolean('sprints_enabled')->default(true));
        Schema::hasColumn('projects', 'done_clear_days') || Schema::table('projects', fn (Blueprint $t) => $t->unsignedTinyInteger('done_clear_days')->default(14));
    }

    public function down(): void
    {
        foreach (['done_clear_days', 'sprints_enabled', 'estimate_unit'] as $column) {
            Schema::hasColumn('projects', $column) && Schema::table('projects', fn (Blueprint $t) => $t->dropColumn($column));
        }
    }
};
