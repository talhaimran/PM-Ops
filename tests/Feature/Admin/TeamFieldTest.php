<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\User;
use App\Services\GroupService;
use App\Services\IssueService;
use App\Services\WatcherService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Spec 7.15, 5-D4, 5-R13: an issue's Team is a group on its project, set by name on web, REST and MCP.

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS');
    $this->sam = addMember($this->web, User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']), ProjectRole::Member);
    $groups = app(GroupService::class);
    $this->qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $this->platform = $groups->create($this->ws, $this->owner, ['name' => 'Platform', 'handle' => 'platform']);
    $this->design = $groups->create($this->ws, $this->owner, ['name' => 'Design', 'handle' => 'design']);
    $groups->addMembers($this->qa, $this->owner, ['sam@example.com']);
    $groups->attach($this->web, $this->qa, ProjectRole::Member, $this->owner);
    $groups->attach($this->web, $this->platform, ProjectRole::Viewer, $this->owner);
    makeIssue($this->web, $this->owner, ['title' => 'One']);
});

function tfIssue(string $key = 'WEB-1'): Issue
{
    return app(IssueService::class)->resolve(test()->owner, $key);
}

/** Send the flashed undo back, the way the toast does. */
function tfUndo($test): void
{
    $undo = session('undo');
    $test->{$undo['method']}($undo['url'], $undo['data'])->assertSessionHasNoErrors();
}

test('web: Team is set and cleared by name, logged like assignee, notifies nobody, and Undo restores it', function () {
    app(WatcherService::class)->watch(tfIssue(), $this->sam, $this->sam);
    InboxItem::query()->delete();
    $this->actingAs($this->owner);

    $this->from(w('/issues/WEB-1'))->patch(w('/issues/WEB-1'), ['group' => 'QA', 'version' => 1])->assertSessionHasNoErrors();
    expect(tfIssue()->group_id)->toBe($this->qa->id)
        ->and(Activity::where('issue_id', tfIssue()->id)->latest('id')->first()->changes)->toEqual(['group' => ['from' => null, 'to' => 'QA']])
        ->and(InboxItem::count())->toBe(0);

    tfUndo($this);
    expect(tfIssue()->group_id)->toBeNull();

    $this->patch(w('/issues/WEB-1'), ['group' => 'platform', 'version' => tfIssue()->version])->assertSessionHasNoErrors();
    expect(tfIssue()->group_id)->toBe($this->platform->id);
    $this->patch(w('/issues/WEB-1'), ['group' => null, 'version' => tfIssue()->version])->assertSessionHasNoErrors();
    expect(tfIssue()->group_id)->toBeNull();
    tfUndo($this);
    expect(tfIssue()->group_id)->toBe($this->platform->id)->and(InboxItem::count())->toBe(0);
});

test('web: the issue page offers the project\'s teams and the workspace\'s groups for @', function () {
    $this->actingAs($this->sam)->get(w('/issues/WEB-1'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('options.groups', [
            ['name' => 'Design', 'handle' => 'design', 'people' => 0, 'team' => false],
            ['name' => 'Platform', 'handle' => 'platform', 'people' => 0, 'team' => true],
            ['name' => 'QA', 'handle' => 'qa', 'people' => 1, 'team' => true],
        ])->etc());
});

test('REST: Team is set on create and update and cleared with null', function () {
    apiAs($this->owner, AgentLevel::Write);

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'Two', 'group' => 'qa'])->assertCreated()
        ->assertJsonPath('data.group', ['name' => 'QA', 'handle' => 'qa']);
    $this->patchJson('/api/v1/issues/WEB-2', ['group' => 'Platform', 'version' => 1])->assertOk()->assertJsonPath('data.group.name', 'Platform');
    $this->patchJson('/api/v1/issues/WEB-2', ['group' => null, 'version' => 2])->assertOk()->assertJsonPath('data.group', null);
});

test('a group not on the project is refused with the groups that are, on REST and MCP', function () {
    $message = 'Design is not a team on WEB. Use one of: Platform, QA.';
    apiAs($this->owner, AgentLevel::Write);
    $this->patchJson('/api/v1/issues/WEB-1', ['group' => 'Design', 'version' => 1])->assertUnprocessable()->assertJsonPath('errors.group.0', $message);

    [, $token] = makeAgent($this->owner, AgentLevel::Write);
    $text = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_issue', 'arguments' => ['project' => 'OPS', 'title' => 'x', 'group' => 'QA']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain('QA is not a team on OPS. OPS has no teams yet; a project Admin adds groups in its settings.');
    expect(tfIssue()->group_id)->toBeNull();
});

test('MCP: create_issue, update_issue and bulk_update_issues take group, and get_project lists the project\'s groups', function () {
    [, $token] = makeAgent($this->owner, AgentLevel::Write);

    expect(mcpJson($token, 'create_issue', ['project' => 'WEB', 'title' => 'Two', 'group' => 'QA'])['group'])->toBe(['name' => 'QA', 'handle' => 'qa'])
        ->and(mcpJson($token, 'update_issue', ['issue' => 'WEB-1', 'group' => 'Platform', 'version' => 1])['group']['name'])->toBe('Platform');
    mcpJson($token, 'bulk_update_issues', ['updates' => [['key' => 'WEB-1', 'group' => null, 'version' => 2], ['key' => 'WEB-2', 'group' => 'Platform', 'version' => 1]]]);
    expect(tfIssue()->group_id)->toBeNull()->and(tfIssue('WEB-2')->group_id)->toBe($this->platform->id);

    expect(mcpJson($token, 'get_project', ['project' => 'WEB'])['groups'])->toBe([
        ['name' => 'Platform', 'handle' => 'platform', 'role' => 'viewer'],
        ['name' => 'QA', 'handle' => 'qa', 'role' => 'member'],
    ]);
});

test('bulk edit sets Team, skips a project the group is not on, and its Undo puts it back', function () {
    makeIssue($this->web, $this->owner, ['title' => 'Two']);
    makeIssue($this->ops, $this->owner, ['title' => 'Ops']);
    $this->actingAs($this->owner)->from(w('/search'))->post(w('/bulk-edit/preview'), ['keys' => ['WEB-1', 'WEB-2', 'OPS-1'], 'changes' => ['group' => 'QA']])->assertSessionHasNoErrors();
    $preview = session('bulk')['preview'];
    expect($preview['skipped'])->toBe([['key' => 'OPS-1', 'reason' => 'QA is not a team on OPS. OPS has no teams yet; a project Admin adds groups in its settings.']]);

    $this->flushSession();
    $this->from(w('/search'))->post(w('/bulk-edit/apply'), ['items' => $preview['items'], 'changes' => ['group' => 'QA']])->assertSessionHasNoErrors();
    expect(session('bulk')['result']['applied'])->toEqualCanonicalizing(['WEB-1', 'WEB-2'])->and(session('undo.message'))->toBe('Changed team on 2 issues')
        ->and(Issue::where('group_id', $this->qa->id)->count())->toBe(2);

    tfUndo($this);
    expect(Issue::whereNotNull('group_id')->count())->toBe(0);
});

test('filter group matches issues whose team is the group or whose assignee is in it', function () {
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => 'QA']);
    makeIssue($this->web, $this->owner, ['title' => 'Sam\'s', 'assignee' => 'sam@example.com']);
    makeIssue($this->web, $this->owner, ['title' => 'Other', 'assignee' => 'olive@example.com']);
    apiAsPerson($this->owner);

    expect(collect($this->getJson('/api/v1/issues?group=QA')->assertOk()->json('data'))->pluck('key')->sort()->values()->all())->toBe(['WEB-1', 'WEB-2'])
        ->and($this->getJson('/api/v1/issues?group=Design')->assertOk()->json('data'))->toBe([]);
});

test('the CSV export has a Team column', function () {
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => 'QA']);
    $response = $this->actingAs($this->owner)->get(w('/issues/export.csv?project=WEB'));
    $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), array_filter(explode("\n", $csv)));

    expect($rows[0][6])->toBe('Team')->and($rows[1][6])->toBe('QA');
});

test('deleting the group clears the Team', function () {
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => 'QA']);
    app(GroupService::class)->delete($this->qa, $this->owner);

    expect(tfIssue()->group_id)->toBeNull();
});

// Fix round 1.

test('a group\'s people count on the issue page leaves out someone who left the workspace', function () {
    $gone = User::factory()->create();
    DB::table('group_user')->insert(['group_id' => $this->qa->id, 'user_id' => $gone->id, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($this->sam)->get(w('/issues/WEB-1'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('options.groups.2', ['name' => 'QA', 'handle' => 'qa', 'people' => 1, 'team' => true])->etc());
});

test('filter group takes a handle too, with or without @', function () {
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => 'QA']);
    makeIssue($this->web, $this->owner, ['title' => 'Sam\'s', 'assignee' => 'sam@example.com']);
    makeIssue($this->web, $this->owner, ['title' => 'Other']);
    apiAsPerson($this->owner);

    foreach (['qa', '@qa', 'QA'] as $value) {
        $res = $this->getJson('/api/v1/issues?group='.urlencode($value))->assertOk();
        expect(collect($res->json('data'))->pluck('key')->sort()->values()->all())->toBe(['WEB-1', 'WEB-2']);
    }
});

test('web: the create dialog sends a Team', function () {
    $this->actingAs($this->owner)->post(w('/projects/WEB/issues'), ['title' => 'Two', 'group' => 'qa'])->assertRedirect()->assertSessionHasNoErrors();

    expect(tfIssue('WEB-2')->group_id)->toBe($this->qa->id);
});

// Fix round 2.

test('re-sending the current team is accepted after its group left the project; another one off the project is not', function () {
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => 'QA']);
    app(GroupService::class)->detach($this->web, $this->qa, $this->owner);
    apiAs($this->owner, AgentLevel::Write);

    $this->patchJson('/api/v1/issues/WEB-1', ['title' => 'Renamed', 'group' => 'QA', 'version' => tfIssue()->version])->assertOk()->assertJsonPath('data.group.name', 'QA');
    $this->patchJson('/api/v1/issues/WEB-1', ['group' => 'Design', 'version' => tfIssue()->version])->assertUnprocessable()
        ->assertJsonPath('errors.group.0', 'Design is not a team on WEB. Use one of: Platform.');
});

test('a name two groups on the project share is refused with their handles; the handle picks one', function () {
    foreach (['qa-east', 'qa-west'] as $handle) {
        app(GroupService::class)->attach($this->web, app(GroupService::class)->create($this->ws, $this->owner, ['name' => 'Testers', 'handle' => $handle]), ProjectRole::Member, $this->owner);
    }
    apiAs($this->owner, AgentLevel::Write);

    $this->patchJson('/api/v1/issues/WEB-1', ['group' => 'testers', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.group.0', 'More than one team on WEB is named testers. Use its handle: @qa-east, @qa-west.');
    $this->patchJson('/api/v1/issues/WEB-1', ['group' => '@qa-west', 'version' => 1])->assertOk()->assertJsonPath('data.group.handle', 'qa-west');
});

// Fix round 3 (PR 67 review): a handle beats the current team's name, and @ in the filter means a handle only.

test('a handle on the project wins over the current team\'s name', function () {
    $old = app(GroupService::class)->create($this->ws, $this->owner, ['name' => 'qa', 'handle' => 'qa-old']);
    app(GroupService::class)->attach($this->web, $old, ProjectRole::Member, $this->owner);
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => '@qa-old']);
    apiAs($this->owner, AgentLevel::Write);

    $this->patchJson('/api/v1/issues/WEB-1', ['group' => 'qa', 'version' => tfIssue()->version])->assertOk()->assertJsonPath('data.group.handle', 'qa');
});

test('filter @handle matches that handle only; a plain value matches names and handles', function () {
    $old = app(GroupService::class)->create($this->ws, $this->owner, ['name' => 'qa', 'handle' => 'qa-old']);
    app(GroupService::class)->attach($this->web, $old, ProjectRole::Member, $this->owner);
    app(IssueService::class)->update(tfIssue(), $this->owner, ['group' => '@qa-old']);
    makeIssue($this->web, $this->owner, ['title' => 'Two', 'group' => '@qa']);
    apiAsPerson($this->owner);
    $keys = fn (string $value) => collect($this->getJson('/api/v1/issues?group='.urlencode($value))->assertOk()->json('data'))->pluck('key')->sort()->values()->all();

    expect($keys('@qa'))->toBe(['WEB-2'])->and($keys('qa'))->toBe(['WEB-1', 'WEB-2'])
        ->and($this->getJson('/api/v1/issues?group=%40qa')->json('meta.filter.group'))->toBe(['@qa']);
});
