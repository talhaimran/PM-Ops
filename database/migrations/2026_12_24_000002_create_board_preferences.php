<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Step 10 (10-R11): each person's swimlanes and density per project board. down() refuses while preferences exist. */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL isn't transactional: drop what a failed earlier run left (empty, so nothing is lost).
        $this->down();

        Schema::create('board_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('swimlanes', 10)->default('none');
            $table->string('density', 10)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'project_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('board_preferences') && ($rows = DB::table('board_preferences')->count())) {
            throw new RuntimeException("Can't roll back: {$rows} board preferences would be lost. Delete them first.");
        }
        Schema::dropIfExists('board_preferences');
    }
};
