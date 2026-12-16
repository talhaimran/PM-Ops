<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\ApprovalRequest;
use App\Models\EstimateHistory;
use App\Models\Issue;
use App\Models\IssueStatusHistory;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\BulkEditService;
use App\Services\ProjectService;
use App\Services\SprintService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R1: project planning settings are web only, people only, project Admins only; never through REST or MCP.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->member = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    $this->viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    $this->unchanged = fn () => expect($this->web->refresh()->only(['estimate_unit', 'sprints_enabled', 'done_clear_days']))
        ->toBe(['estimate_unit' => 'points', 'sprints_enabled' => true, 'done_clear_days' => 14]);
});

test('Viewers and Members are refused on the web', function () {
    foreach ([$this->viewer, $this->member] as $who) {
        $this->actingAs($who)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours'])->assertForbidden();
    }
    ($this->unchanged)();
});

test('an archived project refuses planning changes', function () {
    app(ProjectService::class)->archive($this->web, $this->owner);
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours'])->assertForbidden();
    ($this->unchanged)();
});

test('REST PATCH and MCP update_project ignore planning keys, for agents, read-only tokens and people', function () {
    $sent = ['name' => 'Website', 'estimate_unit' => 'hours', 'sprints_enabled' => false, 'done_clear_days' => 1];
    [, $delete] = makeAgent($this->owner, AgentLevel::Delete);
    [, $read] = makeAgent($this->owner, AgentLevel::Read);

    asToken($delete)->patchJson('/api/v1/projects/WEB', $sent)->assertForbidden();
    asToken($read)->patchJson('/api/v1/projects/WEB', $sent)->assertForbidden();
    apiAsPerson($this->owner);
    $this->patchJson('/api/v1/projects/WEB', $sent)->assertOk()->assertJsonPath('data.estimate_unit', 'points');
    ($this->unchanged)();

    // A bearer token never reaches the web route.
    asToken($delete)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours']);
    ($this->unchanged)();
});

test('the web route ignores keys it does not own (no mass assignment)', function () {
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours', 'key' => 'HAX', 'workspace_id' => 999, 'archived_at' => now()])->assertSessionHasNoErrors();
    expect($this->web->refresh()->only(['key', 'workspace_id', 'archived_at', 'estimate_unit']))
        ->toBe(['key' => 'WEB', 'workspace_id' => $this->ws->id, 'archived_at' => null, 'estimate_unit' => 'hours']);
});

test('the switch count and active sprint name never come from a project the viewer cannot see', function () {
    $stranger = User::factory()->create();
    $secret = makeProject($stranger, 'SEC');
    app(SprintService::class)->start(app(SprintService::class)->create($secret, ['name' => 'Hidden sprint']), []);
    makeIssue($secret, $stranger);

    $this->actingAs($this->owner)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page
        ->where('planning.unestimated', 0)->where('planning.active_sprint', null));
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false])->assertSessionHasNoErrors();
});

test('Viewers see the planning section read-only (no count leaks beyond the project)', function () {
    makeIssue($this->web, $this->owner);
    $this->actingAs($this->viewer)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page
        ->where('planning.unestimated', 1)->where('can.manage', false));
});

// Review (task 1 gate): more ways in.

/** An MCP call that must be refused; returns the error text. */
function planningMcpRefused(string $token, string $tool, array $arguments): string
{
    $response = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]])
        ->assertOk()->assertJsonPath('result.isError', true);

    return (string) $response->json('result.content.0.text');
}

test('a workspace Owner who has not joined WEB and a suspended workspace cannot change planning', function () {
    $boss = User::factory()->create();
    $this->ws->addMember($boss, WorkspaceRole::Owner);
    $boss->forceFill(['current_workspace_id' => $this->ws->id])->save();
    $this->actingAs($boss)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours'])->assertForbidden();
    ($this->unchanged)();

    $this->ws->forceFill(['suspended_at' => now()])->save();
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours', 'sprints_enabled' => false]);
    ($this->unchanged)();
});

test('with sprints off, MCP create_sprint and start_sprint and the web sprint routes are refused', function () {
    $sprints = app(SprintService::class);
    $planned = $sprints->create($this->web, ['name' => 'Sprint 1']);
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false])->assertSessionHasNoErrors();
    [, $token] = makeAgent($this->owner, AgentLevel::Delete);

    expect(planningMcpRefused($token, 'create_sprint', ['project' => 'WEB', 'name' => 'Next']))->toContain('WEB has sprints turned off.')
        ->and(planningMcpRefused($token, 'start_sprint', ['project' => 'WEB', 'sprint' => 'Sprint 1']))->toContain('WEB has sprints turned off.');
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->owner)->post(w('/projects/WEB/sprints'), ['name' => 'Web one'])->assertSessionHasErrors('sprint');
    $this->actingAs($this->owner)->post(w("/projects/WEB/sprints/{$planned->id}/start"), [])->assertSessionHasErrors('sprint');
    expect($this->web->sprints()->count())->toBe(1)->and($planned->refresh()->state->value)->toBe('planned');
});

test('halves in a points project are refused on REST update, REST bulk, MCP update and MCP create; nothing is written', function () {
    $issue = makeIssue($this->web, $this->owner, ['estimate' => 3]);
    [, $token] = makeAgent($this->owner, AgentLevel::Write);

    asToken($token)->patchJson('/api/v1/issues/WEB-1', ['estimate' => 2.5, 'version' => $issue->version])->assertStatus(422)->assertJsonValidationErrors('estimate');
    asToken($token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'estimate' => 2.5, 'version' => $issue->version]]]);
    expect(planningMcpRefused($token, 'update_issue', ['issue' => 'WEB-1', 'estimate' => 2.5, 'version' => $issue->version]))->toContain('whole number')
        ->and(planningMcpRefused($token, 'create_issue', ['project' => 'WEB', 'title' => 'x', 'estimate' => -1]))->not->toBe('')
        ->and(planningMcpRefused($token, 'update_issue', ['issue' => 'WEB-1', 'estimate' => 'lots', 'version' => $issue->version]))->not->toBe('');

    expect($issue->refresh()->only(['story_points', 'estimate_hours']))->toBe(['story_points' => 3, 'estimate_hours' => null])
        ->and(Issue::count())->toBe(1)
        ->and(EstimateHistory::count())->toBe(1);
});

test('MCP: estimate with the hours key in an hours project is refused, and 0.75 hours through estimate_hours too', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->owner, ['estimate_unit' => 'hours']);
    $issue = makeIssue($this->web, $this->owner, ['estimate' => 2]);
    [, $token] = makeAgent($this->owner, AgentLevel::Write);

    expect(planningMcpRefused($token, 'update_issue', ['issue' => 'WEB-1', 'estimate' => 3, 'estimate_hours' => 3, 'version' => $issue->version]))->toContain('Send estimate only.')
        ->and(planningMcpRefused($token, 'update_issue', ['issue' => 'WEB-1', 'estimate_hours' => 0.75, 'version' => $issue->version]))->toContain('Hours take halves');
    expect($issue->refresh()->estimate_hours)->toBe(2.0);
});

test('web bulk with a half estimate in a points project writes nothing', function () {
    makeIssue($this->web, $this->owner, ['estimate' => 3]);
    $service = app(BulkEditService::class);
    $changes = ['estimate' => 2.5];
    try {
        $service->apply($this->owner, $service->preview($this->owner, ['keys' => ['WEB-1']], $changes)['items'], $changes, true);
    } catch (ValidationException) {
    }
    expect(Issue::sole()->only(['story_points', 'estimate_hours']))->toBe(['story_points' => 3, 'estimate_hours' => null]);
});

test('CSV import: a half Estimate in a points project is a row error, nothing imported', function () {
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', "Title,Estimate\nA,2.5\n")])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => ['title' => 0, 'estimate' => 1]]);
    expect(session('import_preview')['errors'] ?? null)->toBe([['row' => 2, 'message' => 'WEB estimates in story points: send a whole number, e.g. 3.']])
        ->and(Issue::count())->toBe(0);
});

test('a change set proposed in hours and applied after a switch to points writes no half story points', function () {
    Queue::fake();
    app(ProjectService::class)->updatePlanning($this->web, $this->owner, ['estimate_unit' => 'hours']);
    $issue = makeIssue($this->web, $this->owner, ['title' => 'Login fails']);
    [$agent] = makeAgent($this->owner, AgentLevel::Write);
    aiReady($this->ws);
    scriptAi([toolReply('propose_child_issue', ['title' => 'Test it', 'estimate' => 1.5]), new AiReply('Done.', [], 10, 5)]);
    $run = runAgentNow(app(AgentRunService::class)->start($this->owner, $agent, $issue, null, 'Split it.'));

    app(ProjectService::class)->updatePlanning($this->web->refresh(), $this->owner, ['estimate_unit' => 'points']);
    $this->actingAs($this->owner)->post(w("/runs/{$run->id}/apply"));
    expect(Issue::where('parent_id', $issue->id)->whereNotNull('story_points')->count())->toBe(0)
        ->and($run->changes()->where('kind', 'child_issue')->sole()->status)->not->toBe(AgentRunChangeStatus::Applied);
});

test('the issue page Undo of a points edit still restores points after the project switched to hours', function () {
    $issue = makeIssue($this->web, $this->owner, ['estimate' => 5]);
    $this->actingAs($this->owner)->patch(w('/issues/WEB-1'), ['estimate' => 8, 'version' => $issue->version])->assertSessionHasNoErrors();
    $undo = session('undo');
    app(ProjectService::class)->updatePlanning($this->web->refresh(), $this->owner, ['estimate_unit' => 'hours']);

    $this->actingAs($this->owner)->patch(w('/issues/WEB-1'), $undo['data'])->assertSessionHasNoErrors();
    expect($issue->refresh()->only(['story_points', 'estimate_hours']))->toBe(['story_points' => 5, 'estimate_hours' => null]);
});

test('an approved agent move into Done records the resolution on the status history row', function () {
    makeIssue($this->web, $this->owner);
    [, $token] = makeAgent($this->owner, AgentLevel::Write);
    mcpJson($token, 'move_issue', ['issue' => 'WEB-1', 'status' => 'Done', 'resolution' => 'wont_do']);
    $approval = ApprovalRequest::sole();
    app('auth')->forgetGuards();
    $this->flushHeaders();
    $this->actingAs($this->owner)->post(w("/approvals/{$approval->id}/approve"))->assertSessionHasNoErrors();

    expect(IssueStatusHistory::orderBy('id')->get()->map(fn ($r) => [$r->to_category, $r->resolution])->all())
        ->toBe([['to_do', null], ['done', 'wont_do']]);
});
