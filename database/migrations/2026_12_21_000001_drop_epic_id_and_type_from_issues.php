<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 9 (9-D3, owner OK 2026-12-13): issues.epic_id (now parent_id) and issues.type (now issue_type_id) are unused, so
 * they go. down() re-adds both and refills them: type from the issue type's key (Sub-task, Initiative and custom types
 * come back as task), epic_id from a level 1 parent. An Initiative parent has no old shape and stays only in parent_id.
 * MySQL DDL commits per statement, so up() and down() resume after a partial run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('issues', 'epic_id')) {
            $keyed = collect(Schema::getForeignKeys('issues'))->contains(fn ($key) => $key['columns'] === ['epic_id']);
            Schema::table('issues', function (Blueprint $table) use ($keyed) {
                $keyed && $table->dropForeign(['epic_id']);
                $table->dropColumn('epic_id');
            });
        }
        if (Schema::hasColumn('issues', 'type')) {
            Schema::table('issues', fn (Blueprint $table) => $table->dropColumn('type'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('issues', 'type')) {
            Schema::table('issues', fn (Blueprint $table) => $table->string('type', 20)->nullable()->after('title'));
        }
        if (! Schema::hasColumn('issues', 'epic_id')) {
            Schema::table('issues', fn (Blueprint $table) => $table->foreignId('epic_id')->nullable()->after('project_id')->constrained('issues')->nullOnDelete());
        }
        DB::statement("UPDATE issues JOIN issue_types ON issue_types.id = issues.issue_type_id
            SET issues.type = IF(issue_types.`key` IN ('task', 'story', 'bug', 'epic'), issue_types.`key`, 'task')");
        DB::statement('UPDATE issues JOIN issues AS p ON p.id = issues.parent_id JOIN issue_types ON issue_types.id = p.issue_type_id
            SET issues.epic_id = issues.parent_id WHERE issue_types.level = 1');
    }
};
