<?php

use App\Enums\ProjectRole;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\CommentService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\WebhookPayload;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-R6, 7-D1, Review Focus 2): the payload names people by name only, and only this project's issues.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Operations');
    $this->sam = addMember($this->project, User::factory()->create(['name' => 'Sam Lee', 'email' => 'sam@example.com']), ProjectRole::Member);
    makeWebhook($this->project, $this->ann);
    $this->issue = makeIssue($this->project, $this->ann, ['title' => 'Login', 'type' => 'bug', 'assignee' => 'sam@example.com', 'description' => 'Ask @sam@example.com']);
    $this->hidden = makeIssue($this->ops, $this->ann, ['title' => 'Secret ops thing']);
});

function lastPayload(?string $event = null): array
{
    return WebhookDelivery::when($event, fn ($q) => $q->where('event', $event))->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->payload;
}

function payloadJson(): string
{
    return WebhookDelivery::pluck('payload')->map(fn ($p) => json_encode($p))->implode("\n");
}

test('the issue payload has the 7-R6 shape with names, not emails', function () {
    $p = lastPayload('issue.created');

    expect(array_keys($p))->toEqualCanonicalizing(['id', 'event', 'occurred_at', 'workspace', 'project', 'issue', 'comment', 'sprint', 'version', 'changes', 'actor'])
        ->and($p['workspace'])->toBe(['slug' => $this->project->workspace->slug])
        ->and($p['project'])->toBe(['key' => 'WEB', 'name' => 'Website'])
        ->and(array_keys($p['issue']))->toEqualCanonicalizing(['key', 'title', 'type', 'status', 'category', 'resolution', 'priority', 'assignee', 'reporter', 'labels', 'fix_versions', 'affects_versions', 'estimate', 'estimate_unit', 'story_points', 'estimate_hours', 'due_date', 'start_date', 'sprint', 'parent', 'epic', 'description', 'custom_fields', 'url', 'created_at', 'updated_at', 'deleted'])
        ->and($p['issue'])->toMatchArray(['key' => 'WEB-1', 'title' => 'Login', 'type' => 'Bug', 'status' => 'To Do', 'category' => 'to_do', 'assignee' => ['name' => 'Sam Lee'], 'reporter' => ['name' => 'Ann Admin'], 'labels' => [], 'deleted' => false])
        ->and($p['issue']['description'])->toBe('Ask @Sam Lee')
        ->and($p['issue']['url'])->toEndWith('/'.$this->project->workspace->slug.'/issues/WEB-1')
        ->and($p['actor'])->toEqual(['name' => 'Ann Admin', 'via' => 'web', 'agent' => false, 'agent_name' => null])
        ->and(strlen($p['id']))->toBe(26);
});

test('an assignee change shows names in changes and no @ address anywhere', function () {
    app(IssueService::class)->update($this->issue, $this->ann, ['assignee' => 'ann@example.com']);

    $p = lastPayload('issue.updated');
    expect($p['changes']['assignee'])->toEqual(['from' => 'Sam Lee', 'to' => 'Ann Admin'])
        ->and(payloadJson())->not->toContain('@example.com');
});

test('a link to another project\'s issue never names it, and Close as Duplicate of it hides the key', function () {
    app(LinkService::class)->link($this->issue, 'relates to', $this->hidden, $this->ann);
    expect(lastPayload('link.added')['changes']['link'])->toEqual(['from' => null, 'to' => "relates to another project's issue"]);

    app(IssueService::class)->update($this->issue->fresh(), $this->ann, ['status' => 'Done', 'resolution' => 'duplicate', 'duplicate_of' => 'OPS-1']);
    $p = lastPayload('issue.resolved');
    expect($p['changes']['duplicate_of'])->toEqual(['from' => null, 'to' => "another project's issue"])
        ->and(payloadJson())->not->toContain('OPS-1')->not->toContain('Secret ops');
});

test('a link within the project keeps the key', function () {
    $two = makeIssue($this->project, $this->ann);
    app(LinkService::class)->link($this->issue, 'blocks', $two, $this->ann);

    expect(lastPayload('link.added')['changes']['link']['to'])->toBeIn(['blocks WEB-2', 'is blocked by WEB-1']);
});

test('comments carry the author by name; a deleted comment carries no body', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->sam, 'Fixed it, ping @ann@example.com');
    $added = lastPayload('comment.added');
    expect($added['comment'])->toEqual(['id' => $comment->id, 'body' => 'Fixed it, ping @Ann Admin', 'author' => ['name' => 'Sam Lee'], 'agent' => false]);

    app(CommentService::class)->delete(Comment::find($comment->id), $this->ann);
    $deleted = lastPayload('comment.deleted');
    expect($deleted['comment'])->toEqual(['id' => $comment->id, 'author' => ['name' => 'Sam Lee'], 'agent' => false])
        ->and($deleted['actor']['name'])->toBe('Ann Admin')
        ->and(json_encode($deleted))->not->toContain('Fixed it');
});

test('an agent\'s change is flagged with the agent label and the owner\'s name', function () {
    apiAs($this->ann);
    app(IssueService::class)->update($this->issue, $this->ann, ['title' => 'Agent title']);

    expect(lastPayload('issue.updated')['actor'])->toEqual(['name' => 'Ann Admin', 'via' => 'api', 'agent' => true, 'agent_name' => "Ann's agent"]);
});

test('an email of a user in another workspace or of nobody is replaced by [email]; a member\'s email becomes their name', function () {
    $outsider = User::factory()->create(['name' => 'Olive Outsider', 'email' => 'olive@othercorp.com']);
    makeWorkspace($outsider, 'othercorp');
    useWorkspace($this->project->workspace, $this->ann);

    app(IssueService::class)->update($this->issue, $this->ann, ['description' => 'Ask olive@othercorp.com, nobody@nowhere.example and @sam@example.com']);

    $p = lastPayload('issue.updated');
    expect($p['issue']['description'])->toBe('Ask [email], [email] and @Sam Lee')
        ->and(payloadJson())->not->toContain('othercorp.com')->not->toContain('Olive')->not->toContain('nowhere.example')
        ->and(payloadJson())->not->toMatch('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]/');
});

test('email matching is linear: 65,000 letters then an @ with no domain builds fast and comes through unchanged (claude-security F1)', function () {
    $long = str_repeat('a', 65000).'@';
    Issue::whereKey($this->issue->id)->update(['title' => 'Ping sam@example.com', 'description' => $long]);

    $started = hrtime(true);
    $p = WebhookPayload::build($this->project, 'issue.updated', ['issue' => $this->issue], $this->ann);
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($seconds)->toBeLessThan(0.5)
        ->and($p['issue']['description'])->toBe($long)
        ->and($p['issue']['title'])->toBe('Ping Sam Lee');
});

test('a soft-deleted issue is sent with deleted: true', function () {
    app(IssueService::class)->delete($this->issue, $this->ann);

    expect(lastPayload('issue.deleted')['issue'])->toMatchArray(['key' => 'WEB-1', 'deleted' => true]);
});

test('build is the only shape: approval and comment ids are not changes', function () {
    $p = WebhookPayload::build($this->project, 'issue.updated', ['issue' => Issue::find($this->issue->id), 'changes' => ['title' => ['from' => 'a', 'to' => 'b'], 'approval_request' => ['id' => 1, 'to' => 'Done'], 'comment_id' => 5]], $this->ann);

    expect((array) $p['changes'])->toBe(['title' => ['from' => 'a', 'to' => 'b']])->and(json_encode(WebhookPayload::build($this->project, 'ping', [], $this->ann)))->toContain('"changes":{}');
});
