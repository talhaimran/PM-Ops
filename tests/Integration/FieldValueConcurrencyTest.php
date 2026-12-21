<?php

use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\CustomField;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Step 11 PR 2 (Review Focus 4, carry-in 1): a value save and a settings write from real processes run in turn: no FK
 * error, no deadlock, no orphan value, and what one of them refuses is what the other already did.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

function valueLocker()
{
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);

    return DB::connection('locker');
}

/**
 * A real process: 'save' (IssueService::update), 'field' (a CustomFieldService method), 'bind' (IssueTypeService::setFields), 'bulk' (IssueService::updateMany), 'create' (IssueService::create),
 * 'archive' (ProjectService::archive), 'approve' (ApprovalService::approve), 'suspend' (WorkspaceService::changeState) or 'run' (AgentRunService::start),
 * as $user (with token $token: their agent). Prints saved, refused: <message> or db: <error>.
 */
function valueProcess(int $workspace, int $user, string $op, array $arg, ?int $token = null): InvokedProcess
{
    $code = <<<'PHP'
        $ws = App\Models\Workspace::findOrFail((int) getenv('PM_WS'));
        app(App\Services\CurrentWorkspace::class)->set($ws);
        $user = App\Models\User::findOrFail((int) getenv('PM_USER'));
        if ($token = (int) getenv('PM_TOKEN')) {
            $user->withAccessToken(Laravel\Sanctum\PersonalAccessToken::findOrFail($token));
        }
        $arg = json_decode(getenv('PM_ARG'), true);
        try {
            match (getenv('PM_OP')) {
                'save' => app(App\Services\IssueService::class)->update(App\Models\Issue::findOrFail($arg['issue']), $user, $arg['data']),
                'field' => app(App\Services\CustomFieldService::class)->{$arg['method']}(App\Models\CustomField::findOrFail($arg['field']), $user, ...($arg['args'] ?? [])),
                'bind' => app(App\Services\IssueTypeService::class)->setFields(App\Models\IssueType::findOrFail($arg['type']), $user, $arg['fields']),
                'bulk' => app(App\Services\IssueService::class)->updateMany($user, $arg['items']),
                'create' => app(App\Services\IssueService::class)->create(App\Models\Project::findOrFail($arg['project']), $user, $arg['data']),
                'suspend' => app(App\Services\WorkspaceService::class)->changeState($ws, 'workspace.suspended', $user),
                'archive' => app(App\Services\ProjectService::class)->archive(App\Models\Project::findOrFail($arg['project']), $user),
                'approve' => app(App\Services\ApprovalService::class)->approve(App\Models\ApprovalRequest::findOrFail($arg['approval']), $user),
                'run' => app(App\Services\AgentRunService::class)->start($user, App\Models\Agent::findOrFail($arg['agent']), App\Models\Issue::findOrFail($arg['issue']), null, 'Triage it'),
            };
            echo 'saved';
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused: '.collect($e->errors())->flatten()->first();
        } catch (Illuminate\Auth\Access\AuthorizationException $e) {
            echo 'refused: '.$e->getMessage();
        } catch (Illuminate\Database\QueryException $e) {
            echo 'db: '.$e->getMessage();
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        // A run start queues its job on the database (never runs it here); everything else runs sync.
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => $op === 'run' ? 'database' : 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $workspace, 'PM_USER' => (string) $user, 'PM_TOKEN' => (string) ($token ?? 0), 'PM_OP' => $op, 'PM_ARG' => json_encode($arg),
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

/** Waits until $n other connections of the test DB run a statement matching one of the LIKE $patterns (waiting on a lock). */
function waitForWaiters(int $n, array $patterns): void
{
    $waiting = 0;
    for ($i = 0; $i < 300 && $waiting < $n; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where(fn ($q) => collect($patterns)->each(fn ($p) => $q->orWhere('info', 'like', $p)))->count();
        $waiting < $n && usleep(100_000);
    }
    expect($waiting)->toBe($n);
}

/** @return list<string> each process's output, in start order */
function outputs(array $processes): array
{
    return array_map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    }, $processes);
}

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->bugType = $this->ws->issueTypes()->where('key', 'bug')->sole();
    $this->score = app(CustomFieldService::class)->create($this->ws, $this->ann, ['name' => 'Score', 'type' => 'number']);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => 'environment'], ['field' => 'score']]);
    $this->bug = makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug']);
    $this->severity = field($this->ws, 'severity');
});

test('a save choosing S4 racing the removal of S4: one passes, the other is refused, never a value on a removed option', function () {
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('custom_fields')->where('id', $this->severity->id)->lockForUpdate()->first();
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['severity' => 'S4']]]);
    waitForWaiters(1, ['%`custom_fields`%share mode%']);
    $remove = valueProcess($this->ws->id, $this->ann->id, 'field', ['method' => 'update', 'field' => $this->severity->id, 'args' => [['options' => ['S1', 'S2', 'S3']]]]);
    waitForWaiters(2, ['%`custom_fields`%share mode%', '%`workspaces`%for update%']);
    $locker->commit();

    [$saved, $removed] = outputs([$save, $remove]);
    $value = IssueFieldValue::where('custom_field_id', $this->severity->id)->exists();
    expect([$saved, $removed])->toBeIn([['saved', 'refused: S4 is used by 1 issue. Change them first.'], ['refused: Severity has no option "S4". Options: S1, S2, S3.', 'saved']])
        ->and($value)->toBe($saved === 'saved')
        ->and(collect(field($this->ws, 'severity')->options)->pluck('name')->contains('S4'))->toBe($value);
});

test('a save writing a value racing an archive or a delete of the field: no FK error, no orphan', function (string $method) {
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('custom_fields')->where('id', $this->score->id)->lockForUpdate()->first();
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['score' => 5]]]);
    waitForWaiters(1, ['%`custom_fields`%share mode%']);
    $settings = valueProcess($this->ws->id, $this->ann->id, 'field', ['method' => $method, 'field' => $this->score->id]);
    waitForWaiters(2, ['%`custom_fields`%share mode%', '%`workspaces`%for update%']);
    $locker->commit();

    [$saved, $other] = outputs([$save, $settings]);
    $value = IssueFieldValue::where('custom_field_id', $this->score->id)->exists();
    expect($saved.$other)->not->toContain('db:')->and($value)->toBe($saved === 'saved');
    if ($method === 'delete') {
        expect([$saved === 'saved', $other === 'saved'])->toBeIn([[true, false], [false, true]])
            ->and(CustomField::whereKey($this->score->id)->exists())->toBe($value);
    } else {
        expect($other)->toBe('saved')->and($saved)->toBeIn(['saved', 'refused: Score is archived.']);
    }
})->with(['archive', 'delete']);

test('a retype racing setFields removing the shared field: never drops a value without the confirm', function () {
    app(IssueService::class)->update($this->bug, $this->ann, ['custom_fields' => ['severity' => 'S1']]);
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();
    app(IssueTypeService::class)->setFields($task, $this->ann, [['field' => 'severity']]);

    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('issue_types')->where('id', $task->id)->lockForUpdate()->first();
    $retype = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['type' => 'task']]);
    waitForWaiters(1, ['%`issue_types`%share mode%']);
    $bind = valueProcess($this->ws->id, $this->ann->id, 'bind', ['type' => $task->id, 'fields' => []]);
    waitForWaiters(2, ['%`issue_types`%share mode%', '%`workspaces`%for update%', '%`issue_types`%for update%']);
    $locker->commit();

    [$retyped, $bound] = outputs([$retype, $bind]);
    expect($bound)->toBe('saved')
        ->and($retyped)->toBeIn(['saved', 'refused: Changing WEB-1 to Task removes Severity (S1).'])
        ->and(IssueFieldValue::where('issue_id', $this->bug->id)->count())->toBe(1);
});

test('carry-in: an agent\'s Done request with custom_fields racing setFields doesn\'t deadlock', function () {
    [$agent] = makeAgent($this->ann);
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    $bind = valueProcess($this->ws->id, $this->ann->id, 'bind', ['type' => $this->bugType->id, 'fields' => [['field' => 'severity'], ['field' => 'score']]]);
    waitForWaiters(1, ['%`workspaces`%for update%']);
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['status' => 'Done', 'custom_fields' => ['severity' => 'S2']]], $agent->token()->sole()->id);
    // Waiting on the workspace row: its own share lock, or (without one) the Done request's insert.
    waitForWaiters(2, ['%`workspaces`%for update%', '%`workspaces`%share mode%', '%insert into `approval_requests`%']);
    $locker->commit();

    expect(outputs([$bind, $save]))->toBe(['saved', 'saved'])
        ->and(Issue::find($this->bug->id)->status->name)->not->toBe('Done')
        ->and(DB::table('approval_requests')->where('issue_id', $this->bug->id)->count())->toBe(1)
        ->and(IssueFieldValue::where('issue_id', $this->bug->id)->count())->toBe(1);
});

test('fix round 1: an agent\'s save with status and custom_fields racing a run start on the same issue doesn\'t deadlock', function () {
    aiReady($this->ws);
    [$agent] = makeAgent($this->ann);
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    // The run start queues first on the workspace row; it then inserts agent_runs, which share-locks the issue.
    $run = valueProcess($this->ws->id, $this->ann->id, 'run', ['agent' => $agent->id, 'issue' => $this->bug->id]);
    waitForWaiters(1, ['%`workspaces`%for update%']);
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['status' => 'In Progress', 'custom_fields' => ['severity' => 'S2']]], $agent->token()->sole()->id);
    // The save waits on the workspace row: before its issue row (or, out of order, holding it).
    waitForWaiters(2, ['%`workspaces`%for update%', '%`workspaces`%share mode%']);
    $locker->commit();

    expect(outputs([$run, $save]))->toBe(['saved', 'saved'])
        ->and(DB::table('agent_runs')->where('issue_id', $this->bug->id)->count())->toBe(1)
        ->and(Issue::find($this->bug->id)->status->name)->toBe('In Progress');
});

test('fix round 2: an agent\'s bulk update with status racing a run start on one of its issues doesn\'t deadlock', function () {
    aiReady($this->ws);
    [$agent] = makeAgent($this->ann);
    $other = makeIssue($this->web, $this->ann, ['title' => 'Other']);
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    $run = valueProcess($this->ws->id, $this->ann->id, 'run', ['agent' => $agent->id, 'issue' => $this->bug->id]);
    waitForWaiters(1, ['%`workspaces`%for update%']);
    $bulk = valueProcess($this->ws->id, $this->ann->id, 'bulk', ['items' => [
        ['key' => 'WEB-1', 'version' => 1, 'status' => 'In Progress'], ['key' => $other->key, 'version' => 1, 'status' => 'In Progress'],
    ]], $agent->token()->sole()->id);
    waitForWaiters(2, ['%`workspaces`%for update%', '%`workspaces`%share mode%']);
    $locker->commit();

    expect(outputs([$run, $bulk]))->toBe(['saved', 'saved'])
        ->and(DB::table('agent_runs')->where('issue_id', $this->bug->id)->count())->toBe(1)
        ->and(Issue::find($this->bug->id)->status->name)->toBe('In Progress');
});

test('PR 105 review: a field-only save racing an archive commits before it or is refused, never written after it', function () {
    // The save holds its project row (shared) while it waits for the issue row, so the archive waits for the save.
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $this->bug->id)->lockForUpdate()->first();
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['score' => 7]]]);
    waitForWaiters(1, ['%`issues`%for update%']);
    $archive = valueProcess($this->ws->id, $this->ann->id, 'archive', ['project' => $this->web->id]);
    waitForWaiters(2, ['%`issues`%for update%', '%`projects`%for update%']);
    $locker->commit();
    expect(outputs([$save, $archive]))->toBe(['saved', 'saved']);

    // Archived now: the next field-only save waits behind a held project row, then sees the archive and is refused.
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $this->web->id)->lockForUpdate()->first();
    $late = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['score' => 9]]]);
    waitForWaiters(1, ['%`projects`%share mode%']);
    $locker->commit();

    expect(outputs([$late]))->toBe(['refused: WEB is archived. Restore it to make changes.'])
        ->and(IssueFieldValue::where('issue_id', $this->bug->id)->where('custom_field_id', $this->score->id)->value('value_number'))->toBe('7.0000');
});

test('PR 105 review: a create racing an archive is refused once the archive commits', function () {
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $this->web->id)->lockForUpdate()->first();
    $archive = valueProcess($this->ws->id, $this->ann->id, 'archive', ['project' => $this->web->id]);
    waitForWaiters(1, ['%`projects`%for update%']);
    $create = valueProcess($this->ws->id, $this->ann->id, 'create', ['project' => $this->web->id, 'data' => ['title' => 'Late', 'type' => 'bug', 'custom_fields' => ['score' => 3]]]);
    waitForWaiters(2, ['%`projects`%for update%']);
    $locker->commit();

    expect(outputs([$archive, $create]))->toBe(['saved', 'refused: WEB is archived. Restore it to make changes.'])
        ->and(Issue::where('title', 'Late')->exists())->toBeFalse();
});

test('PR 105 rescan: a field-only save racing a workspace suspension commits before it or is refused, never written after it', function () {
    // The save holds its workspace row (shared) while it waits for the issue row, so the suspension waits for the save.
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $this->bug->id)->lockForUpdate()->first();
    $save = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['score' => 7]]]);
    waitForWaiters(1, ['%`issues`%for update%']);
    $suspend = valueProcess($this->ws->id, $this->ann->id, 'suspend', []);
    waitForWaiters(2, ['%`issues`%for update%', '%`workspaces`%for update%']);
    $locker->commit();
    expect(outputs([$save, $suspend]))->toBe(['saved', 'saved']);

    // A save that already waits on the workspace row when the suspension commits sees it and is refused.
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    $locker->table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => null]);
    $late = valueProcess($this->ws->id, $this->ann->id, 'save', ['issue' => $this->bug->id, 'data' => ['custom_fields' => ['score' => 9]]]);
    waitForWaiters(1, ['%`workspaces`%share mode%']);
    $locker->table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => now()]);
    $locker->commit();

    expect(outputs([$late]))->toBe(['refused: '.EnsureWorkspaceWritable::MESSAGES['suspended']])
        ->and(IssueFieldValue::where('issue_id', $this->bug->id)->where('custom_field_id', $this->score->id)->value('value_number'))->toBe('7.0000');
});

test('PR 105 rescan: a create racing a workspace suspension is refused once the suspension commits', function () {
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    $create = valueProcess($this->ws->id, $this->ann->id, 'create', ['project' => $this->web->id, 'data' => ['title' => 'Late', 'type' => 'bug', 'custom_fields' => ['score' => 3]]]);
    waitForWaiters(1, ['%`workspaces`%share mode%']);
    $locker->table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => now()]);
    $locker->commit();

    expect(outputs([$create]))->toBe(['refused: '.EnsureWorkspaceWritable::MESSAGES['suspended']])
        ->and(Issue::where('title', 'Late')->exists())->toBeFalse();
});

test('PR 105 rescan review: approving an agent\'s Done request racing a run start on the same issue doesn\'t deadlock', function () {
    aiReady($this->ws);
    [$agent] = makeAgent($this->ann);
    $asAgent = User::findOrFail($this->ann->id)->withAccessToken($agent->token()->sole());
    $approval = app(IssueService::class)->update($this->bug, $asAgent, ['status' => 'Done'])->heldApproval;
    $locker = valueLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    // The run start queues first on the workspace row; once it has it, its agent_runs insert share-locks the issue.
    $run = valueProcess($this->ws->id, $this->ann->id, 'run', ['agent' => $agent->id, 'issue' => $this->bug->id]);
    waitForWaiters(1, ['%`workspaces`%for update%']);
    // The approve waits on the workspace row too: before the issue row, or (out of order) holding it, which deadlocks.
    $approve = valueProcess($this->ws->id, $this->ann->id, 'approve', ['approval' => $approval->id]);
    waitForWaiters(2, ['%`workspaces`%for update%', '%`workspaces`%share mode%']);
    $locker->commit();

    expect(outputs([$run, $approve]))->toBe(['saved', 'saved'])
        ->and(DB::table('agent_runs')->where('issue_id', $this->bug->id)->count())->toBe(1)
        ->and(Issue::find($this->bug->id)->status->name)->toBe('Done')
        ->and(DB::table('approval_requests')->where('id', $approval->id)->value('status'))->toBe('approved');
});

test('final review I1: removing an option in use while a create holds the project row doesn\'t deadlock (settings writes never lock project rows)', function () {
    app(IssueService::class)->update($this->bug, $this->ann, ['custom_fields' => ['severity' => 'S4']]);
    $locker = valueLocker();
    $locker->beginTransaction();
    // A create/move in WEB: holds the project row, and next takes the workspace row shared.
    $locker->table('projects')->where('id', $this->web->id)->lockForUpdate()->first();
    $remove = valueProcess($this->ws->id, $this->ann->id, 'field', ['method' => 'update', 'field' => $this->severity->id, 'args' => [['options' => ['S1', 'S2', 'S3']]]]);
    // The removal holds the workspace row, then either finishes (no project lock) or waits on the project row (the old shared lock).
    for ($i = 0; $i < 300 && $remove->running() && DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('info', 'like', '%`issue_field_values`%share mode%')->doesntExist(); $i++) {
        usleep(100_000);
    }
    $error = null;
    try {
        $locker->table('workspaces')->where('id', $this->ws->id)->sharedLock()->first();
        $locker->commit();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    [$removed] = outputs([$remove]);
    expect($error)->toBeNull()
        ->and($removed)->toBe('refused: S4 is used by 1 issue. Change them first.');
});
