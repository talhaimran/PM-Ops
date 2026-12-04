<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\InboxItem;
use App\Models\Mention;
use App\Models\User;
use App\Services\CommentService;
use App\Services\GroupService;
use App\Services\IssueService;
use App\Services\RenderedText;
use App\Services\WatcherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

// Spec 7.15, 5-R12: @handle mentions a group; each of its people who can see the issue is told once.

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->sam = addMember($this->web, User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']), ProjectRole::Member);
    $this->alex = addMember($this->web, User::factory()->create(['name' => 'Alex', 'email' => 'alex@example.com']), ProjectRole::Member);
    // In the workspace, not on WEB: they can't see it.
    $this->pat = gmPerson('pat');
    $this->kim = gmPerson('kim');
    $this->qa = app(GroupService::class)->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    app(GroupService::class)->addMembers($this->qa, $this->owner, ['sam@example.com', 'alex@example.com', 'pat@example.com', 'kim@example.com', 'olive@example.com']);
    $this->issue = makeIssue($this->web, $this->owner, ['title' => 'First']);
    InboxItem::query()->delete();
});

function gmPerson(string $name, WorkspaceRole $role = WorkspaceRole::Member): User
{
    $user = User::factory()->create(['name' => ucfirst($name), 'email' => "{$name}@example.com"]);
    test()->ws->addMember($user, $role);
    $user->forceFill(['current_workspace_id' => test()->ws->id])->save();

    return $user;
}

function gmNotices(User $user): int
{
    return InboxItem::where('user_id', $user->id)->where('event', 'mention')->count();
}

test('@qa notifies each member who can see the issue once, never batched, auto-watches them, and the rows name the group', function () {
    app(CommentService::class)->add($this->issue, $this->owner, 'Ready for @qa to test');

    expect(Mention::where('group_id', $this->qa->id)->pluck('mentioned_user_id')->sort()->values()->all())->toEqual([$this->sam->id, $this->alex->id])
        ->and(gmNotices($this->sam))->toBe(1)->and(gmNotices($this->alex))->toBe(1)
        // The writer is in QA too, and is never told about their own mention.
        ->and(InboxItem::whereIn('user_id', [$this->pat->id, $this->kim->id, $this->owner->id])->count())->toBe(0)
        ->and(app(WatcherService::class)->isWatching($this->issue, $this->sam))->toBeTrue();

    app(CommentService::class)->add($this->issue, $this->owner, 'Again @qa');
    expect(gmNotices($this->sam))->toBe(2);

    // Descriptions too.
    app(IssueService::class)->create($this->web, $this->owner, ['title' => 'New', 'description' => 'For @qa']);
    expect(gmNotices($this->alex))->toBe(3);
});

test('a workspace Admin in the group sees every project, so is told too', function () {
    $adam = gmPerson('adam', WorkspaceRole::Admin);
    app(GroupService::class)->addMembers($this->qa, $this->owner, ['adam@example.com']);

    app(CommentService::class)->add($this->issue, $this->owner, '@qa');

    expect(gmNotices($adam))->toBe(1);
});

test('someone mentioned by email and by group gets one notice', function () {
    app(CommentService::class)->add($this->issue, $this->owner, '@sam@example.com and @qa');

    expect(Mention::where('mentioned_user_id', $this->sam->id)->count())->toBe(1)->and(gmNotices($this->sam))->toBe(1)->and(gmNotices($this->alex))->toBe(1);
});

test('members who cannot see the project make one warning that counts them and names no one, on REST and MCP', function () {
    apiAsPerson($this->owner);
    $res = $this->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'cc @qa'])->assertCreated();

    expect($res->json('data.warnings'))->toBe([['code' => 'mention_group_hidden', 'message' => "2 people in QA can't see WEB, so they weren't notified."]])
        ->and($res->getContent())->not->toContain('pat')->not->toContain('kim')
        ->and(Mention::whereIn('mentioned_user_id', [$this->pat->id, $this->kim->id])->count())->toBe(0);

    [, $token] = makeAgent($this->owner, AgentLevel::Write);
    $json = mcpJson($token, 'add_comment', ['issue' => 'WEB-1', 'body' => 'cc @qa']);
    expect($json['warnings'])->toBe([['code' => 'mention_group_hidden', 'message' => "2 people in QA can't see WEB, so they weren't notified."]]);
});

test('web: the cannot-see count shows as a warning', function () {
    $this->actingAs($this->sam)->post(w('/issues/WEB-1/comments'), ['body' => 'cc @qa'])
        ->assertSessionHas('warning', "2 people in QA can't see WEB, so they weren't notified.");
});

test('someone who left the workspace but is still in group_user is not told or counted', function () {
    $gone = User::factory()->create(['email' => 'gone@example.com']);
    DB::table('group_user')->insert(['group_id' => $this->qa->id, 'user_id' => $gone->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('project_user')->insert(['project_id' => $this->web->id, 'user_id' => $gone->id, 'role' => 'member', 'direct_role' => 'member', 'created_at' => now(), 'updated_at' => now()]);

    $comment = app(CommentService::class)->add($this->issue, $this->owner, '@qa');

    expect(InboxItem::where('user_id', $gone->id)->count())->toBe(0)->and(Mention::where('mentioned_user_id', $gone->id)->count())->toBe(0)
        ->and($comment->warnings[0]['message'])->toBe("2 people in QA can't see WEB, so they weren't notified.");
});

test('an agent\'s group mention spends its hourly budget per person and stops at the limit', function () {
    config(['pm.agent_mention_limit' => 3]);
    foreach (['dan', 'eve'] as $name) {
        addMember($this->web, User::factory()->create(['email' => "{$name}@example.com"]), ProjectRole::Member);
    }
    app(GroupService::class)->addMembers($this->qa, $this->owner, ['dan@example.com', 'eve@example.com']);
    [$agent, $token] = makeAgent($this->owner, AgentLevel::Write);
    RateLimiter::clear("pm:agent-mentions:{$agent->id}");

    $r = asToken($token)->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'ping @qa'])->assertCreated();
    expect(Mention::count())->toBe(3)->and(InboxItem::where('event', 'mention')->count())->toBe(3)
        ->and(collect($r->json('data.warnings'))->pluck('code')->all())->toContain('mention_rate_limited');

    $r = asToken($token)->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'and @sam@example.com'])->assertCreated();
    expect($r->json('data.warnings.0.code'))->toBe('mention_rate_limited')->and(Mention::count())->toBe(3);
});

test('@handle inside code or links is not a mention, nor is an email or a word with @ inside', function () {
    expect(app(RenderedText::class)->groupMentions("Hi @qa, @QA and @design-team.\n\n`@ops` [@web](https://x.test) mail@qa.example @sam@example.com @qa.example"))
        ->toBe(['qa', 'design-team']);

    app(CommentService::class)->add($this->issue, $this->owner, "`@qa`\n\n```\n@qa\n```\n\n[@qa](https://x.test)");
    expect(Mention::count())->toBe(0)->and(InboxItem::count())->toBe(0);
});

test('a known handle renders as the group, an unknown one stays text', function () {
    $html = app(RenderedText::class)->html('Ping @qa and @nosuch', $this->owner, $this->issue);

    expect($html)->toContain('<span class="mention">@QA</span>')->toContain('@nosuch')->not->toContain('<span class="mention">@nosuch');
});

test('editing a group mention out takes its rows back', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->owner, 'Hi @qa and @sam@example.com');
    app(CommentService::class)->update($comment, 'Hi @sam@example.com', $comment->version);

    expect(Mention::pluck('mentioned_user_id')->all())->toBe([$this->sam->id]);
});

// Fix round 2: one row per person, kept while any mention still names them.

test('named by group then by email, dropping the group keeps the row and tells no one again', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->owner, 'Hi @qa');
    $comment = app(CommentService::class)->update($comment, 'Hi @qa and @sam@example.com', $comment->version);
    app(CommentService::class)->update($comment, 'Hi @sam@example.com', $comment->version);

    expect(Mention::pluck('mentioned_user_id')->all())->toBe([$this->sam->id])->and(gmNotices($this->sam))->toBe(1);
});

test('named by email then by group, dropping the email keeps the row and tells no one again', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->owner, 'Hi @sam@example.com');
    $comment = app(CommentService::class)->update($comment, 'Hi @sam@example.com and @qa', $comment->version);
    app(CommentService::class)->update($comment, 'Hi @qa', $comment->version);

    expect(Mention::pluck('mentioned_user_id')->sort()->values()->all())->toEqual([$this->sam->id, $this->alex->id])
        ->and(gmNotices($this->sam))->toBe(1)->and(gmNotices($this->alex))->toBe(1);
});
