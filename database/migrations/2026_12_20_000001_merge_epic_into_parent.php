<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 9 (9-R9, 9-R10 Task 2 part): one parent. An issue's epic becomes its parent where it has none (a sub-task keeps
 * its story); epic_id stays, unused, so down() is exact (9-D3). parent_id's key stops cascading: deleting a parent
 * never removes children (IssueService and issues:purge take level −1 children themselves). No activity rows, no
 * version bump (data migration). MySQL DDL commits per statement, so up() and down() resume after a partial run.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('issues')->whereNull('parent_id')->whereNotNull('epic_id')->update(['parent_id' => DB::raw('epic_id')]);
        $this->parentKey('set null');
    }

    public function down(): void
    {
        // What up() set, then parents set since: an epic goes back to epic_id, an Initiative (level 2, new data only) is dropped.
        DB::table('issues')->whereColumn('parent_id', 'epic_id')->update(['parent_id' => null]);
        DB::statement('UPDATE issues JOIN issues AS p ON p.id = issues.parent_id JOIN issue_types ON issue_types.id = p.issue_type_id
            SET issues.epic_id = issues.parent_id, issues.parent_id = NULL WHERE issue_types.level = 1');
        DB::statement('UPDATE issues JOIN issues AS p ON p.id = issues.parent_id JOIN issue_types ON issue_types.id = p.issue_type_id
            SET issues.parent_id = NULL WHERE issue_types.level >= 2');
        $this->parentKey('cascade');
    }

    /** parent_id's foreign key with $rule on delete ('set null' or 'cascade'), unless it has it already. */
    private function parentKey(string $rule): void
    {
        $key = collect(Schema::getForeignKeys('issues'))->first(fn ($k) => $k['columns'] === ['parent_id']);
        if ($key && $key['on_delete'] === $rule) {
            return;
        }
        Schema::table('issues', function (Blueprint $table) use ($key, $rule) {
            $key && $table->dropForeign(['parent_id']);
            $foreign = $table->foreign('parent_id')->references('id')->on('issues');
            $rule === 'cascade' ? $foreign->cascadeOnDelete() : $foreign->nullOnDelete();
        });
    }
};
