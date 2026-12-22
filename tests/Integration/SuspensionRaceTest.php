<?php

use App\Enums\LinkType;
use App\Enums\Reaction;
use App\Enums\StatusCategory;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\CommentReaction;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueWatcher;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\ReactionService;
use App\Services\StatusService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Step 11 cleanup C2 (Review Focus 3): a write that passed the request-time check while a suspension is committing is
 * either written before the suspension commits or refused after it, never written after it. Each path share-locks its
 * project row(s) and then the workspace row (EnsureWorkspaceWritable::lockShared) before its own rows.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

function suspensionLocker()
{
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);

    return DB::connection('locker');
}

/** A real process running $php as $user (the workspace's Owner). Prints saved, refused: <message> or db: <error>. $queue 'database' only queues jobs (no webhook call). */
function raceWrite(int $workspace, int $user, string $php, string $queue = 'sync'): InvokedProcess
{
    $code = <<<PHP
        \$ws = App\\Models\\Workspace::findOrFail((int) getenv('PM_WS'));
        app(App\\Services\\CurrentWorkspace::class)->set(\$ws);
        \$user = App\\Models\\User::findOrFail((int) getenv('PM_USER'));
        Illuminate\\Support\\Facades\\Storage::fake('attachments');
        try {
            {$php};
            echo 'saved';
        } catch (Illuminate\\Validation\\ValidationException \$e) {
            echo 'refused: '.collect(\$e->errors())->flatten()->first();
        } catch (Illuminate\\Auth\\Access\\AuthorizationException \$e) {
            echo 'refused: '.\$e->getMessage();
        } catch (Illuminate\\Database\\QueryException \$e) {
            echo 'db: '.\$e->getMessage();
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => $queue, 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $workspace, 'PM_USER' => (string) $user,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

/** Waits (while $process runs) until $n other connections of the test DB run a statement matching one of the LIKE $patterns. */
function raceWaiters(InvokedProcess $process, int $n, array $patterns): int
{
    for ($i = 0; $i < 300; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where(fn ($q) => collect($patterns)->each(fn ($p) => $q->orWhere('info', 'like', $p)))->count();
        if ($waiting >= $n || ! $process->running()) {
            return $waiting;
        }
        usleep(100_000);
    }

    return $waiting;
}

function raceOutput(InvokedProcess $process): string
{
    $r = $process->wait();
    expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

    return trim($r->output());
}

/**
 * The suspension holds the workspace row and has written suspended_at; $php starts and must wait for that row. Once the
 * suspension commits, it answers. Returns [its output, whether it waited]; the workspace is writable again afterwards.
 */
function writeDuringSuspension($t, string $php): array
{
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $t->ws->id)->lockForUpdate()->first();
    $locker->table('workspaces')->where('id', $t->ws->id)->update(['suspended_at' => now()]);
    $write = raceWrite($t->ws->id, $t->ann->id, $php);
    $waited = raceWaiters($write, 1, ['%`workspaces`%share mode%', '%`workspaces`%for update%']);
    $locker->commit();
    $out = raceOutput($write);
    DB::table('workspaces')->where('id', $t->ws->id)->update(['suspended_at' => null]);

    return [$out, $waited];
}

function expectRefusedDuringSuspension($t, string $php): void
{
    expect(writeDuringSuspension($t, $php))->toBe(['refused: '.EnsureWorkspaceWritable::MESSAGES['suspended'], 1]);
}

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Operations');
    $this->bug = makeIssue($this->web, $this->ann, ['title' => 'Crash']);
    $this->other = makeIssue($this->web, $this->ann, ['title' => 'Other']);
    $this->opsIssue = makeIssue($this->ops, $this->ann, ['title' => 'Server']);
    $this->comment = app(CommentService::class)->add($this->bug, $this->ann, 'First');
});

test('comments: an add waiting on the issue row commits before the suspension; add, edit, delete and restore after it are refused', function () {
    // The add holds the workspace row (shared) while its insert waits for the issue row, so the suspension waits for the add.
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $this->bug->id)->lockForUpdate()->first();
    $add = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\CommentService::class)->add(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, 'Before')");
    expect(raceWaiters($add, 1, ['%insert into `comments`%']))->toBe(1);
    $suspend = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\WorkspaceService::class)->changeState(\$ws, 'workspace.suspended', \$user)");
    expect(raceWaiters($suspend, 2, ['%insert into `comments`%', '%`workspaces`%for update%']))->toBe(2);
    $locker->commit();
    expect([raceOutput($add), raceOutput($suspend)])->toBe(['saved', 'saved'])
        ->and(Comment::where('body', 'Before')->exists())->toBeTrue();
    DB::table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => null]);

    $deleted = app(CommentService::class)->add($this->bug, $this->ann, 'Gone');
    app(CommentService::class)->delete($deleted, $this->ann);

    expectRefusedDuringSuspension($this, "app(App\\Services\\CommentService::class)->add(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, 'Late')");
    expectRefusedDuringSuspension($this, "app(App\\Services\\CommentService::class)->update(App\\Models\\Comment::findOrFail({$this->comment->id}), 'Edited', 1, \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\CommentService::class)->delete(App\\Models\\Comment::findOrFail({$this->comment->id}), \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\CommentService::class)->restore(App\\Models\\Comment::withTrashed()->findOrFail({$deleted->id}))");

    expect(Comment::where('body', 'Late')->exists())->toBeFalse()
        ->and(Comment::find($this->comment->id)->body)->toBe('First')
        ->and(Comment::onlyTrashed()->whereKey($deleted->id)->exists())->toBeTrue();
});

test('links: a cross-project blocks link and an unlink after the suspension are refused', function () {
    app(LinkService::class)->link($this->bug, LinkType::RelatesTo->value, $this->other, $this->ann);

    expectRefusedDuringSuspension($this, "app(App\\Services\\LinkService::class)->link(App\\Models\\Issue::findOrFail({$this->bug->id}), 'blocks', App\\Models\\Issue::findOrFail({$this->opsIssue->id}), \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\LinkService::class)->unlink(App\\Models\\Issue::findOrFail({$this->bug->id}), 'relates to', App\\Models\\Issue::findOrFail({$this->other->id}), \$user)");

    expect(IssueLink::pluck('type')->map->value->all())->toBe(['relates to']);
});

test('attachments: an upload, a delete and a restore after the suspension are refused', function () {
    $row = fn (string $name, bool $trashed) => tap(Attachment::create([
        'workspace_id' => $this->ws->id, 'issue_id' => $this->bug->id, 'user_id' => $this->ann->id, 'via' => 'web',
        'name' => $name, 'mime' => 'text/plain', 'size' => 5, 'path' => "{$this->ws->id}/{$this->web->id}/{$name}",
    ]), fn ($a) => $trashed && $a->delete());
    $kept = $row('kept.txt', false);
    $gone = $row('gone.txt', true);

    expectRefusedDuringSuspension($this, "\$f = tempnam(sys_get_temp_dir(), 'race'); file_put_contents(\$f, 'hello'); app(App\\Services\\AttachmentService::class)->store(App\\Models\\Issue::with('project')->findOrFail({$this->bug->id}), \$user, \$f, 'late.txt')");
    expectRefusedDuringSuspension($this, "app(App\\Services\\AttachmentService::class)->delete(App\\Models\\Attachment::with('issue')->findOrFail({$kept->id}), \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\AttachmentService::class)->restore(App\\Models\\Attachment::withTrashed()->with('issue')->findOrFail({$gone->id}), \$user)");

    expect(Attachment::withTrashed()->orderBy('id')->get()->map(fn ($a) => [$a->name, $a->trashed()])->all())->toBe([['kept.txt', false], ['gone.txt', true]]);
});

test('reorders: a rank-only board move and a backlog reorder after the suspension are refused', function () {
    $ranks = fn () => Issue::orderBy('id')->pluck('rank')->all();
    $before = $ranks();

    expectRefusedDuringSuspension($this, "app(App\\Services\\BoardService::class)->move(App\\Models\\Issue::findOrFail({$this->other->id}), \$user, ['position' => 0])");
    expectRefusedDuringSuspension($this, "app(App\\Services\\BacklogService::class)->rank(App\\Models\\Issue::findOrFail({$this->other->id}), \$user, ['position' => 0])");

    expect($ranks())->toBe($before);
});

test('issues: a delete and a restore after the suspension are refused', function () {
    app(IssueService::class)->delete($this->other, $this->ann);

    expectRefusedDuringSuspension($this, "app(App\\Services\\IssueService::class)->delete(App\\Models\\Issue::with('project')->findOrFail({$this->bug->id}), \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\IssueService::class)->restore(App\\Models\\Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail({$this->other->id}), \$user)");

    expect(Issue::pluck('id')->all())->toBe([$this->bug->id, $this->opsIssue->id]);
});

test('reactions and watchers: adding or removing either after the suspension is refused', function () {
    app(ReactionService::class)->add($this->comment->load('issue'), Reaction::Heart, $this->ann);
    IssueWatcher::where('issue_id', $this->other->id)->delete();
    $comment = "App\\Models\\Comment::with('issue')->findOrFail({$this->comment->id})";

    expectRefusedDuringSuspension($this, "app(App\\Services\\ReactionService::class)->add({$comment}, App\\Enums\\Reaction::ThumbsUp, \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\ReactionService::class)->remove({$comment}, App\\Enums\\Reaction::Heart, \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\WatcherService::class)->watch(App\\Models\\Issue::findOrFail({$this->other->id}), \$user, \$user)");
    expectRefusedDuringSuspension($this, "app(App\\Services\\WatcherService::class)->unwatch(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, \$user)");

    expect(CommentReaction::pluck('emoji')->map(fn ($e) => $e instanceof Reaction ? $e->value : $e)->all())->toBe([Reaction::Heart->value])
        ->and(IssueWatcher::where('user_id', $this->ann->id)->pluck('issue_id')->sort()->values()->all())->toBe([$this->bug->id, $this->opsIssue->id]);
});

test('PR C fix round 1: two edits of one comment from the same version: one saves, the other is a conflict, never a silent overwrite', function () {
    // Both wait on the issue row; the second must see the first's commit (its version check isn't read from an older snapshot).
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $this->bug->id)->lockForUpdate()->first();
    $edit = fn (string $body) => raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\CommentService::class)->update(App\\Models\\Comment::findOrFail({$this->comment->id}), '{$body}', 1, \$user)");
    $a = $edit('From A');
    expect(raceWaiters($a, 1, ['%`issues`%for update%']))->toBe(1);
    $b = $edit('From B');
    expect(raceWaiters($b, 2, ['%`issues`%for update%']))->toBe(2);
    $locker->commit();

    $out = [raceOutput($a), raceOutput($b)];
    $saved = array_search('saved', $out, true);
    expect($saved)->not->toBeFalse()
        ->and($out[1 - $saved])->toStartWith('refused: ')
        ->and(Comment::find($this->comment->id)->only(['body', 'version']))->toBe(['body' => $saved === 0 ? 'From A' : 'From B', 'version' => 2]);
});

/**
 * PR 112 review: two requests that both loaded the same row race to delete (or restore) it. Both wait on the row; the first
 * makes the change and the second finds it done: no second write, event or activity, and the same 404 as a second request
 * sent after the first.
 */
function twoAtOnce($t, string $table, int $id, string $php): array
{
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table($table)->where('id', $id)->lockForUpdate()->first();
    $a = raceWrite($t->ws->id, $t->ann->id, $php, 'database');
    expect(raceWaiters($a, 1, ["%`{$table}`%"]))->toBe(1);
    $b = raceWrite($t->ws->id, $t->ann->id, $php, 'database');
    expect(raceWaiters($b, 2, ["%`{$table}`%"]))->toBe(2);
    $locker->commit();
    $out = [raceOutput($a), raceOutput($b)];
    sort($out);

    return $out;
}

test('PR 112 review: a comment deleted twice at once is deleted once, with one comment.deleted event', function () {
    makeWebhook($this->web, $this->ann);
    WebhookDelivery::query()->delete();

    expect(twoAtOnce($this, 'comments', $this->comment->id, "app(App\\Services\\CommentService::class)->delete(App\\Models\\Comment::findOrFail({$this->comment->id}), \$user)"))
        ->toBe(["refused: Comment {$this->comment->id} was not found. Get the issue to see its comment ids.", 'saved'])
        ->and(WebhookDelivery::where('event', 'comment.deleted')->count())->toBe(1)
        ->and(Comment::onlyTrashed()->whereKey($this->comment->id)->exists())->toBeTrue();
});

test('PR 112 review: a comment restored twice at once is restored once', function () {
    app(CommentService::class)->delete($this->comment, $this->ann);

    expect(twoAtOnce($this, 'comments', $this->comment->id, "app(App\\Services\\CommentService::class)->restore(App\\Models\\Comment::onlyTrashed()->findOrFail({$this->comment->id}))"))
        ->toBe(["refused: Comment {$this->comment->id} was not found. Get the issue to see its comment ids.", 'saved'])
        ->and(Comment::find($this->comment->id))->not->toBeNull();
});

test('PR 112 review: an issue deleted twice at once is deleted once, with one activity and one issue.deleted event', function () {
    makeWebhook($this->web, $this->ann);
    WebhookDelivery::query()->delete();

    expect(twoAtOnce($this, 'issues', $this->bug->id, "app(App\\Services\\IssueService::class)->delete(App\\Models\\Issue::with('project')->findOrFail({$this->bug->id}), \$user)"))
        ->toBe(["refused: Issue {$this->bug->key} was not found. Search the project's issues to find the right key.", 'saved'])
        ->and(Activity::where('issue_id', $this->bug->id)->where('action', 'deleted')->count())->toBe(1)
        ->and(WebhookDelivery::where('event', 'issue.deleted')->count())->toBe(1)
        // The one deletion's stamp: both come from now() in the same transaction, so at most a second-boundary apart.
        ->and(abs(Issue::onlyTrashed()->whereKey($this->bug->id)->value('deleted_at')->diffInSeconds(Activity::where('issue_id', $this->bug->id)->where('action', 'deleted')->sole()->created_at)))->toBeLessThanOrEqual(1);
});

test('PR 112 review: an issue restored twice at once is restored once, with one activity', function () {
    app(IssueService::class)->delete($this->bug, $this->ann);

    expect(twoAtOnce($this, 'issues', $this->bug->id, "app(App\\Services\\IssueService::class)->restore(App\\Models\\Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail({$this->bug->id}), \$user)"))
        ->toBe(["refused: Issue {$this->bug->key} was not found. Search the project's issues to find the right key.", 'saved'])
        ->and(Activity::where('issue_id', $this->bug->id)->where('action', 'restored')->count())->toBe(1)
        ->and(Issue::find($this->bug->id))->not->toBeNull();
});

/*
 * Step 11 cleanup D2: every write that locks several issues takes them in id order. $first and $second start in turn while
 * another connection holds issue $held; both must be waiting before it lets go. Returns [$first's output, $second's].
 */
function racePair($t, int $held, string $first, string $second): array
{
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $held)->lockForUpdate()->first();
    // Anything but the poll itself that is running a statement is waiting on the held row, or behind the one that is.
    $busy = ['%for update%', '%share mode%', 'insert into %', 'update `issues`%'];
    $a = raceWrite($t->ws->id, $t->ann->id, $first);
    expect(raceWaiters($a, 1, $busy))->toBe(1);
    $b = raceWrite($t->ws->id, $t->ann->id, $second);
    expect(raceWaiters($b, 2, $busy))->toBe(2);
    $locker->commit();

    return [raceOutput($a), raceOutput($b)];
}

/** Makes $bug (the lower id) a sub-task of $other, so locking the parent first is the wrong order. */
function lowerIdSubtask($t): void
{
    app(IssueService::class)->update($t->bug, $t->ann, ['type' => 'Sub-task', 'parent' => $t->other->key]);
}

test('D2: a parent\'s delete, bulk delete or restore racing a retype of its lower-id sub-task never deadlocks', function (string $op) {
    lowerIdSubtask($this);
    if ($op === 'restore') {
        app(IssueService::class)->delete($this->other, $this->ann);
    }
    $run = [
        'delete' => "app(App\\Services\\IssueService::class)->delete(App\\Models\\Issue::with('project')->findOrFail({$this->other->id}), \$user)",
        'bulk delete' => "\$r = app(App\\Services\\BulkEditService::class)->apply(\$user, [['key' => '{$this->other->key}', 'version' => {$this->other->version}]], ['delete' => true], false); throw_if(\$r['skipped'], new RuntimeException(json_encode(\$r)))",
        'restore' => "app(App\\Services\\IssueService::class)->restore(App\\Models\\Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail({$this->other->id}), \$user)",
    ][$op];

    // The retype locks the sub-task, then its parent; it is refused in the end, but holds both rows until then.
    [$retype, $write] = racePair($this, $this->bug->id, "app(App\\Services\\IssueService::class)->update(App\\Models\\Issue::withTrashed()->findOrFail({$this->bug->id}), \$user, ['type' => 'Task'])", $run);

    expect($write)->toBe('saved')
        ->and($retype)->toStartWith('refused: ')
        ->and(Issue::whereKey([$this->bug->id, $this->other->id])->count())->toBe($op === 'restore' ? 2 : 0);
})->with(['delete', 'bulk delete', 'restore']);

test('PR 113 review: a sub-task restored while its parent is being deleted never ends up live under a deleted parent', function (string $first) {
    lowerIdSubtask($this);
    app(IssueService::class)->delete($this->bug->refresh(), $this->ann);
    $delete = "app(App\\Services\\IssueService::class)->delete(App\\Models\\Issue::with('project')->findOrFail({$this->other->id}), \$user)";
    $restore = "app(App\\Services\\IssueService::class)->restore(App\\Models\\Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail({$this->bug->id}), \$user)";

    // Both have seen the parent live before either gets the sub-task's row. A restore that wins is deleted again with the parent.
    $out = $first === 'delete' ? racePair($this, $this->bug->id, $delete, $restore) : racePair($this, $this->bug->id, $restore, $delete);

    expect($out)->toBe($first === 'delete'
        ? ['saved', "refused: {$this->bug->key} is a sub-task of {$this->other->key}, which is deleted. Restore {$this->other->key} first."]
        : ['saved', 'saved'])
        ->and(Issue::whereKey([$this->bug->id, $this->other->id])->count())->toBe(0);
})->with(['delete', 'restore']);

test('D2: adding or removing a link between a parent and its lower-id sub-task, racing the parent\'s delete, never deadlocks', function (string $op) {
    lowerIdSubtask($this);
    if ($op === 'unlink') {
        app(LinkService::class)->link($this->other, LinkType::Blocks->value, $this->bug, $this->ann);
    }
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $this->other->id,
        "app(App\\Services\\LinkService::class)->{$op}({$find($this->other)}, 'blocks', {$find($this->bug)}, \$user)",
        "app(App\\Services\\IssueService::class)->delete({$find($this->other)}->load('project'), \$user)",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::count())->toBe($op === 'link' ? 1 : 0)
        ->and(Issue::whereKey([$this->bug->id, $this->other->id])->count())->toBe(0);
})->with(['link', 'unlink']);

test('D3: a link add that starts while either project is being archived waits, then is refused and writes nothing', function (string $key, string $type) {
    $archiving = $key === 'WEB' ? $this->web : $this->ops;
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $archiving->id)->lockForUpdate()->first();
    $locker->table('projects')->where('id', $archiving->id)->update(['archived_at' => now()]);
    $link = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\LinkService::class)->link(App\\Models\\Issue::findOrFail({$this->bug->id}), '{$type}', App\\Models\\Issue::findOrFail({$this->opsIssue->id}), \$user)");
    $waited = raceWaiters($link, 1, ['%`projects`%share mode%']);
    $locker->commit();

    expect([raceOutput($link), $waited])->toBe(["refused: {$key} is archived. Restore it to make changes.", 1])
        ->and(IssueLink::count())->toBe(0);
})->with(['WEB', 'OPS'])->with(['blocks', 'relates to', 'is duplicated by']);

test('D3: an archive that starts while a link is being added waits for it, so the link is there before the archive', function () {
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $this->opsIssue->id,
        "app(App\\Services\\LinkService::class)->link({$find($this->bug)}, 'relates to', {$find($this->opsIssue)}, \$user)",
        "app(App\\Services\\ProjectService::class)->archive(App\\Models\\Project::findOrFail({$this->ops->id}), \$user)",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::count())->toBe(1)
        ->and($this->ops->refresh()->archived_at)->not->toBeNull();
});

test('D3: a clone with links into another project racing a status merge there never deadlocks', function () {
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->opsIssue, $this->ann);
    // Mapped in OPS only, so the merge takes the OPS row (not WEB's, which the clone holds) and then the workspace row.
    $statuses = app(StatusService::class);
    $from = $statuses->create($this->ws, $this->ann, 'Checking', StatusCategory::InProgress);
    $into = $statuses->create($this->ws, $this->ann, 'Verifying', StatusCategory::InProgress);
    $this->ops->columns()->where('name', 'In Review')->sole()->statuses()->attach([$from->id => ['position' => 1], $into->id => ['position' => 2]]);

    expect(racePair($this, $this->bug->id,
        "app(App\\Services\\IssueService::class)->clone(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, links: true)",
        "app(App\\Services\\StatusService::class)->merge(App\\Models\\Status::findOrFail({$from->id}), 'Verifying', \$user)",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::where('type', LinkType::Blocks)->where('target_issue_id', $this->opsIssue->id)->count())->toBe(2)
        ->and(DB::table('statuses')->where('id', $from->id)->exists())->toBeFalse();
});

test('D3: a clone with links that waits for the linked project\'s archive leaves that link out', function () {
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->opsIssue, $this->ann);
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->other, $this->ann);
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $this->ops->id)->lockForUpdate()->first();
    $locker->table('projects')->where('id', $this->ops->id)->update(['archived_at' => now()]);
    $clone = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\IssueService::class)->clone(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, links: true)");
    $waited = raceWaiters($clone, 1, ['%`projects`%share mode%']);
    $locker->commit();

    expect([raceOutput($clone), $waited])->toBe(['saved', 1])
        ->and(IssueLink::where('type', LinkType::Blocks)->orderBy('id')->pluck('target_issue_id')->all())->toBe([$this->opsIssue->id, $this->other->id, $this->other->id]);
});

test('D2: a clone copying links to a parent and its lower-id sub-task elsewhere, racing that parent\'s delete, never deadlocks', function () {
    $parent = makeIssue($this->ops, $this->ann, ['title' => 'Rack']);
    app(IssueService::class)->update($this->opsIssue, $this->ann, ['type' => 'Sub-task', 'parent' => $parent->key]);
    foreach ([$parent, $this->opsIssue] as $to) {
        app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $to, $this->ann);
    }

    expect(racePair($this, $parent->id,
        "app(App\\Services\\IssueService::class)->clone(App\\Models\\Issue::findOrFail({$this->bug->id}), \$user, links: true)",
        "app(App\\Services\\IssueService::class)->delete(App\\Models\\Issue::with('project')->findOrFail({$parent->id}), \$user)",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::where('type', LinkType::Blocks)->count())->toBe(4)
        ->and(Issue::where('project_id', $this->ops->id)->count())->toBe(0);
});

/*
 * PR D review. On a handful of rows MySQL reads issues by scanning the table and so locks all of it, which hides a wrong
 * order; with these rows, reads by id lock only their own rows, as on a real install.
 */
function manyIssues($t): void
{
    $row = (array) DB::table('issues')->find($t->opsIssue->id);
    $generated = DB::table('information_schema.columns')->where('table_schema', DB::getDatabaseName())->where('table_name', 'issues')->where('extra', 'like', '%GENERATED%')->pluck('column_name')->all();
    $row = array_diff_key($row, array_flip(['id', ...$generated]));
    DB::table('issues')->insert(array_map(fn ($n) => ['number' => 1000 + $n] + $row, range(1, 500)));
    DB::statement('analyze table issues');
}

test('PR D review: at a real table size, a parent\'s delete racing a retype of, or a link to, its lower-id sub-task never deadlocks', function (string $op) {
    lowerIdSubtask($this);
    manyIssues($this);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";
    $delete = "app(App\\Services\\IssueService::class)->delete({$find($this->other)}->load('project'), \$user)";

    [$first, $second] = $op === 'retype'
        ? racePair($this, $this->bug->id, "app(App\\Services\\IssueService::class)->update({$find($this->bug)}, \$user, ['type' => 'Task'])", $delete)
        : racePair($this, $this->other->id, "app(App\\Services\\LinkService::class)->link({$find($this->other)}, 'blocks', {$find($this->bug)}, \$user)", $delete);

    expect($second)->toBe('saved')->and($first)->not->toStartWith('db: ')
        ->and(Issue::whereKey([$this->bug->id, $this->other->id])->count())->toBe(0);
})->with(['retype', 'link']);

test('PR D review: opposite links across two projects racing a bulk update of both issues never deadlock', function (string $type) {
    manyIssues($this);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    // The link names OPS first, the bulk update takes both projects FOR UPDATE.
    expect(racePair($this, $this->bug->id,
        "app(App\\Services\\LinkService::class)->link({$find($this->opsIssue)}, '{$type}', {$find($this->bug)}, \$user)",
        "app(App\\Services\\IssueService::class)->updateMany(\$user, [['key' => 'OPS-1', 'priority' => 'high'], ['key' => 'WEB-1', 'priority' => 'high']])",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::count())->toBe(1)
        ->and(Issue::where('priority', 'high')->count())->toBe(2);
})->with(['blocks', 'duplicates', 'relates to']);

test('PR D review: a clone with links racing a link the other way between the same projects never deadlocks', function () {
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->opsIssue, $this->ann);
    manyIssues($this);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $this->opsIssue->id,
        "app(App\\Services\\IssueService::class)->clone({$find($this->bug)}, \$user, links: true)",
        "app(App\\Services\\LinkService::class)->link({$find($this->opsIssue)}, 'duplicates', {$find($this->bug)}, \$user)",
    ))->toBe(['saved', 'saved'])
        ->and(IssueLink::where('type', LinkType::Blocks)->count())->toBe(2)
        ->and(IssueLink::where('type', LinkType::Duplicates)->count())->toBe(1);
});

// New in PR D (saved on 4457c37): insert() now holds the new original before the replaced one's activity locks it.
test('PR D review: replacing the original with its own sub-task racing the old original\'s delete', function () {
    // bug = O (old original, lowest id), other = S (the duplicate), sub = N (O's sub-task).
    $sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'Sub-task', 'parent' => $this->bug->key]);
    app(LinkService::class)->link($this->other, LinkType::Duplicates->value, $this->bug, $this->ann);
    manyIssues($this);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $sub->id,
        "app(App\\Services\\LinkService::class)->link({$find($this->other)}, 'duplicates', {$find($sub)}, \$user)",
        "app(App\\Services\\IssueService::class)->delete({$find($this->bug)}->load('project'), \$user)",
    ))->toBe(['saved', 'saved']);
});

// Older than PR D: the same deadlock on 4457c37.
test('PR D review: a sub-task that duplicates its parent gets another original, racing the parent\'s delete', function () {
    $sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'Sub-task', 'parent' => $this->bug->key]);
    app(LinkService::class)->link($sub, LinkType::Duplicates->value, $this->bug, $this->ann);
    manyIssues($this);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $sub->id,
        "app(App\\Services\\LinkService::class)->link({$find($sub)}, 'duplicates', {$find($this->other)}, \$user)",
        "app(App\\Services\\IssueService::class)->delete({$find($this->bug)}->load('project'), \$user)",
    ))->toBe(['saved', 'saved']);
});

// Older than PR D: the same deadlock on 4457c37.
test('PR D review: an unlink racing a rank renumber', function () {
    // Rank order other, mid, bug, last; ids bug < other < mid < last. No gap between other and mid, so the move renumbers in rank order.
    $mid = makeIssue($this->web, $this->ann, ['title' => 'Mid']);
    $last = makeIssue($this->web, $this->ann, ['title' => 'Last']);
    foreach ([[$this->other, 1], [$mid, 2], [$this->bug, 3], [$last, 4]] as [$i, $rank]) {
        DB::table('issues')->where('id', $i->id)->update(['rank' => $rank]);
    }
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->other, $this->ann);
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";

    expect(racePair($this, $mid->id,
        "app(App\\Services\\BacklogService::class)->rank({$find($last)}, \$user, ['position' => 1])",
        "app(App\\Services\\LinkService::class)->unlink({$find($this->bug)}, 'blocks', {$find($this->other)}, \$user)",
    ))->toBe(['saved', 'saved']);
});

// Older than PR D: unlink never rechecked the archive.
test('PR D review: an unlink racing an archive', function () {
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->other, $this->ann);
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $this->web->id)->lockForUpdate()->first();
    $locker->table('projects')->where('id', $this->web->id)->update(['archived_at' => now()]);
    $p = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\LinkService::class)->unlink(App\\Models\\Issue::findOrFail({$this->bug->id}), 'blocks', App\\Models\\Issue::findOrFail({$this->other->id}), \$user)");
    raceWaiters($p, 1, ['%`projects`%share mode%']);
    $locker->commit();
    expect(raceOutput($p))->toBe('refused: WEB is archived. Restore it to make changes.');
});

// PurgeDeletedIssues, unchanged by PR D: permanent loss of a live issue. On 4457c37 the restore times out waiting instead.
test('PR D review: an issue restored after the purge listed it is kept', function () {
    foreach ([$this->bug, $this->other] as $i) {
        app(IssueService::class)->delete($i, $this->ann);
    }
    DB::table('issues')->whereIn('id', [$this->bug->id, $this->other->id])->update(['deleted_at' => now()->subDays(31)]);
    manyIssues($this);
    // The purge has listed both and waits on the first; the second is restored (committed) before its turn.
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $this->bug->id)->lockForUpdate()->first();
    $purge = raceWrite($this->ws->id, $this->ann->id, "Illuminate\\Support\\Facades\\Artisan::call('issues:purge')");
    expect(raceWaiters($purge, 1, ['%update `issues`%', 'delete from `issues`%', '%`issues`%for update%', '%insert into%']))->toBe(1);
    app(IssueService::class)->restore(Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail($this->other->id), $this->ann);
    $locker->commit();
    expect(raceOutput($purge))->toBe('saved')->and(Issue::find($this->other->id))->not->toBeNull()->and(Issue::withTrashed()->find($this->bug->id))->toBeNull();
});

test('PR D review: a sub-task restored with its parent after the purge listed them is kept, with its files', function () {
    $sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'Sub-task', 'parent' => $this->other->key]);
    $file = raceAttachment($this, $sub, 'kept.txt');
    foreach ([$this->bug, $this->other] as $i) {
        app(IssueService::class)->delete($i, $this->ann);
    }
    DB::table('issues')->whereIn('id', [$this->bug->id, $this->other->id, $sub->id])->update(['deleted_at' => now()->subDays(31)]);
    manyIssues($this);
    $out = purgeHeldAt('issues', $this->bug->id, $this, fn () => app(IssueService::class)->restore(Issue::onlyTrashed()->with(['project', 'issueType'])->findOrFail($this->other->id), $this->ann));

    expect($out)->toBe('saved')->and(Issue::withTrashed()->find($this->bug->id))->toBeNull()
        ->and(Issue::whereKey([$this->other->id, $sub->id])->count())->toBe(2)
        ->and(Attachment::find($file->id))->not->toBeNull();
});

test('PR D review: a sub-task that is live under a deleted parent past the cutoff keeps both from the purge', function () {
    $sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'Sub-task', 'parent' => $this->bug->key]);
    DB::table('issues')->where('id', $this->bug->id)->update(['deleted_at' => now()->subDays(31)]);
    suspensionLocker(); // afterEach reads it
    $this->artisan('issues:purge')->assertSuccessful();

    expect(Issue::find($sub->id)?->parent_id)->toBe($this->bug->id)->and(Issue::onlyTrashed()->find($this->bug->id))->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'issue.purged')->count())->toBe(0);
});

test('PR D review: an attachment restored after the purge listed it is kept', function () {
    [$gone, $kept] = [raceAttachment($this, $this->bug, 'gone.txt'), raceAttachment($this, $this->bug, 'kept.txt')];
    DB::table('attachments')->update(['deleted_at' => now()->subDays(31)]);
    $out = purgeHeldAt('attachments', $gone->id, $this, fn () => app(AttachmentService::class)->restore(Attachment::onlyTrashed()->with('issue')->findOrFail($kept->id), $this->ann));

    expect($out)->toBe('saved')->and(Attachment::withTrashed()->pluck('id')->all())->toBe([$kept->id]);
});

function raceAttachment($t, Issue $issue, string $name): Attachment
{
    return Attachment::create([
        'workspace_id' => $t->ws->id, 'issue_id' => $issue->id, 'user_id' => $t->ann->id, 'via' => 'web',
        'name' => $name, 'mime' => 'text/plain', 'size' => 5, 'path' => "{$t->ws->id}/{$t->web->id}/{$name}",
    ]);
}

/** Starts issues:purge while another connection holds row $id of $table, runs $meanwhile once the purge waits there, then lets go. */
function purgeHeldAt(string $table, int $id, $t, Closure $meanwhile): string
{
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table($table)->where('id', $id)->lockForUpdate()->first();
    $purge = raceWrite($t->ws->id, $t->ann->id, "Illuminate\\Support\\Facades\\Artisan::call('issues:purge')");
    expect(raceWaiters($purge, 1, ['%update `issues`%', 'delete from %', '%for update%', '%insert into%']))->toBe(1);
    $meanwhile();
    $locker->commit();

    return raceOutput($purge);
}

test('PR D review: an unlink still goes through when only the other project is being archived', function () {
    app(LinkService::class)->link($this->bug, LinkType::Blocks->value, $this->opsIssue, $this->ann);
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $this->ops->id)->lockForUpdate()->first();
    $locker->table('projects')->where('id', $this->ops->id)->update(['archived_at' => now()]);
    $p = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\LinkService::class)->unlink(App\\Models\\Issue::findOrFail({$this->opsIssue->id}), 'is blocked by', App\\Models\\Issue::findOrFail({$this->bug->id}), \$user)");
    $waited = raceWaiters($p, 1, ['%`projects`%share mode%']);
    $locker->commit();

    expect([raceOutput($p), $waited])->toBe(['saved', 1])->and(IssueLink::count())->toBe(0);
});

test('PR D review: a replacement whose original changed while it waited starts again and replaces the new one', function () {
    $third = makeIssue($this->web, $this->ann, ['title' => 'Third']);
    app(LinkService::class)->link($this->other, LinkType::Duplicates->value, $this->bug, $this->ann);
    manyIssues($this);
    $locker = suspensionLocker();
    $locker->beginTransaction();
    $locker->table('issues')->where('id', $third->id)->lockForUpdate()->first();
    $find = fn (Issue $i) => "App\\Models\\Issue::findOrFail({$i->id})";
    $p = raceWrite($this->ws->id, $this->ann->id, "app(App\\Services\\LinkService::class)->link({$find($this->other)}, 'duplicates', {$find($third)}, \$user)");
    expect(raceWaiters($p, 1, ['%`issues`%share mode%']))->toBe(1);
    app(LinkService::class)->link($this->other, LinkType::Duplicates->value, $this->opsIssue, $this->ann);
    $locker->commit();

    expect(raceOutput($p))->toBe('saved')
        ->and(IssueLink::pluck('target_issue_id')->all())->toBe([$third->id])
        ->and(Activity::where('issue_id', $this->opsIssue->id)->whereIn('action', ['linked', 'unlinked'])->orderBy('id')->pluck('action')->all())->toBe(['linked', 'unlinked'])
        ->and(Activity::where('issue_id', $this->bug->id)->where('action', 'unlinked')->count())->toBe(1);
});
