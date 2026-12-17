<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 10-R13: dashboards, private or shared with one project (the saved-filter shape), and their widgets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('visibility', 10)->default('private');
            $table->timestamps();

            $table->index(['workspace_id', 'user_id']);
        });

        Schema::create('dashboard_widgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dashboard_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->json('settings');
            $table->unsignedTinyInteger('x')->default(0);
            $table->unsignedSmallInteger('y')->default(0);
            $table->unsignedTinyInteger('w')->default(1);
            $table->unsignedTinyInteger('h')->default(2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('dashboards') && ($rows = DB::table('dashboards')->count())) {
            throw new RuntimeException("Can't roll back: {$rows} dashboards would be lost. Delete them first.");
        }
        Schema::dropIfExists('dashboard_widgets');
        Schema::dropIfExists('dashboards');
    }
};
