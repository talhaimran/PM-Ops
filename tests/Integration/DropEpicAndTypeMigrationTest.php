<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

// 9-D3: the drop of issues.epic_id and issues.type, and its down() refill. Real migrations (DDL commits in MySQL).

function migrateToBeforeDrop(): void
{
    $paths = collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_21')->sort()->values()->all();

    Artisan::call('migrate:fresh', ['--path' => $paths, '--realpath' => true, '--force' => true]);
}

/** Two workspaces in the shape after step 9 PR 2: epics with children, a sub-task, an Initiative, soft-deleted rows, a custom type. */
function afterPrTwoIssues(): array
{
    $now = now();
    $ids = [];
    foreach (['acme', 'beta'] as $slug) {
        $ws = DB::table('workspaces')->insertGetId(['name' => $slug, 'slug' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([['initiative', 'Initiative', 2], ['epic', 'Epic', 1], ['story', 'Story', 0], ['task', 'Task', 0], ['bug', 'Bug', 0], ['subtask', 'Sub-task', -1], [null, 'Spike', 0]] as [$key, $name, $level]) {
            DB::table('issue_types')->insert(['workspace_id' => $ws, 'key' => $key, 'name' => $name, 'level' => $level, 'icon' => 'Zap', 'color' => 'amber', 'created_at' => $now, 'updated_at' => $now]);
        }
        $type = fn (string $name) => DB::table('issue_types')->where('workspace_id', $ws)->where('name', $name)->value('id');
        $project = DB::table('projects')->insertGetId(['workspace_id' => $ws, 'key' => strtoupper(substr($slug, 0, 3)), 'name' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        $status = DB::table('statuses')->insertGetId(['workspace_id' => $ws, 'name' => 'To Do', 'category' => 'to_do', 'created_at' => $now, 'updated_at' => $now]);
        $n = 0;
        $issue = function (string $name, array $extra = []) use ($project, $status, $now, $type, &$n) {
            $n++;

            return DB::table('issues')->insertGetId([
                'project_id' => $project, 'number' => $n, 'title' => "{$name} {$n}", 'type' => 'task', 'issue_type_id' => $type($name),
                'priority' => 'medium', 'status_id' => $status, 'rank' => $n * 1024, 'created_at' => $now, 'updated_at' => $now, ...$extra,
            ]);
        };
        $initiative = $issue('Initiative');
        $epic = $issue('Epic', ['parent_id' => $initiative]);
        $story = $issue('Story', ['parent_id' => $epic]);
        $ids[$slug] = [
            'initiative' => $initiative, 'epic' => $epic, 'story' => $story,
            'task' => $issue('Task', ['parent_id' => $epic]),
            'bug' => $issue('Bug'),
            'sub' => $issue('Sub-task', ['parent_id' => $story]),
            'deleted_story' => $issue('Story', ['parent_id' => $epic, 'deleted_at' => $now]),
            'deleted_sub' => $issue('Sub-task', ['parent_id' => $story, 'deleted_at' => $now]),
            'spike' => $issue('Spike', ['parent_id' => $epic]),
            'plain_epic' => $issue('Epic'),
        ];
    }

    return $ids;
}

function hierarchyRows(): array
{
    return DB::table('issues')->orderBy('id')->get(['id', 'issue_type_id', 'parent_id', 'deleted_at', 'version', 'updated_at'])->map(fn ($r) => (array) $r)->all();
}

test('9-D3: up drops epic_id and type, down re-adds and refills them, up again; parents and types never change', function () {
    migrateToBeforeDrop();
    $i = afterPrTwoIssues();
    $before = hierarchyRows();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'epic_id'))->toBeFalse()
        ->and(Schema::hasColumn('issues', 'type'))->toBeFalse()
        ->and(hierarchyRows())->toBe($before);

    expect(Artisan::call('migrate:rollback', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'epic_id'))->toBeTrue()
        ->and(Schema::hasColumn('issues', 'type'))->toBeTrue()
        ->and(hierarchyRows())->toBe($before);

    $row = fn (int $id) => (array) DB::table('issues')->where('id', $id)->first(['type', 'epic_id']);
    foreach (['acme', 'beta'] as $slug) {
        $x = $i[$slug];
        expect($row($x['initiative']))->toBe(['type' => 'task', 'epic_id' => null])
            ->and($row($x['epic']))->toBe(['type' => 'epic', 'epic_id' => null])
            ->and($row($x['story']))->toBe(['type' => 'story', 'epic_id' => $x['epic']])
            ->and($row($x['task']))->toBe(['type' => 'task', 'epic_id' => $x['epic']])
            ->and($row($x['bug']))->toBe(['type' => 'bug', 'epic_id' => null])
            ->and($row($x['sub']))->toBe(['type' => 'task', 'epic_id' => null])
            ->and($row($x['deleted_story']))->toBe(['type' => 'story', 'epic_id' => $x['epic']])
            ->and($row($x['deleted_sub']))->toBe(['type' => 'task', 'epic_id' => null])
            ->and($row($x['spike']))->toBe(['type' => 'task', 'epic_id' => $x['epic']])
            ->and($row($x['plain_epic']))->toBe(['type' => 'epic', 'epic_id' => null]);
    }
    // epic_id is a real key again: deleting an epic row clears it, as before.
    DB::table('issues')->where('parent_id', $i['acme']['epic'])->update(['parent_id' => null]);
    DB::table('issues')->where('id', $i['acme']['epic'])->delete();
    expect($row($i['acme']['story'])['epic_id'])->toBeNull();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'epic_id'))->toBeFalse()
        ->and(Schema::hasColumn('issues', 'type'))->toBeFalse();
});

test('9-D3: up and down resume after a partial run', function () {
    migrateToBeforeDrop();
    afterPrTwoIssues();
    // epic_id already gone, type still there.
    Schema::table('issues', function ($t) {
        $t->dropForeign(['epic_id']);
        $t->dropColumn('epic_id');
    });
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)->and(Schema::hasColumn('issues', 'type'))->toBeFalse();

    // down already re-added type only.
    Schema::table('issues', fn ($t) => $t->string('type', 20)->nullable());
    expect(Artisan::call('migrate:rollback', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('issues', 'epic_id'))->toBeTrue()
        ->and(DB::table('issues')->whereNull('type')->exists())->toBeFalse();
});
