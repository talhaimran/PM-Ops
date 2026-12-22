<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Exceptions\WorkspaceNotWritable;
use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AttachmentService;
use App\Services\BoardService;
use App\Services\CommentService;
use App\Services\Entitlements;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\MembershipService;
use App\Services\SprintService;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-R4, 7-R5, 7-R8): one activity row (or service call) is one event, one outbox row per matching active webhook.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Operations');
    $this->ws = $this->project->workspace;
    $this->all = makeWebhook($this->project, $this->ann)['webhook'];
    $this->commentsOnly = makeWebhook($this->project, $this->ann, ['events' => ['comment.added']])['webhook'];
    $this->issue = makeIssue($this->project, $this->ann, ['title' => 'First']);
    WebhookDelivery::query()->delete();
    Queue::fake();
});

/** @return list<string> the events queued for $hook, oldest first */
function sent($hook): array
{
    return WebhookDelivery::where('webhook_id', $hook->id)->orderBy('created_at')->orderBy('id')->pluck('event')->all();
}

test('each change maps to exactly one event for a subscribed webhook', function (Closure $change, array $events) {
    $change($this);

    expect(sent($this->all))->toBe($events);
})->with([
    'created' => [fn ($t) => makeIssue($t->project, $t->ann), ['issue.created']],
    'fields updated' => [fn ($t) => app(IssueService::class)->update($t->issue, $t->ann, ['title' => 'Renamed', 'priority' => 'high']), ['issue.updated']],
    'board move' => [fn ($t) => app(BoardService::class)->move($t->issue, $t->ann, ['status' => 'In Progress']), ['issue.moved']],
    'resolved' => [fn ($t) => app(BoardService::class)->move($t->issue, $t->ann, ['status' => 'Done']), ['issue.resolved']],
    'deleted' => [fn ($t) => app(IssueService::class)->delete($t->issue, $t->ann), ['issue.deleted']],
    'comment added' => [fn ($t) => app(CommentService::class)->add($t->issue, $t->ann, 'Hello'), ['comment.added']],
    'attachment added' => [fn ($t) => app(AttachmentService::class)->store($t->issue, $t->ann, UploadedFile::fake()->createWithContent('a.txt', 'hi'), 'a.txt'), ['attachment.added']],
]);

test('reopen, restore, comment edit and delete, unlink each send one event', function () {
    app(BoardService::class)->move($this->issue, $this->ann, ['status' => 'Done']);
    app(BoardService::class)->move($this->issue->fresh(), $this->ann, ['status' => 'To Do']);
    app(IssueService::class)->delete($this->issue->fresh(), $this->ann);
    app(IssueService::class)->restore(Issue::withTrashed()->find($this->issue->id), $this->ann);
    $comment = app(CommentService::class)->add($this->issue->fresh(), $this->ann, 'Hello');
    app(CommentService::class)->update($comment, 'Hello again', 1, $this->ann);
    app(CommentService::class)->update(Comment::find($comment->id), 'Hello again', 2, $this->ann);
    app(CommentService::class)->delete(Comment::find($comment->id), $this->ann);

    expect(sent($this->all))->toBe(['issue.resolved', 'issue.reopened', 'issue.deleted', 'issue.restored', 'comment.added', 'comment.edited', 'comment.deleted'])
        ->and(sent($this->commentsOnly))->toBe(['comment.added']);
});

test('a link within the project sends one event per issue; across projects only this project\'s side', function () {
    $two = makeIssue($this->project, $this->ann);
    $opsIssue = makeIssue($this->ops, $this->ann);
    $opsHook = makeWebhook($this->ops, $this->ann, ['events' => ['link.added', 'link.removed']])['webhook'];
    WebhookDelivery::query()->delete();
    $links = app(LinkService::class);

    $links->link($this->issue, 'blocks', $two, $this->ann);
    expect(sent($this->all))->toBe(['link.added', 'link.added']);

    $links->link($this->issue, 'relates to', $opsIssue, $this->ann);
    $links->unlink($this->issue, 'relates to', $opsIssue, $this->ann);
    expect(sent($this->all))->toBe(['link.added', 'link.added', 'link.added', 'link.removed'])
        ->and(sent($opsHook))->toBe(['link.added', 'link.removed'])
        ->and(WebhookDelivery::where('webhook_id', $opsHook->id)->get()->pluck('payload.issue.key')->unique()->all())->toBe(['OPS-1']);
});

test('sprint start and complete send sprint events (start names its actor)', function () {
    $sprints = app(SprintService::class);
    $sprint = $sprints->create($this->project, ['name' => 'S1']);

    $sprints->start($sprint, [], $this->ann);
    $sprints->complete($sprint->fresh(), $this->ann, 'backlog');

    expect(sent($this->all))->toBe(['sprint.started', 'sprint.completed']);
    $started = WebhookDelivery::where('event', 'sprint.started')->sole()->payload;
    expect($started['sprint'])->toMatchArray(['name' => 'S1', 'state' => 'active'])->and($started['actor']['name'])->toBe('Ann Admin')->and($started['issue'])->toBeNull();
});

test('each outbox row queues one job carrying only its id', function () {
    makeIssue($this->project, $this->ann);

    $delivery = WebhookDelivery::sole();
    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(DeliverWebhook::class, fn ($job) => $job->deliveryId === $delivery->id);
    expect((new ReflectionClass(DeliverWebhook::class))->getConstructor()->getParameters())->toHaveCount(1);
    expect(strlen($delivery->id))->toBe(26);
});

test('nothing is sent for an inactive webhook, on Free, in a suspended workspace, or for a rolled-back change', function () {
    $this->all->forceFill(['active' => false])->save();
    makeIssue($this->project, $this->ann);
    expect(sent($this->all))->toBe([]);

    $this->all->forceFill(['active' => true])->save();
    app(Entitlements::class)->set($this->ws, Entitlement::Webhooks, false, 'plan');
    app(CommentService::class)->add($this->issue, $this->ann, 'x');
    expect(WebhookDelivery::count())->toBe(0);

    app(Entitlements::class)->unset($this->ws, Entitlement::Webhooks);
    $this->ws->forceFill(['suspended_at' => now()])->save();
    // Step 11 cleanup C2: the write itself is now refused under the workspace lock, so nothing is emitted either.
    expect(fn () => app(CommentService::class)->add($this->issue, $this->ann, 'x'))->toThrow(WorkspaceNotWritable::class);
    expect(WebhookDelivery::count())->toBe(0);

    $this->ws->forceFill(['suspended_at' => null])->save();
    try {
        DB::transaction(function () {
            makeIssue($this->project, $this->ann);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    expect(WebhookDelivery::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a filter (only bugs) skips a task and sends a bug, evaluated on the webhook\'s project only', function () {
    $bugs = makeWebhook($this->project, $this->ann, ['events' => ['issue.created'], 'filter' => ['type' => 'bug']])['webhook'];

    makeIssue($this->project, $this->ann, ['type' => 'task']);
    makeIssue($this->project, $this->ann, ['type' => 'bug']);
    makeIssue($this->ops, $this->ann, ['type' => 'bug']);

    expect(WebhookDelivery::where('webhook_id', $bugs->id)->get()->pluck('payload.issue.key')->all())->toBe(['WEB-3']);
});

test('sprint events ignore the filter', function () {
    $bugs = makeWebhook($this->project, $this->ann, ['events' => ['sprint.started'], 'filter' => ['type' => 'bug']])['webhook'];
    $sprints = app(SprintService::class);

    $sprints->start($sprints->create($this->project, ['name' => 'S1']), [], $this->ann);

    expect(sent($bugs))->toBe(['sprint.started']);
});

test('when the filter\'s owner can no longer see the project the webhook turns off (filter_owner_left) with notices', function () {
    $bob = addMember($this->project, User::factory()->create(['name' => 'Bob Admin']), ProjectRole::Admin);
    $bugs = makeWebhook($this->project, $bob, ['events' => ['issue.created'], 'filter' => ['type' => 'bug']])['webhook'];
    app(MembershipService::class)->remove($this->project, $bob);

    makeIssue($this->project, $this->ann, ['type' => 'bug']);
    makeIssue($this->project, $this->ann, ['type' => 'bug']);

    expect($bugs->fresh())->active->toBeFalse()->disabled_reason->toBe('filter_owner_left')
        ->and(sent($bugs))->toBe([])
        ->and(AuditLog::where('action', 'webhook.disabled')->sole())->actor_type->toBe('system')
        ->and(AuditLog::where('action', 'webhook.disabled')->sole()->metadata)->toMatchArray(['reason' => 'filter_owner_left', 'url_host' => 'hooks.example.com']);
    $notes = InboxItem::where('event', 'webhook_disabled')->get();
    expect($notes)->toHaveCount(1)->and($notes[0]->user_id)->toBe($this->ann->id)->and($notes[0]->issue_id)->toBeNull();
});

test('outbox rows are written in the change\'s transaction; the job is queued only after it commits (PR 78 review)', function () {
    DB::transaction(function () {
        app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Inside']);
        app(CommentService::class)->add($this->issue, $this->ann, 'Inside too');

        expect(sent($this->all))->toBe(['issue.updated', 'comment.added']);
        Queue::assertNothingPushed();
    });

    Queue::assertPushed(DeliverWebhook::class, 3);
});

test('comment edit and delete, sprint start and complete also write their rows inside the transaction', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->ann, 'Hello');
    $sprints = app(SprintService::class);
    $sprint = $sprints->create($this->project, ['name' => 'S1']);
    Queue::fake();

    DB::transaction(function () use ($comment, $sprints, $sprint) {
        app(CommentService::class)->update($comment, 'Edited', 1, $this->ann);
        app(CommentService::class)->delete(Comment::find($comment->id), $this->ann);
        $sprints->start($sprint, [], $this->ann);
        $sprints->complete($sprint->fresh(), $this->ann, 'backlog');

        expect(WebhookDelivery::where('webhook_id', $this->all->id)->whereIn('event', ['comment.edited', 'comment.deleted', 'sprint.started', 'sprint.completed'])->count())->toBe(4);
        Queue::assertNothingPushed();
    });

    Queue::assertPushed(DeliverWebhook::class, 4);
});

test('a rolled-back change leaves no outbox row and queues nothing', function () {
    try {
        DB::transaction(function () {
            app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Gone']);
            expect(WebhookDelivery::count())->toBe(1);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::count())->toBe(0)->and($this->issue->fresh()->title)->toBe('First');
    Queue::assertNothingPushed();
});

test('a failure in the webhook code is reported and never undoes the person\'s change', function () {
    makeWebhook($this->project, $this->ann, ['events' => ['issue.updated'], 'filter' => ['type' => 'bug']]);
    $this->mock(FilterService::class, fn ($m) => $m->shouldReceive('apply')->andThrow(new RuntimeException('filter broke')));
    Exceptions::fake();

    DB::transaction(fn () => app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Saved anyway']));

    expect($this->issue->fresh()->title)->toBe('Saved anyway');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'filter broke');
});

test('a project without webhooks costs one webhook query per activity', function () {
    $quiet = makeProject($this->ann, 'QUI', 'Quiet');
    $issue = makeIssue($quiet, $this->ann);
    DB::enableQueryLog();

    app(IssueService::class)->update($issue, $this->ann, ['title' => 'Renamed']);

    $webhookQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'webhook'));
    expect($webhookQueries)->toHaveCount(1);
});

test('a deadlock in the webhook part is not swallowed: it reaches the caller so the change fails cleanly', function () {
    makeWebhook($this->project, $this->ann, ['events' => ['issue.updated'], 'filter' => ['type' => 'bug']]);
    $this->mock(FilterService::class, fn ($m) => $m->shouldReceive('apply')->andThrow(new DeadlockException('Deadlock found when trying to get lock; try restarting transaction')));
    Exceptions::fake();

    expect(fn () => DB::transaction(fn () => app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Lost'])))
        ->toThrow(DeadlockException::class);
    Exceptions::assertNotReported(DeadlockException::class);
});

test('a failed dispatch after commit is reported, the change still returns and the row stays pending for the sweep', function () {
    Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
    Exceptions::fake();

    $issue = app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Committed']);

    expect($issue->title)->toBe('Committed')->and($this->issue->fresh()->title)->toBe('Committed')
        ->and(WebhookDelivery::where('event', 'issue.updated')->sole()->status)->toBe('pending');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'queue down');
});

test('a filter owner who left: inside the transaction the webhook is only skipped; it is turned off once after commit, not on rollback', function () {
    $bob = addMember($this->project, User::factory()->create(['name' => 'Bob Admin']), ProjectRole::Admin);
    $tasks = makeWebhook($this->project, $bob, ['events' => ['issue.updated'], 'filter' => ['type' => 'task']])['webhook'];
    app(MembershipService::class)->remove($this->project, $bob);
    $audits = fn () => AuditLog::where('action', 'webhook.disabled')->count();

    try {
        DB::transaction(function () {
            app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Rolled back']);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    expect($tasks->fresh()->active)->toBeTrue()->and($audits())->toBe(0);

    DB::transaction(function () use ($tasks, $audits) {
        app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Kept']);
        app(IssueService::class)->update($this->issue->fresh(), $this->ann, ['title' => 'Kept again']);

        expect(sent($tasks))->toBe([])
            ->and($tasks->fresh()->active)->toBeTrue()
            ->and($audits())->toBe(0)
            ->and(InboxItem::where('event', 'webhook_disabled')->count())->toBe(0);
    });

    expect($tasks->fresh())->active->toBeFalse()->disabled_reason->toBe('filter_owner_left')
        ->and($audits())->toBe(1)
        ->and(InboxItem::where('event', 'webhook_disabled')->count())->toBe(1);
});

// Spec 7.14: changes are old → new (owner ruling 2026-12-21, over 7-R4). A deleted comment's body is still never sent.
test('comment.edited sends the old and new body, without email addresses; comment.deleted sends neither', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->ann, 'Ask ann@example.com first');
    app(CommentService::class)->update($comment, 'Ask bob@other.test instead', 1, $this->ann);
    app(CommentService::class)->delete(Comment::find($comment->id), $this->ann);

    $payload = fn (string $event) => WebhookDelivery::where('webhook_id', $this->all->id)->where('event', $event)->sole()->payload['changes'];

    expect($payload('comment.edited')['body'])->toEqual(['from' => 'Ask Ann Admin first', 'to' => 'Ask [email] instead'])
        ->and($payload('comment.deleted'))->toBe([]);
});
