<?php

use App\Enums\LinkType;
use App\Enums\Reaction;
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
use App\Services\CommentService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\ReactionService;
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
