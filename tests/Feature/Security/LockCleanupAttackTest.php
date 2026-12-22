<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Enums\Reaction;
use App\Exceptions\WorkspaceNotWritable;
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
use App\Services\ProjectService;
use App\Services\ReactionService;
use App\Services\SprintService;
use App\Services\WatcherService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Step 11 cleanup PR C (review): the paths that now take project, then workspace (shared), then their own rows can't be
 * used to write by a read-only token or a Viewer, answer workspace_suspended (never a 500) when a suspension lands after
 * the request check, refuse an archived project, never move an issue into a sprint while sprints are off, and an edited
 * comment's old text reaches only its own project's webhooks.
 */

const LC_SUSPENDED = 'This workspace is suspended. You can view and export, but not make changes.';
const LC_ARCHIVED = 'WEB is archived. Restore it to make changes.';
const LC_SPRINTS_OFF = 'WEB has sprints turned off. Turn them on in project settings, or leave sprint out.';

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->one = makeIssue($this->web, $this->ann, ['title' => 'One']);   // WEB-1
    $this->two = makeIssue($this->web, $this->ann, ['title' => 'Two']);   // WEB-2
    $this->opsIssue = makeIssue($this->ops, $this->ann);                 // OPS-1
    [, $this->token] = makeAgent($this->ann, AgentLevel::Delete);
    [, $this->readToken] = makeAgent($this->ann, AgentLevel::Read);
    $this->viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    // Existing rows for the remove/edit paths: a comment written by the token's agent, a reaction on it, a link.
    $this->comment = Comment::findOrFail(asToken($this->token)->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'Hello'])->assertCreated()->json('data.id'));
    app(LinkService::class)->link($this->one, 'blocks', $this->two, $this->ann);
    CommentReaction::create(['comment_id' => $this->comment->id, 'emoji' => Reaction::Eyes->value, 'reactor' => 'u'.$this->ann->id, 'user_id' => $this->ann->id, 'via' => 'web', 'created_at' => now()]);

    // Everything the paths below could write, compared before and after.
    $this->state = fn () => [
        'comments' => Comment::withTrashed()->orderBy('id')->get(['id', 'body', 'deleted_at', 'version'])->toArray(),
        'reactions' => CommentReaction::orderBy('id')->pluck('id')->all(),
        'links' => IssueLink::orderBy('id')->pluck('id')->all(),
        'watchers' => IssueWatcher::orderBy('id')->get(['issue_id', 'user_id', 'source'])->toArray(),
        'issues' => Issue::withTrashed()->orderBy('id')->get(['id', 'rank', 'deleted_at', 'sprint_id', 'version'])->toArray(),
    ];

    // Lands a change when the next transaction begins (after the request's middleware and policy checks), once per arm().
    $this->armed = null;
    Event::listen(TransactionBeginning::class, function () {
        if ($change = $this->armed) {
            $this->armed = null;
            $change();
        }
    });
    $this->suspendNext = fn () => $this->armed = fn () => DB::table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => now()]);
    $this->archiveNext = fn () => $this->armed = fn () => DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => now()]);
    $this->unsuspend = fn () => DB::table('workspaces')->where('id', $this->ws->id)->update(['suspended_at' => null]);
});

/** REST write paths this PR put under the workspace lock: [method, uri, body]. */
function lcRestPaths($t): array
{
    $c = $t->comment->id;

    return [
        'comment add' => ['POST', '/api/v1/issues/WEB-1/comments', ['body' => 'Late']],
        'comment edit' => ['PATCH', "/api/v1/comments/{$c}", ['body' => 'Late', 'version' => 1]],
        'comment delete' => ['DELETE', "/api/v1/comments/{$c}", []],
        'reaction add' => ['POST', "/api/v1/comments/{$c}/reactions", ['emoji' => Reaction::ThumbsUp->value]],
        'link add' => ['POST', '/api/v1/issues/WEB-1/links', ['type' => 'relates to', 'to' => 'WEB-2']],
        'link remove' => ['DELETE', '/api/v1/issues/WEB-1/links', ['type' => 'blocks', 'to' => 'WEB-2']],
        'watch' => ['POST', '/api/v1/issues/WEB-2/watchers', []],
        'move' => ['POST', '/api/v1/issues/WEB-2/move', ['position' => 0]],
        'rank' => ['POST', '/api/v1/issues/WEB-2/rank', ['position' => 0]],
        'delete' => ['DELETE', '/api/v1/issues/WEB-2', ['confirm' => true]],
    ];
}

/** The same paths as MCP tools: [tool, arguments]. */
function lcMcpPaths($t): array
{
    $c = $t->comment->id;

    return [
        'add_comment' => ['issue' => 'WEB-1', 'body' => 'Late'],
        'update_comment' => ['comment_id' => $c, 'body' => 'Late', 'version' => 1],
        'delete_comment' => ['comment_id' => $c],
        'add_reaction' => ['comment_id' => $c, 'emoji' => Reaction::ThumbsUp->value],
        'link_issues' => ['from' => 'WEB-1', 'type' => 'relates to', 'to' => 'WEB-2'],
        'unlink_issues' => ['from' => 'WEB-1', 'type' => 'blocks', 'to' => 'WEB-2'],
        'watch_issue' => ['issue' => 'WEB-2'],
        'move_issue' => ['issue' => 'WEB-2', 'position' => 0],
        'rank_backlog' => ['issue' => 'WEB-2', 'position' => 0],
        'delete_issue' => ['issue' => 'WEB-2', 'confirm' => true],
    ];
}

function lcMcp(string $token, string $tool, array $arguments)
{
    return asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]);
}

test('a read-only token writes nothing through the new paths, on REST or MCP', function () {
    $before = ($this->state)();

    foreach (lcRestPaths($this) as $name => [$method, $uri, $body]) {
        expect(asToken($this->readToken)->json($method, $uri, $body)->status())->toBe(403, "REST {$name}");
    }
    foreach (lcMcpPaths($this) as $tool => $args) {
        $response = lcMcp($this->readToken, $tool, $args)->assertOk();
        expect($response->json('result.isError') === true || $response->json('error') !== null)->toBeTrue("MCP {$tool}");
    }
    expect(($this->state)())->toEqual($before);
});

test('a Viewer writes nothing through the new web paths', function () {
    app(IssueService::class)->delete($this->two, $this->ann);
    $before = ($this->state)();
    $c = $this->comment->id;
    $this->actingAs($this->viewer);

    $this->post(w('/issues/WEB-1/comments'), ['body' => 'Late'])->assertForbidden();
    $this->post(w("/comments/{$c}/reactions"), ['emoji' => Reaction::ThumbsUp->value])->assertForbidden();
    $this->delete(w("/comments/{$c}"))->assertForbidden();
    $this->post(w('/issues/WEB-2/restore'))->assertForbidden();
    $this->delete(w('/issues/WEB-1'), ['confirm' => true])->assertForbidden();
    $this->post(w('/issues/WEB-1/move'), ['position' => 1])->assertForbidden();
    expect(($this->state)())->toEqual($before);
});

test('a suspension landing after the request check is a 403 workspace_suspended on every new REST path, never a 500', function () {
    $before = ($this->state)();

    foreach (lcRestPaths($this) as $name => [$method, $uri, $body]) {
        ($this->unsuspend)();
        ($this->suspendNext)();
        $response = asToken($this->token)->json($method, $uri, $body);
        expect($this->armed)->toBeNull("{$name}: no transaction ran")
            ->and([$response->status(), $response->json()])->toEqual([403, ['error' => 'workspace_suspended', 'message' => LC_SUSPENDED]], "REST {$name}");
    }
    ($this->unsuspend)();
    // Reaction remove and unwatch (they need their row to exist, so run last).
    foreach ([['DELETE', "/api/v1/comments/{$this->comment->id}/reactions", ['emoji' => Reaction::Eyes->value]], ['DELETE', '/api/v1/issues/WEB-1/watchers', []]] as [$method, $uri, $body]) {
        ($this->unsuspend)();
        ($this->suspendNext)();
        asToken($this->token)->json($method, $uri, $body)->assertForbidden()->assertExactJson(['error' => 'workspace_suspended', 'message' => LC_SUSPENDED]);
    }
    expect(($this->state)())->toEqual($before);
});

test('a suspension landing after the check refuses each new MCP path with its message, never a 500', function () {
    $before = ($this->state)();

    foreach (lcMcpPaths($this) as $tool => $args) {
        ($this->unsuspend)();
        ($this->suspendNext)();
        $response = lcMcp($this->token, $tool, $args)->assertOk();
        // The same shape as the up-front check: the sentence, then REST's {error, message}.
        expect([$response->json('result.isError'), $response->json('result.content.0.text')])
            ->toBe([true, LC_SUSPENDED."\n\n".json_encode(['error' => 'workspace_suspended', 'message' => LC_SUSPENDED])], "MCP {$tool}");
    }
    expect(($this->state)())->toEqual($before);
});

test('a suspension landing after the check refuses web attachment delete and restore, web bulk delete and the services', function () {
    $file = tempnam(sys_get_temp_dir(), 'lc');
    file_put_contents($file, 'hello');
    $attachment = app(AttachmentService::class)->store($this->one, $this->ann, $file, 'a.txt');
    @unlink($file);
    $before = ($this->state)();

    ($this->suspendNext)();
    $this->actingAs($this->ann)->from(w('/issues/WEB-1'))->delete(w("/attachments/{$attachment->id}"))->assertSessionHas('warning', LC_SUSPENDED);
    expect(Attachment::whereKey($attachment->id)->exists())->toBeTrue();

    ($this->unsuspend)();
    ($this->suspendNext)();
    $this->from(w('/search'))->post(w('/bulk-edit/apply'), ['items' => [['key' => 'WEB-1', 'version' => 1], ['key' => 'WEB-2', 'version' => 1]], 'changes' => ['delete' => true]])
        ->assertSessionHas('warning', LC_SUSPENDED);

    // Service entry points a person or a run reaches (watch as manual, restore of a comment).
    $calls = [
        'watch' => fn () => app(WatcherService::class)->watch($this->two, $this->viewer, $this->ann),
        'unwatch' => fn () => app(WatcherService::class)->unwatch($this->one, $this->ann, $this->ann),
        'reaction remove' => fn () => app(ReactionService::class)->remove($this->comment, Reaction::Eyes, $this->ann),
        'issue delete' => fn () => app(IssueService::class)->delete($this->two, $this->ann),
    ];
    foreach ($calls as $name => $call) {
        ($this->unsuspend)();
        ($this->suspendNext)();
        expect($call)->toThrow(WorkspaceNotWritable::class, LC_SUSPENDED);
    }
    expect(($this->state)())->toEqual($before);
});

test('a comment restore and an issue restore are refused once the workspace is suspended under the lock', function () {
    app(CommentService::class)->delete($this->comment, $this->ann);
    app(IssueService::class)->delete($this->two, $this->ann);
    $before = ($this->state)();

    ($this->suspendNext)();
    expect(fn () => app(CommentService::class)->restore(Comment::withTrashed()->findOrFail($this->comment->id)))->toThrow(WorkspaceNotWritable::class);
    ($this->unsuspend)();
    ($this->suspendNext)();
    $this->actingAs($this->ann)->from(w('/projects/WEB/settings'))->post(w('/issues/WEB-2/restore'))->assertSessionHas('warning', LC_SUSPENDED);
    expect(($this->state)())->toEqual($before);
});

test('an archived project refuses reorders and deletes on REST and MCP, up front and when archived after the check', function () {
    $before = ($this->state)();
    $reorders = [['/api/v1/issues/WEB-2/move', ['position' => 0]], ['/api/v1/issues/WEB-2/rank', ['position' => 0]]];

    foreach ($reorders as [$uri, $body]) {
        ($this->archiveNext)();
        asToken($this->token)->postJson($uri, $body)->assertForbidden()->assertJsonPath('message', LC_ARCHIVED);
        DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => null]);
    }
    ($this->archiveNext)();
    asToken($this->token)->deleteJson('/api/v1/issues/WEB-2', ['confirm' => true])->assertForbidden()->assertJsonPath('message', LC_ARCHIVED);
    DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => null]);

    foreach (['move_issue' => ['issue' => 'WEB-2', 'position' => 0], 'rank_backlog' => ['issue' => 'WEB-2', 'position' => 0], 'delete_issue' => ['issue' => 'WEB-2', 'confirm' => true]] as $tool => $args) {
        ($this->archiveNext)();
        expect(str_contains(lcMcp($this->token, $tool, $args)->assertOk()->getContent(), LC_ARCHIVED))->toBeTrue($tool);
        DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => null]);
    }

    // Up front: the request-time checks already refuse.
    app(ProjectService::class)->archive($this->web, $this->ann);
    foreach ($reorders as [$uri, $body]) {
        asToken($this->token)->postJson($uri, $body)->assertForbidden();
    }
    asToken($this->token)->deleteJson('/api/v1/issues/WEB-2', ['confirm' => true])->assertForbidden();
    foreach (['move_issue' => ['issue' => 'WEB-2', 'position' => 0], 'delete_issue' => ['issue' => 'WEB-2', 'confirm' => true]] as $tool => $args) {
        expect(str_contains(lcMcp($this->token, $tool, $args)->assertOk()->getContent(), 'archived'))->toBeTrue($tool);
    }
    $pick = fn ($i) => ['id' => $i['id'], 'rank' => $i['rank'], 'deleted_at' => $i['deleted_at']];
    expect(collect(($this->state)()['issues'])->map($pick)->all())->toEqual(collect($before['issues'])->map($pick)->all());
});

test('an archived project refuses a web restore, up front and when archived after the check', function () {
    app(IssueService::class)->delete($this->two, $this->ann);
    $this->actingAs($this->ann);

    ($this->archiveNext)();
    $this->post(w('/issues/WEB-2/restore'))->assertForbidden();
    DB::table('projects')->where('id', $this->web->id)->update(['archived_at' => null]);
    app(ProjectService::class)->archive($this->web, $this->ann);
    $this->post(w('/issues/WEB-2/restore'))->assertForbidden();
    expect(Issue::onlyTrashed()->whereKey($this->two->id)->exists())->toBeTrue();
});

test('sprints off: no channel puts an issue into a sprint (bulk REST and MCP, create, rank, web bulk, bulk create)', function () {
    app(SprintService::class)->create($this->web, ['name' => 'Alpha']);
    $this->web->forceFill(['sprints_enabled' => false])->save();
    $before = ($this->state)();

    asToken($this->token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'version' => 1, 'title' => 'Fine'], ['key' => 'WEB-2', 'version' => 1, 'sprint' => 'Alpha']]])
        ->assertStatus(422)->assertJsonPath('errors', ['updates.1.sprint' => ['[updates.1] '.LC_SPRINTS_OFF]]);
    asToken($this->token)->postJson('/api/v1/issues/WEB-2/rank', ['sprint' => 'Alpha'])->assertStatus(422)->assertJsonPath('errors.sprint.0', LC_SPRINTS_OFF);
    asToken($this->token)->postJson('/api/v1/projects/WEB/issues/bulk', ['issues' => [['title' => 'A', 'sprint' => 'Alpha']]])->assertStatus(422);
    foreach ([
        'bulk_update_issues' => ['updates' => [['key' => 'WEB-2', 'version' => 1, 'sprint' => 'Alpha']]],
        'create_issue' => ['project' => 'WEB', 'title' => 'New', 'sprint' => 'Alpha'],
        'bulk_create_issues' => ['project' => 'WEB', 'issues' => [['title' => 'A', 'sprint' => 'Alpha']]],
        'update_issue' => ['issue' => 'WEB-2', 'version' => 1, 'sprint' => ' alpha '],
    ] as $tool => $args) {
        $response = lcMcp($this->token, $tool, $args)->assertOk();
        expect($response->json('result.isError'))->toBeTrue($tool);
    }
    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/apply'), ['items' => [['key' => 'WEB-2', 'version' => 1]], 'changes' => ['sprint' => 'Alpha']]);

    expect(($this->state)())->toEqual($before)->and(Issue::whereNotNull('sprint_id')->count())->toBe(0);
});

test('sprints off: the refusal names only the issue\'s own project, never another project or sprint', function () {
    $this->ops->forceFill(['sprints_enabled' => true])->save();
    app(SprintService::class)->create($this->ops, ['name' => 'Secret OPS sprint']);
    $this->web->forceFill(['sprints_enabled' => false])->save();

    $body = asToken($this->token)->patchJson('/api/v1/issues/WEB-2', ['version' => 1, 'sprint' => 'Secret OPS sprint'])->assertStatus(422)->getContent();
    expect($body)->toContain('WEB has sprints turned off')->not->toContain('OPS');
    expect(Issue::whereKey($this->two->id)->value('sprint_id'))->toBeNull();
});

test('comment.edited old text goes only to the comment\'s own project webhooks, people by name, and nowhere else', function () {
    $mine = makeWebhook($this->web, $this->ann)['webhook'];
    $other = makeWebhook($this->ops, $this->ann)['webhook'];
    $comment = app(CommentService::class)->add($this->one, $this->ann, 'token sk-SECRET-123, ask ann@example.com');
    app(CommentService::class)->update($comment, 'redacted', 1, $this->ann);

    $edited = WebhookDelivery::where('event', 'comment.edited')->get();
    expect($edited->pluck('webhook_id')->all())->toBe([$mine->id])
        ->and($edited->sole()->payload['changes']['body'])->toEqual(['from' => 'token sk-SECRET-123, ask Ann Admin', 'to' => 'redacted'])
        ->and(WebhookDelivery::where('webhook_id', $other->id)->count())->toBe(0);

    // The old text is in no activity row, notification or other delivery.
    $everywhere = json_encode([
        DB::table('activities')->get()->all(),
        DB::table('notifications')->get()->all(),
        WebhookDelivery::whereNotIn('event', ['comment.added', 'comment.edited'])->get()->pluck('payload')->all(),
        DB::table('audit_logs')->get()->all(),
    ]);
    expect($everywhere)->not->toContain('sk-SECRET-123');
});
