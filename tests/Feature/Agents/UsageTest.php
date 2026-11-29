<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunStatus;
use App\Enums\WorkspaceRole;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AiSettingsService;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

// Step B (B-R9, B-R11, B-D6): run limits, and token usage on Settings → AI and the Agents page.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    aiReady($this->ws, ['monthly_token_cap' => 10000]);
    $this->member = User::factory()->create();
    $this->ws->addMember($this->member, WorkspaceRole::Member);
    [$this->agent] = makeAgent($this->owner, AgentLevel::Write, name: 'Helper');
    [$this->memberAgent] = makeAgent($this->member, AgentLevel::Write, name: 'Mine');
    $this->run = fn ($agent, $user, int $in, int $out = 0, ?Carbon $at = null) => tap(AgentRun::create([
        'workspace_id' => $this->ws->id, 'issue_key' => 'WEB-1', 'user_id' => $user->id, 'agent_id' => $agent->id, 'role_name' => 'Triage',
        'instruction' => 'SECRET-INSTRUCTION', 'status' => AgentRunStatus::Finished, 'tokens_in' => $in, 'tokens_out' => $out,
    ]), fn ($run) => $at && $run->forceFill(['created_at' => $at])->save());
});

test('run limits default, validate their ranges, are audited and used by the next run', function () {
    expect(app(AiSettingsService::class)->runLimits($this->ws))->toBe(['max_steps' => 15, 'token_budget' => 50000, 'timeout_seconds' => 180]);

    $this->actingAs($this->owner);
    foreach ([['max_steps' => 0], ['max_steps' => 51], ['token_budget' => 999], ['token_budget' => 1000001], ['timeout_seconds' => 29], ['timeout_seconds' => 601], ['max_steps' => 'many']] as $bad) {
        $this->patch(w('/settings/ai/run-limits'), [...['max_steps' => 15, 'token_budget' => 50000, 'timeout_seconds' => 180], ...$bad])->assertSessionHasErrors(array_key_first($bad));
    }
    expect(AuditLog::where('action', 'agent_run_limits.changed')->count())->toBe(0);

    $this->patch(w('/settings/ai/run-limits'), ['max_steps' => 50, 'token_budget' => 1000, 'timeout_seconds' => 30])->assertSessionHasNoErrors();
    $fresh = $this->ws->fresh();
    expect(app(AiSettingsService::class)->runLimits($fresh))->toBe(['max_steps' => 50, 'token_budget' => 1000, 'timeout_seconds' => 30])
        ->and($fresh->setting('run_max_steps'))->toBe(50)
        ->and(AuditLog::where('action', 'agent_run_limits.changed')->sole()->metadata)->toEqual([
            'before' => ['max_steps' => 15, 'token_budget' => 50000, 'timeout_seconds' => 180], 'after' => ['max_steps' => 50, 'token_budget' => 1000, 'timeout_seconds' => 30],
        ]);

    $this->patch(w('/settings/ai/run-limits'), ['max_steps' => 50, 'token_budget' => 1000, 'timeout_seconds' => 30]);
    expect(AuditLog::where('action', 'agent_run_limits.changed')->count())->toBe(1);
});

test('only Owners and Admins change run limits', function () {
    $this->actingAs($this->member)->patch(w('/settings/ai/run-limits'), ['max_steps' => 5, 'token_budget' => 5000, 'timeout_seconds' => 60])->assertForbidden();
    expect($this->ws->fresh()->setting('run_max_steps'))->toBe(15);
});

test('Owners and Admins see the month against the cap, tokens by agent and the last 20 runs without their content', function () {
    ($this->run)($this->agent, $this->owner, 600, 400);
    ($this->run)($this->memberAgent, $this->member, 300);
    ($this->run)($this->agent, $this->owner, 5000, 0, now()->utc()->startOfMonth()->subSecond());
    foreach (range(1, 20) as $i) {
        ($this->run)($this->agent, $this->owner, 1);
    }
    // Another workspace's runs are never counted.
    $other = User::factory()->create();
    $b = makeWorkspace($other, 'bravo');
    AgentRun::create(['workspace_id' => $b->id, 'issue_key' => 'X-1', 'user_id' => $other->id, 'role_name' => 'Triage', 'status' => AgentRunStatus::Finished, 'tokens_in' => 77777]);
    useWorkspace($this->ws);

    $this->actingAs($this->owner)->get(w('/settings/ai'))->assertInertia(fn (Assert $p) => $p
        ->where('connection.used', 1320)->where('connection.cap', 10000)
        ->where('limits', ['max_steps' => 15, 'token_budget' => 50000, 'timeout_seconds' => 180])
        ->where('by_agent', [['agent' => 'Helper', 'tokens' => 1020], ['agent' => 'Mine', 'tokens' => 300]])
        ->has('recent', 20)
        ->where('recent.0', fn ($r) => $r->keys()->all() === ['id', 'who', 'agent', 'issue_key', 'role', 'status', 'tokens', 'created_at'] && $r['who'] === $this->owner->name)
        ->missing('recent.0.instruction'));
    expect(json_encode($this->actingAs($this->owner)->get(w('/settings/ai'))->viewData('page')))->not->toContain('SECRET-INSTRUCTION');
});

test('a Member gets no usage from Settings → AI', function () {
    $this->actingAs($this->member)->get(w('/settings/ai'))->assertForbidden();
});

test('the Agents page shows each agent\'s tokens this month, a Member only their own agents\'', function () {
    ($this->run)($this->agent, $this->owner, 600, 400);
    ($this->run)($this->memberAgent, $this->member, 300, 50);
    ($this->run)($this->memberAgent, $this->member, 9000, 0, now()->utc()->startOfMonth()->subDay());

    $this->actingAs($this->member)->get(w('/settings/agents'))->assertInertia(fn (Assert $p) => $p
        ->where('agents.0.tokens_month', 350)->where('others', []));
    $this->actingAs($this->owner)->get(w('/settings/agents'))->assertInertia(fn (Assert $p) => $p
        ->where('agents.0.tokens_month', 1000)->where('others.0.tokens_month', 350));
});
