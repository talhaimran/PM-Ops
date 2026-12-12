<?php

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 9-R8, Review Focus 4: re-parenting against a parent's level change. A second connection is the other writer, held
 * inside its transaction; ours must wait for it (here: time out) rather than check a stale level, and once it commits
 * ours is refused by the level rule: never a broken level.
 */
function hierarchyLocker()
{
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);

    return DB::connection('locker');
}

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->story = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $this->issues = app(IssueService::class);
    $this->typeId = fn (string $key) => IssueType::where('workspace_id', $this->ws->id)->where('key', $key)->value('id');
});

test('attaching a sub-task waits for the parent\'s retype to an Epic, then is refused', function () {
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    // The retype, as IssueService::update makes it: lock the row, write the new type.
    $locker->table('issues')->where('id', $this->story->id)->lockForUpdate()->first();
    $locker->table('issues')->where('id', $this->story->id)->update(['issue_type_id' => ($this->typeId)('epic')]);
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $attach = fn () => $this->issues->create($this->web, $this->ann, ['title' => 'Sub', 'type' => 'subtask', 'parent' => 'WEB-1']);

    try {
        expect($attach)->toThrow(QueryException::class, 'Lock wait timeout');
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    expect($attach)->toThrow(ValidationException::class, 'WEB-1 is an Epic (level 1). A Sub-task\'s parent must be at level 0: Story, Task, Bug.');
    expect(Issue::count())->toBe(1);
});

test('a parent retyped right after the create read it is seen by the locking re-read, and the create is refused', function () {
    $done = false;
    DB::listen(function ($query) use (&$done) {
        // Just after the create's plain read of the parent by key, the retype commits on another connection.
        if (! $done && $query->connectionName !== 'locker' && str_contains($query->sql, 'from `issues`') && str_contains($query->sql, '`number` = ?')) {
            $done = true;
            hierarchyLocker()->table('issues')->where('id', $this->story->id)->update(['issue_type_id' => ($this->typeId)('epic')]);
        }
    });

    expect(fn () => $this->issues->create($this->web, $this->ann, ['title' => 'Sub', 'type' => 'subtask', 'parent' => 'WEB-1']))
        ->toThrow(ValidationException::class, 'WEB-1 is an Epic (level 1).');
    expect($done)->toBeTrue()->and(Issue::count())->toBe(1);
});

test('a retype sees a child attached after its transaction began (locking read), and is refused', function () {
    $locker = hierarchyLocker();

    expect(fn () => DB::transaction(function () {
        // REPEATABLE READ: a plain read first fixes the snapshot; the child below commits after it.
        Issue::count();
        hierarchyLocker()->table('issues')->insert([
            'project_id' => $this->web->id, 'number' => 2, 'title' => 'Sub', 'issue_type_id' => ($this->typeId)('subtask'), 'priority' => 'medium',
            'status_id' => $this->story->status_id, 'rank' => 1, 'parent_id' => $this->story->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->issues->update($this->story->fresh(), $this->ann, ['type' => 'epic']);
    }))->toThrow(ValidationException::class, 'WEB-1 has child issues at level −1, so it must stay at level 0.');

    expect($this->story->fresh()->issueType->name)->toBe('Story');
    $locker->disconnect();
});

test('a bulk re-parent locks the named parents with its issues, in id order, before anything else', function () {
    $epic = makeIssue($this->web, $this->ann, ['type' => 'epic']);
    $task = makeIssue($this->web, $this->ann);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if ($query->connectionName !== 'locker' && str_contains($query->sql, 'from `issues`') && str_ends_with($query->sql, 'for update')) {
            $locks[] = $query->bindings;
        }
    });

    // Another bulk holding the epic: ours waits on its up-front lock.
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $epic->id)->lockForUpdate()->first();
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $bulk = fn () => $this->issues->updateMany($this->ann, [['key' => $task->key, 'version' => 1, 'parent' => $epic->key]]);
    try {
        expect($bulk)->toThrow(QueryException::class, 'Lock wait timeout');
    } finally {
        $locker->rollBack();
    }

    $bulk();
    expect($locks[0])->toBe([$epic->id, $task->id])->and($task->fresh()->parent_id)->toBe($epic->id);
});
