<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

// 9-R10 (Task 1 part), Review Focus 3. Real migrations (DDL commits in MySQL), so it sits with the truncating Integration tests.

function migrateToBeforeIssueTypes(): void
{
    $paths = collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_19')->sort()->values()->all();

    Artisan::call('migrate:fresh', ['--path' => $paths, '--realpath' => true, '--force' => true]);
}

/** Up to and including the issue types migration only, so later step 9 migrations don't run here. */
function issueTypesPaths(): array
{
    return ['--path' => collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getPathname())
        ->filter(fn ($p) => basename($p) < '2026_12_20')->sort()->values()->all(), '--realpath' => true, '--force' => true];
}

/** Two workspaces in the step 8 shape: every old type, soft-deleted rows, sub-tasks of each type, an epic's children, odd rows. */
function stepEightIssues(): array
{
    $now = now();
    $ids = [];
    foreach (['acme', 'beta'] as $slug) {
        $ws = DB::table('workspaces')->insertGetId(['name' => $slug, 'slug' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        $project = DB::table('projects')->insertGetId(['workspace_id' => $ws, 'key' => strtoupper(substr($slug, 0, 3)), 'name' => $slug, 'created_at' => $now, 'updated_at' => $now]);
        $status = DB::table('statuses')->insertGetId(['workspace_id' => $ws, 'name' => 'To Do', 'category' => 'to_do', 'created_at' => $now, 'updated_at' => $now]);
        $n = 0;
        $issue = function (string $type, array $extra = []) use ($project, $status, $now, &$n) {
            $n++;

            return DB::table('issues')->insertGetId([
                'project_id' => $project, 'number' => $n, 'title' => "{$type} {$n}", 'type' => $type, 'priority' => 'medium',
                'status_id' => $status, 'rank' => $n * 1024, 'created_at' => $now, 'updated_at' => $now, ...$extra,
            ]);
        };
        $epic = $issue('epic');
        $story = $issue('story', ['epic_id' => $epic]);
        $ids[$slug] = [
            'ws' => $ws,
            'epic' => $epic,
            'story' => $story,
            'task' => $issue('task'),
            'bug' => $issue('bug', ['deleted_at' => $now]),
            // An epic's soft-deleted child.
            'deleted_child' => $issue('task', ['epic_id' => $epic, 'deleted_at' => $now]),
            // Sub-tasks of every old type; one also in the epic, one soft-deleted.
            'sub_task' => $issue('task', ['parent_id' => $story, 'epic_id' => $epic]),
            'sub_story' => $issue('story', ['parent_id' => $story]),
            'sub_bug' => $issue('bug', ['parent_id' => $story, 'deleted_at' => $now]),
            // Corrupt: an epic with a parent stays an Epic.
            'odd_epic' => $issue('epic', ['parent_id' => $story]),
        ];
    }

    return $ids;
}

test('9-R10: every workspace gets the six types and every issue its type by key; parented task, story and bug become Sub-tasks', function () {
    migrateToBeforeIssueTypes();
    $i = stepEightIssues();
    $before = DB::table('issues')->orderBy('id')->get(['id', 'type', 'epic_id', 'parent_id', 'deleted_at'])->map(fn ($r) => (array) $r)->all();

    Artisan::call('migrate', issueTypesPaths());

    $typeOf = fn (int $id) => DB::table('issues')->join('issue_types', 'issue_types.id', '=', 'issues.issue_type_id')->where('issues.id', $id)
        ->first(['issue_types.workspace_id', 'issue_types.key']);
    foreach (['acme', 'beta'] as $slug) {
        $ws = $i[$slug]['ws'];
        expect(DB::table('issue_types')->where('workspace_id', $ws)->orderByDesc('level')->orderBy('id')->get(['key', 'name', 'level', 'icon', 'color'])->map(fn ($r) => (array) $r)->all())->toBe([
            ['key' => 'initiative', 'name' => 'Initiative', 'level' => 2, 'icon' => 'Flag', 'color' => 'sand'],
            ['key' => 'epic', 'name' => 'Epic', 'level' => 1, 'icon' => 'Zap', 'color' => 'amber'],
            ['key' => 'story', 'name' => 'Story', 'level' => 0, 'icon' => 'Bookmark', 'color' => 'cobalt'],
            ['key' => 'task', 'name' => 'Task', 'level' => 0, 'icon' => 'SquareCheck', 'color' => 'slate'],
            ['key' => 'bug', 'name' => 'Bug', 'level' => 0, 'icon' => 'Bug', 'color' => 'coral'],
            ['key' => 'subtask', 'name' => 'Sub-task', 'level' => -1, 'icon' => 'CornerDownRight', 'color' => 'sky'],
        ]);
        foreach (['epic' => 'epic', 'story' => 'story', 'task' => 'task', 'bug' => 'bug', 'deleted_child' => 'task', 'sub_task' => 'subtask', 'sub_story' => 'subtask', 'sub_bug' => 'subtask', 'odd_epic' => 'epic'] as $row => $key) {
            expect((array) $typeOf($i[$slug][$row]))->toBe(['workspace_id' => $ws, 'key' => $key]);
        }
    }
    // Nothing else changed: parents, epics, deletions and the old column stay.
    expect(DB::table('issues')->orderBy('id')->get(['id', 'type', 'epic_id', 'parent_id', 'deleted_at'])->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and(DB::table('issues')->whereNull('issue_type_id')->exists())->toBeFalse();

    // down() restores the old shape exactly; a row made since (a Sub-task with no old type) comes back as task.
    $since = DB::table('issues')->insertGetId([
        'project_id' => DB::table('issues')->where('id', $i['acme']['story'])->value('project_id'), 'number' => 99, 'title' => 'new', 'type' => null, 'priority' => 'medium',
        'status_id' => DB::table('issues')->where('id', $i['acme']['story'])->value('status_id'), 'issue_type_id' => DB::table('issue_types')->where('workspace_id', $i['acme']['ws'])->where('key', 'subtask')->value('id'),
        'parent_id' => $i['acme']['story'], 'rank' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    // A retyped row goes down as its new type.
    DB::table('issues')->where('id', $i['beta']['task'])->update(['issue_type_id' => DB::table('issue_types')->where('workspace_id', $i['beta']['ws'])->where('key', 'bug')->value('id')]);

    expect(Artisan::call('migrate:rollback', issueTypesPaths()))->toBe(0)
        ->and(Schema::hasTable('issue_types'))->toBeFalse()
        ->and(Schema::hasColumn('issues', 'issue_type_id'))->toBeFalse()
        ->and(DB::table('issues')->where('id', $since)->value('type'))->toBe('task')
        ->and(DB::table('issues')->where('id', $i['beta']['task'])->value('type'))->toBe('bug');
    DB::table('issues')->where('id', $since)->delete();
    DB::table('issues')->where('id', $i['beta']['task'])->update(['type' => 'task']);
    expect(DB::table('issues')->orderBy('id')->get(['id', 'type', 'epic_id', 'parent_id', 'deleted_at'])->map(fn ($r) => (array) $r)->all())->toBe($before);

    // up again gives the same result.
    Artisan::call('migrate', issueTypesPaths());
    expect((array) $typeOf($i['beta']['sub_bug']))->toBe(['workspace_id' => $i['beta']['ws'], 'key' => 'subtask'])
        ->and(DB::table('issue_types')->count())->toBe(12)
        ->and(DB::table('issues')->whereNull('issue_type_id')->exists())->toBeFalse();
});

test('9-R10: a row whose old type has no built-in key stops the migration with the count', function () {
    migrateToBeforeIssueTypes();
    stepEightIssues();
    DB::table('issues')->limit(2)->update(['type' => 'saga']);

    expect(fn () => Artisan::call('migrate', issueTypesPaths()))->toThrow(RuntimeException::class, '2 issues');

    // A clean retry after the bad rows are fixed.
    DB::table('issues')->where('type', 'saga')->update(['type' => 'task']);
    Artisan::call('migrate', issueTypesPaths());
    expect(DB::table('issues')->whereNull('issue_type_id')->exists())->toBeFalse();
});
