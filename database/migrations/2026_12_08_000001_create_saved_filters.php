<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Step 4 (4-R11, 4-R12): saved filters, private or shared with one project, and the people who starred them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('filter');
            $table->string('visibility', 10)->default('private');
            $table->timestamps();

            $table->index(['workspace_id', 'user_id']);
        });

        Schema::create('saved_filter_stars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('saved_filter_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'saved_filter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_filter_stars');
        Schema::dropIfExists('saved_filters');
    }
};
