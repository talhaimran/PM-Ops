<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Jobs\RunAgent;
use App\Models\AgentRole;
use App\Models\AgentRun;
use App\Models\AiProvider;
use App\Models\User;
use App\Services\Entitlements;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Step B (B-R10): starting runs on the issues selected in the list view.

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    aiReady($this->ws);
    [$this->agent] = makeAgent($this->owner, AgentLevel::Write, name: 'Helper');
    $this->keys = fn (int $n) => collect(range(1, $n))->map(fn () => makeIssue($this->web, $this->owner)->key)->all();
    $this->triage = AgentRole::whereNull('workspace_id')->where('name', 'Triage')->sole();
});

test('the list view starts one queued run per selected issue', function () {
    $keys = ($this->keys)(3);
    $this->actingAs($this->owner)->post(w('/runs'), ['issues' => $keys, 'agent' => $this->agent->id, 'role' => $this->triage->id, 'instruction' => 'Be brief.'])
        ->assertSessionHasNoErrors();

    $runs = AgentRun::orderBy('id')->get();
    expect($runs->pluck('issue_key')->all())->toBe($keys)
        ->and($runs->pluck('user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($runs->pluck('role_name')->unique()->all())->toBe(['Triage'])
        ->and($runs->pluck('instruction')->unique()->all())->toBe(['Be brief.']);
    Queue::assertPushed(RunAgent::class, 3);
});

test('25 issues are allowed, 26 are refused with nothing queued', function () {
    $keys = ($this->keys)(26);
    $this->actingAs($this->owner)->post(w('/runs'), ['issues' => $keys, 'agent' => $this->agent->id, 'instruction' => 'x'])
        ->assertSessionHasErrors(['issues' => 'Choose at most 25 issues.']);
    expect(AgentRun::count())->toBe(0);

    $this->post(w('/runs'), ['issues' => array_slice($keys, 0, 25), 'agent' => $this->agent->id, 'instruction' => 'x'])->assertSessionHasNoErrors();
    expect(AgentRun::count())->toBe(25);
});

test('the selection needs an issue, no duplicates, and a role or an instruction', function () {
    $keys = ($this->keys)(2);
    $this->actingAs($this->owner);
    $this->post(w('/runs'), ['issues' => [], 'agent' => $this->agent->id, 'instruction' => 'x'])->assertSessionHasErrors('issues');
    $this->post(w('/runs'), ['agent' => $this->agent->id, 'instruction' => 'x'])->assertSessionHasErrors('issues');
    $this->post(w('/runs'), ['issues' => [$keys[0], $keys[0]], 'agent' => $this->agent->id, 'instruction' => 'x'])->assertSessionHasErrors('issues.1');
    $this->post(w('/runs'), ['issues' => $keys, 'agent' => $this->agent->id])->assertSessionHasErrors('instruction');
    expect(AgentRun::count())->toBe(0);
});

test('a day limit with room for 3 refuses 5 selected whole, naming the room', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::AgentRunsPerDay, 5, 'override');
    $keys = ($this->keys)(7);
    $this->actingAs($this->owner)->post(w('/runs'), ['issues' => array_slice($keys, 0, 2), 'agent' => $this->agent->id, 'instruction' => 'x']);
    expect(AgentRun::count())->toBe(2);

    $response = $this->post(w('/runs'), ['issues' => array_slice($keys, 2, 5), 'agent' => $this->agent->id, 'instruction' => 'x']);
    $response->assertSessionHasErrors('plan_limit');
    expect(AgentRun::count())->toBe(2)->and(session('planLimit'))->toMatchArray(['error' => 'plan_limit', 'limit' => 'agent_runs_per_day', 'allowed' => 5, 'current' => 2]);

    $this->post(w('/runs'), ['issues' => array_slice($keys, 2, 3), 'agent' => $this->agent->id, 'instruction' => 'x'])->assertSessionHasNoErrors();
    expect(AgentRun::count())->toBe(5);
});

test('an issue the person or the agent cannot see is refused by key, and nothing is queued', function () {
    $keys = ($this->keys)(1);
    $ops = makeProject($this->owner, 'OPS');
    $hidden = makeIssue($ops, $this->owner);
    [$scoped] = makeAgent($this->owner, AgentLevel::Write, ['WEB'], 'Scoped');
    $this->actingAs($this->owner)->post(w('/runs'), ['issues' => [...$keys, $hidden->key], 'agent' => $scoped->id, 'instruction' => 'x'])
        ->assertSessionHasErrors(['issue' => "{$scoped->label()} can't see {$hidden->key}. Add its project to the agent in Settings → Agents."]);
    expect(AgentRun::count())->toBe(0);

    $viewer = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    [$theirs] = makeAgent($viewer, AgentLevel::Write);
    $this->actingAs($viewer)->post(w('/runs'), ['issues' => [$keys[0], $hidden->key], 'agent' => $theirs->id, 'instruction' => 'x'])->assertSessionHasErrors();
    expect(AgentRun::count())->toBe(0);
});

test('a Viewer selecting an issue they can only read gets a form error naming it, and nothing is queued', function () {
    $keys = ($this->keys)(2);
    $ops = makeProject($this->owner, 'OPS');
    $readOnly = makeIssue($ops, $this->owner);
    $member = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    addMember($ops, $member, ProjectRole::Viewer);
    [$theirs] = makeAgent($member, AgentLevel::Write);

    $this->actingAs($member)->post(w('/runs'), ['issues' => [$keys[0], $readOnly->key], 'agent' => $theirs->id, 'instruction' => 'x'])
        ->assertSessionHasErrors(['issue' => "You can't change {$readOnly->key}, so an agent can't work on it."]);
    expect(AgentRun::count())->toBe(0);
});

test('only your own agents and real roles are accepted, as for one issue', function () {
    $keys = ($this->keys)(1);
    [$theirs] = makeAgent(addMember($this->web, User::factory()->create(), ProjectRole::Member), AgentLevel::Write);
    $this->actingAs($this->owner);
    $this->post(w('/runs'), ['issues' => $keys, 'agent' => $theirs->id, 'instruction' => 'x'])->assertSessionHasErrors('agent');
    $this->post(w('/runs'), ['issues' => $keys, 'agent' => $this->agent->id, 'role' => 999999])->assertSessionHasErrors('role');
    expect(AgentRun::count())->toBe(0);
});

test('the Search page offers the selection the same agents and roles, only with a provider and Mode C', function () {
    $this->actingAs($this->owner)->get(w('/search'))->assertInertia(fn (Assert $p) => $p->where('ask.agents', [['id' => $this->agent->id, 'label' => 'Helper']])
        ->where('ask.roles', fn ($roles) => collect($roles)->pluck('name')->contains('Triage')));

    AiProvider::query()->delete();
    $this->get(w('/search'))->assertInertia(fn (Assert $p) => $p->where('ask', null));
});
