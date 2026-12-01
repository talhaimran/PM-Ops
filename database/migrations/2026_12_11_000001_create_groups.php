<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 5 (5-D5, 5-R9): user groups. project_user.role stays the effective role every reader uses; direct_role is the
 * part given directly (null when only a group gives it). Everyone today is a direct member, so it starts as role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('handle', 30);
            $table->timestamps();

            $table->unique(['workspace_id', 'handle']);
        });

        Schema::create('group_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['group_id', 'user_id']);
        });

        Schema::create('group_project', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->timestamps();

            $table->unique(['group_id', 'project_id']);
        });

        Schema::table('project_user', function (Blueprint $table) {
            $table->string('direct_role', 20)->nullable()->after('role');
        });
        DB::table('project_user')->update(['direct_role' => DB::raw('role')]);
    }

    public function down(): void
    {
        Schema::table('project_user', function (Blueprint $table) {
            $table->dropColumn('direct_role');
        });
        Schema::dropIfExists('group_project');
        Schema::dropIfExists('group_user');
        Schema::dropIfExists('groups');
    }
};
