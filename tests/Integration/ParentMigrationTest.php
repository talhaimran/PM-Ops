<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

// 9-R9, 9-R10 (Task 2 part), Review Focus 3. Real migrations (DDL commits in MySQL), so it sits with the truncating Integration tests.

function migrateToBeforeOneParent(): void
{
    $paths = collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_20_000001')->sort()->values()->all();

    Artisan::call('migrate:fresh', ['--path' => $paths, '--realpath' => true, '--force' => true]);
}

/** Two workspaces as Task 1 left them: epics with live and soft-deleted children, sub-tasks (one also in the epic), a corrupt row. */
/** Up to and including the one-parent migration only: the drop migration after it removes the columns these tests read. */
function oneParentPaths(): array
{
    return ['--path' => collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_21')->sort()->values()->all(), '--realpath' => true, '--force' => true];
}

function taskOneIssues(): array
{
    $now = now();
    $ids = [];
    foreach (['acme', 'beta'] as $slug) {
        $ws = DB::table('workspaces')->insertGetId(['name' => $slug, 'slug' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([['initiative', 'Initiative', 2], ['epic', 'Epic', 1], ['story', 'Story', 0], ['task', 'Task', 0], ['subtask', 'Sub-task', -1]] as [$key, $name, $level]) {
            DB::table('issue_types')->insert(['workspace_id' => $ws, 'key' => $key, 'name' => $name, 'level' => $level, 'icon' => 'Zap', 'color' => 'amber', 'created_at' => $now, 'updated_at' => $now]);
        }
        $type = fn (string $key) => DB::table('issue_types')->where('workspace_id', $ws)->where('key', $key)->value('id');
        $project = DB::table('projects')->insertGetId(['workspace_id' => $ws, 'key' => strtoupper(substr($slug, 0, 3)), 'name' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        $status = DB::table('statuses')->insertGetId(['workspace_id' => $ws, 'name' => 'To Do', 'category' => 'to_do', 'created_at' => $now, 'updated_at' => $now]);
        $n = 0;
        $issue = function (string $key, array $extra = []) use ($project, $status, $now, $type, &$n) {
            $n++;

            return DB::table('issues')->insertGetId([
                'project_id' => $project, 'number' => $n, 'title' => "{$key} {$n}", 'type' => $key === 'subtask' ? 'task' : $key, 'issue_type_id' => $type($key),
                'priority' => 'medium', 'status_id' => $status, 'rank' => $n * 1024, 'created_at' => $now, 'updated_at' => $now, ...$extra,
            ]);
        };
        $epic = $issue('epic');
        $story = $issue('story', ['epic_id' => $epic]);
        $ids[$slug] = [
            'ws' => $ws, 'project' => $project, 'status' => $status, 'type' => $type,
            'epic' => $epic,
            'story' => $story,
            'task' => $issue('task'),
            'deleted_child' => $issue('task', ['epic_id' => $epic, 'deleted_at' => $now]),
            'deleted_epic' => $issue('epic', ['deleted_at' => $now]),
            'sub' => $issue('subtask', ['parent_id' => $story]),
            'sub_in_epic' => $issue('subtask', ['parent_id' => $story, 'epic_id' => $epic]),
            'deleted_sub' => $issue('subtask', ['parent_id' => $story, 'deleted_at' => $now]),
            'odd_epic' => $issue('epic', ['parent_id' => $story]),
        ];
        $ids[$slug]['child_of_deleted'] = $issue('story', ['epic_id' => $ids[$slug]['deleted_epic']]);
    }

    return $ids;
}

function parentRule(): string
{
    return DB::selectOne("SELECT DELETE_RULE AS r FROM information_schema.REFERENTIAL_CONSTRAINTS rc
        JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
        WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'issues' AND k.COLUMN_NAME = 'parent_id'")->r;
}

function issueRows(): array
{
    return DB::table('issues')->orderBy('id')->get(['id', 'issue_type_id', 'epic_id', 'parent_id', 'deleted_at', 'version', 'updated_at'])->map(fn ($r) => (array) $r)->all();
}

test('9-R10: an epic becomes the parent where there is none; sub-tasks keep their story; down() restores the old shape; up again', function () {
    migrateToBeforeOneParent();
    $i = taskOneIssues();
    $before = issueRows();
    expect(parentRule())->toBe('CASCADE');

    Artisan::call('migrate', oneParentPaths());

    $parent = fn (int $id) => DB::table('issues')->where('id', $id)->value('parent_id');
    foreach (['acme', 'beta'] as $slug) {
        $x = $i[$slug];
        expect($parent($x['story']))->toBe($x['epic'])
            ->and($parent($x['deleted_child']))->toBe($x['epic'])
            ->and($parent($x['child_of_deleted']))->toBe($x['deleted_epic'])
            ->and($parent($x['sub']))->toBe($x['story'])
            ->and($parent($x['sub_in_epic']))->toBe($x['story'])
            ->and($parent($x['deleted_sub']))->toBe($x['story'])
            ->and($parent($x['odd_epic']))->toBe($x['story'])
            ->and($parent($x['task']))->toBeNull();
    }
    // Nothing else moved: epic_id, types, deletions, versions and timestamps (no activity either).
    $changed = ['parent_id'];
    expect(collect(issueRows())->map(fn ($r) => array_diff_key($r, array_flip($changed)))->all())
        ->toBe(collect($before)->map(fn ($r) => array_diff_key($r, array_flip($changed)))->all())
        ->and(DB::table('activities')->count())->toBe(0)
        ->and(parentRule())->toBe('SET NULL');

    // Made since: a story under an epic (no epic_id), an epic under an Initiative, a story moved to another epic.
    $a = $i['acme'];
    $now = now();
    $new = fn (string $key, int $n, ?int $parent) => DB::table('issues')->insertGetId([
        'project_id' => $a['project'], 'number' => $n, 'title' => "new {$n}", 'issue_type_id' => ($a['type'])($key), 'priority' => 'medium',
        'status_id' => $a['status'], 'rank' => $n, 'parent_id' => $parent, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $initiative = $new('initiative', 90, null);
    $epic2 = $new('epic', 91, $initiative);
    $story2 = $new('story', 92, $epic2);
    DB::table('issues')->where('id', $a['story'])->update(['parent_id' => $epic2]);

    expect(Artisan::call('migrate:rollback', oneParentPaths()))->toBe(0)->and(parentRule())->toBe('CASCADE');
    $row = fn (int $id) => (array) DB::table('issues')->where('id', $id)->first(['epic_id', 'parent_id']);
    expect($row($story2))->toBe(['epic_id' => $epic2, 'parent_id' => null])
        ->and($row($epic2))->toBe(['epic_id' => null, 'parent_id' => null])
        ->and($row($a['story']))->toBe(['epic_id' => $epic2, 'parent_id' => null]);
    // Put the made-since rows back as they were before, then the rest is exactly the old shape.
    DB::table('issues')->whereIn('id', [$story2, $epic2, $initiative])->delete();
    DB::table('issues')->where('id', $a['story'])->update(['epic_id' => $a['epic']]);
    expect(issueRows())->toBe($before);

    Artisan::call('migrate', oneParentPaths());
    expect($parent($i['beta']['story']))->toBe($i['beta']['epic'])
        ->and($parent($i['beta']['sub_in_epic']))->toBe($i['beta']['story'])
        ->and(parentRule())->toBe('SET NULL');
});

test('down() and up() resume after a partial run', function () {
    migrateToBeforeOneParent();
    taskOneIssues();
    Artisan::call('migrate', oneParentPaths());
    // The key already changed back, the data not yet: down() runs again from there.
    Schema::table('issues', function ($t) {
        $t->dropForeign(['parent_id']);
        $t->foreign('parent_id')->references('id')->on('issues')->cascadeOnDelete();
    });

    expect(Artisan::call('migrate:rollback', oneParentPaths()))->toBe(0)
        ->and(parentRule())->toBe('CASCADE')
        ->and(DB::table('issues')->whereColumn('parent_id', 'epic_id')->exists())->toBeFalse();
    expect(Artisan::call('migrate', oneParentPaths()))->toBe(0)->and(parentRule())->toBe('SET NULL');
});
