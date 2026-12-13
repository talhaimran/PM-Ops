<?php

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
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

/** An Admin's delete or level change of a type in its own process (started, not awaited). */
function typeAdminProcess(int $workspace, int $type, int $user, string $op)
{
    $code = <<<'PHP'
        app(App\Services\CurrentWorkspace::class)->set(App\Models\Workspace::findOrFail((int) getenv('PM_WS')));
        $type = App\Models\IssueType::findOrFail((int) getenv('PM_TYPE'));
        $user = App\Models\User::findOrFail((int) getenv('PM_USER'));
        try {
            getenv('PM_OP') === 'delete' ? app(App\Services\IssueTypeService::class)->delete($type, $user) : app(App\Services\IssueTypeService::class)->update($type, $user, ['level' => 1]);
            echo 'saved';
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused:'.collect($e->errors())->flatten()->first();
        } catch (Throwable $e) {
            echo 'error:'.$e->getMessage();
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $workspace, 'PM_TYPE' => (string) $type, 'PM_USER' => (string) $user, 'PM_OP' => $op,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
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

test('PR 90: a parent deleted between its lookup and the locking re-read is the usual not-found, not a 500', function () {
    $done = false;
    DB::listen(function ($query) use (&$done) {
        if (! $done && $query->connectionName !== 'locker' && str_contains($query->sql, 'from `issues`') && str_contains($query->sql, '`number` = ?')) {
            $done = true;
            hierarchyLocker()->table('issues')->where('id', $this->story->id)->update(['deleted_at' => now()]);
        }
    });

    expect(fn () => $this->issues->create($this->web, $this->ann, ['title' => 'Sub', 'type' => 'subtask', 'parent' => 'web-1']))
        ->toThrow(ValidationException::class, 'Issue "web-1" was not found.');
    expect($done)->toBeTrue()->and(Issue::count())->toBe(0);
});

test('PR 90: a retype of P racing an update of its child C (C.id < P.id) naming P never deadlocks', function () {
    // C is a sub-task made first (under another story), then moved under P, so C.id < P.id.
    $other = makeIssue($this->web, $this->ann, ['type' => 'story']);
    $child = makeIssue($this->web, $this->ann, ['title' => 'C', 'parent' => $other->key]);
    $parent = makeIssue($this->web, $this->ann, ['title' => 'P', 'type' => 'story']);
    $this->issues->update($child->fresh(), $this->ann, ['parent' => $parent->key]);
    expect($child->id)->toBeLessThan($parent->id);

    // The child update, as save() makes it: C then P in id order. It holds C first.
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $child->id)->lockForUpdate()->first();

    $code = <<<'PHP'
        app(App\Services\CurrentWorkspace::class)->set(App\Models\Workspace::findOrFail((int) getenv('PM_WS')));
        try {
            app(App\Services\IssueService::class)->update(App\Models\Issue::findOrFail((int) getenv('PM_ISSUE')), App\Models\User::findOrFail((int) getenv('PM_USER')), ['type' => 'epic']);
            echo 'saved';
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused:'.collect($e->errors())->flatten()->first();
        } catch (Throwable $e) {
            echo 'error:'.$e->getMessage();
        }
        PHP;
    $process = Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $this->ws->id, 'PM_ISSUE' => (string) $parent->id, 'PM_USER' => (string) $this->ann->id,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);

    try {
        // Until the retype waits on a row lock.
        $waiting = false;
        for ($i = 0; $i < 300 && ! $waiting && $process->running(); $i++) {
            $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
                ->where('info', 'like', '%`issues`%for update%')->exists();
            $waiting || usleep(100_000);
        }
        expect($waiting)->toBeTrue();
        // Then the child update takes P, and commits.
        $locker->table('issues')->where('id', $parent->id)->lockForUpdate()->first();
        $locker->table('issues')->where('id', $child->id)->update(['updated_at' => now()]);
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    $result = $process->wait();
    expect(trim($result->output()))->toBe('refused:WEB-4 has child issues at level −1, so it must stay at level 0.')
        ->and($parent->fresh()->issueType->name)->toBe('Story');
});

test('PR 4: a type delete waits for an issue being created with it, then is refused as used', function () {
    $spike = app(IssueTypeService::class)->create($this->ws, $this->ann, ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    // An issue created with the type, not yet committed: its insert holds the FK's share lock on the type row.
    $locker->table('issues')->insert([
        'project_id' => $this->web->id, 'number' => 2, 'title' => 'Spike it', 'issue_type_id' => $spike->id, 'priority' => 'medium',
        'status_id' => $this->story->status_id, 'rank' => 1, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $delete = fn () => app(IssueTypeService::class)->delete($spike, $this->ann);

    try {
        expect($delete)->toThrow(QueryException::class, 'Lock wait timeout');
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    expect($delete)->toThrow(ValidationException::class, 'Spike is used by 1 issue.');
    expect(IssueType::find($spike->id))->not->toBeNull()->and(Issue::where('issue_type_id', $spike->id)->count())->toBe(1);
});

test('PR 4: an issue created with a type an Admin is deleting waits, then finds no type and saves nothing', function () {
    $spike = app(IssueTypeService::class)->create($this->ws, $this->ann, ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    // The delete, as the service makes it: lock the row, find no issue, delete; not yet committed.
    $locker->table('issue_types')->where('id', $spike->id)->lockForUpdate()->first();
    $locker->table('issue_types')->where('id', $spike->id)->delete();
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $create = fn () => $this->issues->create($this->web, $this->ann, ['title' => 'Spike it', 'type' => 'Spike']);

    try {
        expect($create)->toThrow(QueryException::class, 'Lock wait timeout');
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    expect($create)->toThrow(ValidationException::class, 'Unknown type "Spike".');
    expect(Issue::count())->toBe(1);
});

test('PR 4 fix: an Admin\'s level change or delete of a type waits for a creator holding it, then gets the clean "used by" refusal', function (string $op) {
    $spike = app(IssueTypeService::class)->create($this->ws, $this->ann, ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    // The creator, held open: it read the type with a share lock (as resolve does in a transaction) and inserted its issue.
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    $locker->select('select id from issue_types where id = ? lock in share mode', [$spike->id]);
    $locker->table('issues')->insert([
        'project_id' => $this->web->id, 'number' => 2, 'title' => 'Spike it', 'issue_type_id' => $spike->id, 'priority' => 'medium',
        'status_id' => $this->story->status_id, 'rank' => 1, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $process = typeAdminProcess($this->ws->id, $spike->id, $this->ann->id, $op);

    try {
        $waiting = false;
        for ($i = 0; $i < 300 && ! $waiting && $process->running(); $i++) {
            $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
                ->where('info', 'like', '%issue_types%for update%')->exists();
            $waiting || usleep(100_000);
        }
        expect($waiting)->toBeTrue();
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    expect(trim($process->wait()->output()))->toBe('refused:Spike is used by 1 issue. Rename it instead, or move those issues to another type first.')
        ->and(IssueType::find($spike->id)->level)->toBe(0);
})->with(['delete', 'level change' => 'level']);

test('PR 4 fix: a create that resolved a type first makes a delete wait; one starting after the delete is a plain 422', function () {
    $spike = app(IssueTypeService::class)->create($this->ws, $this->ann, ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    // In a transaction, resolve takes the type row with a share lock, so a delete's FOR UPDATE can't slip in before the insert.
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    DB::beginTransaction();
    app(IssueTypeService::class)->resolve($this->ws, 'Spike');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        expect(fn () => $locker->table('issue_types')->where('id', $spike->id)->lockForUpdate()->first())->toThrow(QueryException::class, 'Lock wait timeout');
    } finally {
        DB::rollBack();
        $locker->rollBack();
    }
});

test('PR 4 fix 2: a create without a type share-locks the default it picked, so an Admin\'s delete or level change waits, then is refused as used', function (string $op) {
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();
    // The create, held open after it picked its default type (inside the transaction, as IssueService::create does).
    DB::beginTransaction();
    try {
        expect(app(IssueTypeService::class)->defaultFor($this->ws, null)->id)->toBe($task->id);
        $process = typeAdminProcess($this->ws->id, $task->id, $this->ann->id, $op);
        $waiting = false;
        for ($i = 0; $i < 300 && ! $waiting && $process->running(); $i++) {
            $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
                ->where('info', 'like', '%issue_types%for update%')->exists();
            $waiting || usleep(100_000);
        }
        expect($waiting)->toBeTrue();
        DB::table('issues')->insert([
            'project_id' => $this->web->id, 'number' => 2, 'title' => 'Default', 'issue_type_id' => $task->id, 'priority' => 'medium',
            'status_id' => $this->story->status_id, 'rank' => 1, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::commit();
    } finally {
        DB::transactionLevel() && DB::rollBack();
    }

    expect(trim($process->wait()->output()))->toBe('refused:Task is used by 1 issue. Rename it instead, or move those issues to another type first.')
        ->and(IssueType::find($task->id)->level)->toBe(0);
})->with(['delete', 'level change' => 'level']);

test('PR 92 review: a bulk save using several types never deadlocks with a type edit (every type lock is taken in one order)', function (string $op) {
    // Lock order is the (workspace_id, key) index: Zeta (custom, no key) first, then Bug. By id or by name Zeta comes
    // last, so a save reading types in either order holds Bug while it waits on Zeta, and the edit then deadlocks on Bug.
    $zeta = app(IssueTypeService::class)->create($this->ws, $this->ann, ['name' => 'Zeta', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    $other = makeIssue($this->web, $this->ann, ['type' => 'task']);
    $code = <<<'PHP'
        app(App\Services\CurrentWorkspace::class)->set(App\Models\Workspace::findOrFail((int) getenv('PM_WS')));
        $user = App\Models\User::findOrFail((int) getenv('PM_USER'));
        $issues = app(App\Services\IssueService::class);
        try {
            getenv('PM_OP') === 'create'
                ? $issues->createMany(App\Models\Project::where('key', 'WEB')->sole(), $user, [['title' => 'One', 'type' => 'Story'], ['title' => 'Two', 'type' => 'Bug']])
                : $issues->updateMany($user, [['key' => getenv('PM_A'), 'type' => 'Story'], ['key' => getenv('PM_B'), 'type' => 'Bug']]);
            echo 'saved';
        } catch (Throwable $e) {
            echo 'error:'.$e->getMessage();
        }
        PHP;

    // The type edit, part way through lockSiblings: it holds Zeta, the first type in lock order.
    $locker = hierarchyLocker();
    $locker->beginTransaction();
    $locker->table('issue_types')->where('id', $zeta->id)->lockForUpdate()->first();

    $process = Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $this->ws->id, 'PM_USER' => (string) $this->ann->id, 'PM_OP' => $op, 'PM_A' => $other->key, 'PM_B' => $this->story->key,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);

    try {
        $waiting = false;
        for ($i = 0; $i < 300 && ! $waiting && $process->running(); $i++) {
            $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
                ->where('info', 'like', '%issue_types%share mode%')->exists();
            $waiting || usleep(100_000);
        }
        expect($waiting)->toBeTrue();
        // The edit goes on to Bug: the save, waiting on Zeta, must hold no type row yet, so this neither waits nor deadlocks.
        $locker->table('issue_types')->where('id', $bug->id)->lockForUpdate()->first();
        $locker->commit();
    } finally {
        $locker->transactionLevel() && $locker->rollBack();
    }

    expect(trim($process->wait()->output()))->toBe('saved');
})->with(['create', 'update']);
