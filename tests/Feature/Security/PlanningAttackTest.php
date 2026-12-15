<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\ProjectService;
use App\Services\SprintService;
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
