<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunStatus;
use App\Enums\WorkspaceRole;
use App\Models\AgentRole;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\RunTools;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Step B (B-R5, B-R6, B-R11, B-R16): custom agent roles and the apply switch, Settings → Agents → Roles.

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->admin = User::factory()->create();
    $this->ws->addMember($this->admin, WorkspaceRole::Admin);
    $this->member = User::factory()->create();
    $this->ws->addMember($this->member, WorkspaceRole::Member);
    $this->payload = ['name' => 'Reviewer', 'instructions' => 'Review the issue.', 'allowed_tools' => ['read_issue', 'propose_fields'], 'apply_mode' => 'propose'];
});

test('Owners and Admins create, edit and delete custom roles, each audited', function () {
    foreach ([$this->owner, $this->admin] as $i => $user) {
        $this->actingAs($user)->post(w('/settings/agents/roles'), [...$this->payload, 'name' => "Reviewer {$i}"])->assertSessionHasNoErrors();
        $role = AgentRole::where('name', "Reviewer {$i}")->sole();
        expect($role->workspace_id)->toBe($this->ws->id)->and($role->allowed_tools)->toBe(['read_issue', 'propose_fields']);

        $this->patch(w("/settings/agents/roles/{$role->id}"), [...$this->payload, 'name' => "Checker {$i}", 'allowed_tools' => ['read_issue']])->assertSessionHasNoErrors();
        expect($role->fresh()->name)->toBe("Checker {$i}")->and($role->fresh()->allowed_tools)->toBe(['read_issue']);

        $this->delete(w("/settings/agents/roles/{$role->id}"))->assertSessionHasNoErrors();
        expect(AgentRole::find($role->id))->toBeNull();
    }
    expect(AuditLog::where('action', 'agent_role.created')->count())->toBe(2)
        ->and(AuditLog::where('action', 'agent_role.updated')->first()->metadata['before']['name'])->toBe('Reviewer 0')
        ->and(AuditLog::where('action', 'agent_role.deleted')->count())->toBe(2)
        ->and(AuditLog::where('action', 'agent_role.created')->first()->target_label)->toBe('Reviewer 0')
        // The instructions text is never written to the audit log.
        ->and(AuditLog::where('action', 'like', 'agent_role.%')->get()->toJson())->not->toContain($this->payload['instructions']);
});

test('Members and agent tokens cannot read or write roles', function () {
    $role = AgentRole::create(['workspace_id' => $this->ws->id, 'name' => 'Mine', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]);
    $this->actingAs($this->member);
    $this->get(w('/settings/agents/roles'))->assertForbidden();
    $this->post(w('/settings/agents/roles'), $this->payload)->assertForbidden();
    $this->patch(w("/settings/agents/roles/{$role->id}"), $this->payload)->assertForbidden();
    $this->delete(w("/settings/agents/roles/{$role->id}"))->assertForbidden();
    $this->patch(w("/settings/agents/roles/{$role->id}/apply"), ['apply_mode' => 'apply'])->assertForbidden();
    expect(AgentRole::where('workspace_id', $this->ws->id)->count())->toBe(1)->and($role->fresh()->apply_mode)->toBe('propose');

    [, $token] = makeAgent($this->owner, AgentLevel::Delete);
    auth()->forgetGuards();
    $this->flushSession();
    $this->withToken($token)->postJson(w('/settings/agents/roles'), $this->payload)->assertStatus(401);
    expect(AgentRole::where('workspace_id', $this->ws->id)->count())->toBe(1);
});

test('tools are limited to the five run tools, at least one, and instructions to 4,000 characters', function () {
    $this->actingAs($this->owner);
    foreach ([
        ['allowed_tools' => []], ['allowed_tools' => ['read_issue', 'delete_issue']], ['allowed_tools' => 'read_issue'],
        ['instructions' => str_repeat('a', 4001)], ['instructions' => ''], ['name' => ''], ['apply_mode' => 'maybe'],
    ] as $bad) {
        $this->post(w('/settings/agents/roles'), [...$this->payload, ...$bad])->assertSessionHasErrors();
    }
    expect(AgentRole::where('workspace_id', $this->ws->id)->count())->toBe(0);
    $this->post(w('/settings/agents/roles'), [...$this->payload, 'allowed_tools' => RunTools::ALL, 'instructions' => str_repeat('a', 4000)])->assertSessionHasNoErrors();
    expect(AgentRole::where('workspace_id', $this->ws->id)->sole()->allowed_tools)->toBe(RunTools::ALL);
});

test('names are unique per workspace and never a built-in name or "Instruction"', function () {
    $this->actingAs($this->owner);
    $this->post(w('/settings/agents/roles'), $this->payload);
    foreach (['Reviewer', ' reviewer ', 'TRIAGE', 'writer', 'Instruction', ' instruction', 'INSTRUCTION'] as $name) {
        $this->post(w('/settings/agents/roles'), [...$this->payload, 'name' => $name])->assertSessionHasErrors('name');
    }
    expect(AgentRole::where('workspace_id', $this->ws->id)->count())->toBe(1);

    // Renaming to a clash is refused too; keeping its own name is not.
    $other = AgentRole::create(['workspace_id' => $this->ws->id, 'name' => 'Other', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]);
    $this->patch(w("/settings/agents/roles/{$other->id}"), [...$this->payload, 'name' => 'Reviewer'])->assertSessionHasErrors('name');
    $this->patch(w("/settings/agents/roles/{$other->id}"), [...$this->payload, 'name' => 'Other'])->assertSessionHasNoErrors();
});

test('built-in roles cannot be edited or deleted, only their apply switch changes', function () {
    $triage = AgentRole::whereNull('workspace_id')->where('name', 'Triage')->sole();
    $this->actingAs($this->owner);
    $this->patch(w("/settings/agents/roles/{$triage->id}"), $this->payload)->assertNotFound();
    $this->delete(w("/settings/agents/roles/{$triage->id}"))->assertNotFound();
    expect($triage->fresh()->name)->toBe('Triage');

    $this->patch(w("/settings/agents/roles/{$triage->id}/apply"), ['apply_mode' => 'apply'])->assertSessionHasNoErrors();
    expect($this->ws->fresh()->setting('agent_role_apply'))->toBe([(string) $triage->id => 'apply'])
        ->and($triage->fresh()->apply_mode)->toBe('propose')
        ->and($triage->appliesDirectly($this->ws->fresh()))->toBeTrue();

    $this->patch(w("/settings/agents/roles/{$triage->id}/apply"), ['apply_mode' => 'propose']);
    expect($this->ws->fresh()->setting('agent_role_apply'))->toBe([])->and($triage->appliesDirectly($this->ws->fresh()))->toBeFalse();
    expect(AuditLog::where('action', 'agent_role.apply_mode_changed')->orderBy('id')->get()->map->metadata->all())->toEqual([
        ['role' => 'Triage', 'before' => 'propose', 'after' => 'apply'], ['role' => 'Triage', 'before' => 'apply', 'after' => 'propose'],
    ]);
});

test('a custom role keeps its apply switch in apply_mode; no change is no audit row', function () {
    $this->actingAs($this->owner)->post(w('/settings/agents/roles'), $this->payload);
    $role = AgentRole::where('workspace_id', $this->ws->id)->sole();
    $this->patch(w("/settings/agents/roles/{$role->id}/apply"), ['apply_mode' => 'apply']);
    $this->patch(w("/settings/agents/roles/{$role->id}/apply"), ['apply_mode' => 'apply']);
    $this->patch(w("/settings/agents/roles/{$role->id}/apply"), ['apply_mode' => 'sometimes'])->assertSessionHasErrors('apply_mode');
    expect($role->fresh()->apply_mode)->toBe('apply')->and($role->fresh()->appliesDirectly($this->ws->fresh()))->toBeTrue()
        ->and(AuditLog::where('action', 'agent_role.apply_mode_changed')->count())->toBe(1);
});

test('another workspace\'s role is not found', function () {
    $other = User::factory()->create();
    $b = makeWorkspace($other, 'bravo');
    $theirs = AgentRole::create(['workspace_id' => $b->id, 'name' => 'Theirs', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]);
    useWorkspace($this->ws);
    $this->actingAs($this->owner);
    $this->patch(w("/settings/agents/roles/{$theirs->id}"), $this->payload)->assertNotFound();
    $this->delete(w("/settings/agents/roles/{$theirs->id}"))->assertNotFound();
    $this->patch(w("/settings/agents/roles/{$theirs->id}/apply"), ['apply_mode' => 'apply'])->assertNotFound();
    expect($theirs->fresh()->apply_mode)->toBe('propose');
});

test('the page lists built-in and custom roles for Owners and Admins', function () {
    AgentRole::create(['workspace_id' => $this->ws->id, 'name' => 'Mine', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]);
    $this->actingAs($this->admin)->get(w('/settings/agents/roles'))->assertInertia(fn (Assert $p) => $p->component('Settings/AgentRoles')
        ->where('roles', fn ($roles) => collect($roles)->pluck('name')->sort()->values()->all() === ['Mine', 'Planner', 'Release notes', 'Summariser', 'Triage', 'Writer']
            && collect($roles)->firstWhere('name', 'Mine')['builtin'] === false && collect($roles)->firstWhere('name', 'Triage')['builtin'] === true)
        ->where('tools', RunTools::ALL));
});

test('deleting a role keeps past runs, and a run whose role was deleted does not get all tools', function () {
    $this->actingAs($this->owner)->post(w('/settings/agents/roles'), [...$this->payload, 'name' => 'Narrow', 'allowed_tools' => ['read_issue']]);
    $role = AgentRole::where('workspace_id', $this->ws->id)->sole();
    aiReady($this->ws);
    [$agent] = makeAgent($this->owner, AgentLevel::Write);
    $issue = makeIssue($this->web, $this->owner);
    $run = app(AgentRunService::class)->start($this->owner, $agent, $issue, $role, null);

    $this->delete(w("/settings/agents/roles/{$role->id}"));

    $run = $run->fresh();
    expect(AgentRun::find($run->id))->not->toBeNull()->and($run->role_id)->toBeNull()->and($run->role_name)->toBe('Narrow');
    $result = app(RunTools::class)->call($run->load('agent'), 'propose_fields', ['title' => 'x']);
    expect($result['error'])->toContain('Unknown tool');

    // Started afterwards, the run ends without asking the provider anything.
    $ai = scriptAi([]);
    $run = runAgentNow($run);
    expect($run->status)->toBe(AgentRunStatus::Failed)->and($run->error)->toBe('The role Narrow was deleted.')->and($ai->calls)->toBe([]);
});
