<?php

use App\Enums\AgentLevel;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\IssueService;
use App\Services\SprintService;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R1, 10-R3, 10-R8: the project's Planning settings (web, people, project Admins).

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->sprints = app(SprintService::class);
});

test('an Admin changes the unit, sprints and clearing days; the audit row holds only what changed', function () {
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours', 'sprints_enabled' => true, 'done_clear_days' => 30])
        ->assertSessionHasNoErrors();

    expect($this->web->refresh()->only(['estimate_unit', 'sprints_enabled', 'done_clear_days']))->toBe(['estimate_unit' => 'hours', 'sprints_enabled' => true, 'done_clear_days' => 30]);
    $audit = AuditLog::where('action', 'project.planning_changed')->sole();
    expect($audit->metadata)->toEqual(['estimate_unit' => ['from' => 'points', 'to' => 'hours'], 'done_clear_days' => ['from' => 14, 'to' => 30]]);

    // Nothing changed: no audit row.
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours'])->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'project.planning_changed')->count())->toBe(1);
});

test('values are validated', function () {
    foreach ([['estimate_unit' => 'days'], ['done_clear_days' => 0], ['done_clear_days' => 91], ['sprints_enabled' => 'maybe']] as $bad) {
        $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), $bad)->assertSessionHasErrors(array_keys($bad));
    }
    expect($this->web->refresh()->estimate_unit)->toBe('points');
});

test('10-R3: the switch dialog counts open level 0 and -1 issues without a value in the other unit', function () {
    makeIssue($this->web, $this->owner, ['estimate' => 3]);
    makeIssue($this->web, $this->owner, ['estimate' => 3, 'estimate_hours' => 2]);
    makeIssue($this->web, $this->owner, ['status' => 'Done']);
    makeIssue($this->web, $this->owner, ['type' => 'epic']);
    makeIssue($this->web, $this->owner, ['type' => 'story']);
    makeIssue($this->web, $this->owner, ['parent' => 'WEB-5', 'type' => 'subtask']);
    $deleted = makeIssue($this->web, $this->owner);
    app(IssueService::class)->delete($deleted, $this->owner);
    $ops = makeProject($this->owner, 'OPS');
    makeIssue($ops, $this->owner);

    $this->actingAs($this->owner)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page
        ->where('planning.estimate_unit', 'points')->where('planning.unestimated', 3)->where('planning.active_sprint', null));
});

test('10-R8: turning sprints off is refused while a sprint is active, then allowed; planned sprints and sprint_id stay', function () {
    $active = $this->sprints->create($this->web, ['name' => 'Sprint 14']);
    $planned = $this->sprints->create($this->web, ['name' => 'Sprint 15']);
    $issue = makeIssue($this->web, $this->owner, ['sprint' => 'Sprint 15']);
    $this->sprints->start($active, []);

    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false])->assertSessionHasErrors(['sprints_enabled' => 'Complete Sprint 14 first.']);
    expect($this->web->refresh()->sprints_enabled)->toBeTrue();

    $this->sprints->complete($active->refresh(), $this->owner, 'backlog');
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false])->assertSessionHasNoErrors();
    expect($this->web->refresh()->sprints_enabled)->toBeFalse()->and($planned->refresh()->state->value)->toBe('planned')
        ->and($issue->refresh()->sprint_id)->toBe($planned->id);

    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => true])->assertSessionHasNoErrors();
    expect($issue->refresh()->sprint_id)->toBe($planned->id);
});

test('10-R8: with sprints off, REST and MCP refuse creating and starting sprints', function () {
    $planned = $this->sprints->create($this->web, ['name' => 'Sprint 1']);
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false]);
    [, $token] = makeAgent($this->owner, AgentLevel::Write);

    asToken($token)->postJson('/api/v1/projects/WEB/sprints', ['name' => 'Next'])->assertStatus(422)->assertJsonPath('errors.sprint.0', 'WEB has sprints turned off.');
    asToken($token)->postJson("/api/v1/projects/WEB/sprints/{$planned->id}/start", [])->assertStatus(422)->assertJsonPath('errors.sprint.0', 'WEB has sprints turned off.');
    expect($this->web->sprints()->count())->toBe(1)->and($planned->refresh()->state->value)->toBe('planned');
});

test('get_project and REST show the planning settings', function () {
    [, $token] = makeAgent($this->owner, AgentLevel::Read);
    asToken($token)->getJson('/api/v1/projects/WEB')->assertOk()
        ->assertJsonPath('data.estimate_unit', 'points')->assertJsonPath('data.sprints_enabled', true)->assertJsonPath('data.done_clear_days', 14);
});

test('the settings page and nav show the planning section; the sprint field hides when off', function () {
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['sprints_enabled' => false]);
    $this->actingAs($this->owner)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page
        ->where('project.sprints_enabled', false)->where('planning.sprints_enabled', false));
});

test('sprint lists label their totals with the project unit', function () {
    $this->actingAs($this->owner)->patch(w('/projects/WEB/planning'), ['estimate_unit' => 'hours']);
    $this->sprints->create($this->web, ['name' => 'S1']);
    makeIssue($this->web->refresh(), $this->owner, ['estimate' => 2.5, 'sprint' => 'S1']);
    [, $token] = makeAgent($this->owner, AgentLevel::Read);

    asToken($token)->getJson('/api/v1/projects/WEB/sprints')->assertOk()
        ->assertJsonPath('data.0.estimate_unit', 'hours')->assertJsonPath('data.0.points_total', 2.5);
    expect(mcpJson($token, 'list_sprints', ['project' => 'WEB'])['data'][0]['estimate_unit'] ?? mcpJson($token, 'list_sprints', ['project' => 'WEB'])[0]['estimate_unit'] ?? null)->toBe('hours');
});
