<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 9 (9-R1, 9-R10): issue types become workspace rows. Each workspace gets the built-ins; each issue its type by
 * key, with parented task/story/bug as Sub-task. issues.type stays (nullable, unused) so down() is exact (9-D3).
 * MySQL DDL commits per statement, so up() and down() resume after a partial run.
 */
return new class extends Migration
{
    /** The built-ins as of this migration (IssueTypeService::BUILT_IN may change later; this must not). */
    private const BUILT_IN = [
        ['key' => 'initiative', 'name' => 'Initiative', 'level' => 2, 'icon' => 'Flag', 'color' => 'sand'],
        ['key' => 'epic', 'name' => 'Epic', 'level' => 1, 'icon' => 'Zap', 'color' => 'amber'],
        ['key' => 'story', 'name' => 'Story', 'level' => 0, 'icon' => 'Bookmark', 'color' => 'cobalt'],
        ['key' => 'task', 'name' => 'Task', 'level' => 0, 'icon' => 'SquareCheck', 'color' => 'slate'],
        ['key' => 'bug', 'name' => 'Bug', 'level' => 0, 'icon' => 'Bug', 'color' => 'coral'],
        ['key' => 'subtask', 'name' => 'Sub-task', 'level' => -1, 'icon' => 'CornerDownRight', 'color' => 'sky'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('issue_types')) {
            Schema::create('issue_types', function (Blueprint $table) {
                $table->id();
                $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
                $table->string('key', 20)->nullable();
                $table->string('name', 40);
                $table->string('icon', 30);
                $table->string('color', 12);
                $table->tinyInteger('level');
                $table->timestamps();
                // The column's collation makes names unique per workspace in any case.
                $table->unique(['workspace_id', 'name']);
                $table->unique(['workspace_id', 'key']);
                $table->index(['workspace_id', 'level']);
            });
        }
        if (! Schema::hasColumn('issues', 'issue_type_id')) {
            // The key comes after the fill: MySQL can't make a column under a foreign key NOT NULL.
            Schema::table('issues', fn (Blueprint $table) => $table->unsignedBigInteger('issue_type_id')->nullable()->after('type'));
        }

        $now = now();
        foreach (DB::table('workspaces')->pluck('id') as $workspace) {
            DB::table('issue_types')->insertOrIgnore(array_map(fn ($t) => [...$t, 'workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now], self::BUILT_IN));
        }

        DB::statement("UPDATE issues JOIN projects ON projects.id = issues.project_id
            JOIN issue_types ON issue_types.workspace_id = projects.workspace_id
                AND issue_types.`key` = IF(issues.parent_id IS NOT NULL AND issues.type IN ('task', 'story', 'bug'), 'subtask', issues.type)
            SET issues.issue_type_id = issue_types.id WHERE issues.issue_type_id IS NULL");

        $left = DB::table('issues')->whereNull('issue_type_id')->count();
        if ($left > 0) {
            throw new RuntimeException("{$left} issues have a type with no built-in issue type (".DB::table('issues')->whereNull('issue_type_id')->distinct()->pluck('type')->implode(', ').'). Fix their type, then migrate again.');
        }

        $keyed = $this->hasForeignKey();
        Schema::table('issues', function (Blueprint $table) use ($keyed) {
            if (! $keyed) {
                $table->unsignedBigInteger('issue_type_id')->nullable(false)->change();
                $table->foreign('issue_type_id')->references('id')->on('issue_types')->restrictOnDelete();
            }
            $table->string('type', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('issues', 'issue_type_id')) {
            // A built-in level 0/1 key is the old type; a Sub-task, Initiative or custom type keeps the old value, or task for rows made since.
            DB::statement("UPDATE issues JOIN issue_types ON issue_types.id = issues.issue_type_id
                SET issues.type = IF(issue_types.`key` IN ('task', 'story', 'bug', 'epic'), issue_types.`key`, COALESCE(issues.type, 'task'))");
            $keyed = $this->hasForeignKey();
            Schema::table('issues', function (Blueprint $table) use ($keyed) {
                $keyed && $table->dropForeign(['issue_type_id']);
                $table->dropColumn('issue_type_id');
            });
        }
        DB::table('issues')->whereNull('type')->update(['type' => 'task']);
        Schema::table('issues', fn (Blueprint $table) => $table->string('type', 20)->nullable(false)->change());
        Schema::dropIfExists('issue_types');
    }

    private function hasForeignKey(): bool
    {
        return collect(Schema::getForeignKeys('issues'))->contains(fn ($key) => $key['columns'] === ['issue_type_id']);
    }
};
