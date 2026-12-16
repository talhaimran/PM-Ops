<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ApprovalService;
use App\Services\CurrentWorkspace;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Support\HistoryWindow;
use Carbon\CarbonImmutable;

// 10-R7: history_days is one server rule (HistoryWindow); every activity list clips to it and says history_limited.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->free = fn () => app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override');
});

test('start is the UTC day history_days − 1 days ago, null when unlimited; clip moves only earlier dates', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 13:45:00', 'UTC'));
    expect(HistoryWindow::start($this->ws))->toBeNull()
        ->and(HistoryWindow::clip($this->ws, CarbonImmutable::parse('2020-01-01')))->toEqual([CarbonImmutable::parse('2020-01-01'), false]);

    ($this->free)();
    $start = HistoryWindow::start($this->ws);
    expect($start->toIso8601String())->toBe('2026-09-17T00:00:00+00:00')
        ->and(HistoryWindow::clip($this->ws, CarbonImmutable::parse('2025-01-01')))->toEqual([$start, true])
        ->and(HistoryWindow::clip($this->ws, CarbonImmutable::parse('2026-12-01')))->toEqual([CarbonImmutable::parse('2026-12-01'), false]);
});

/** WEB-1 made 200 days ago and edited then, then edited today. */
function oldAndNewActivity($t): void
{
    $t->travel(-200)->days();
    $issue = makeIssue($t->web, $t->ann, ['title' => 'Old']);
    app(IssueService::class)->update($issue, $t->ann, ['title' => 'Older edit']);
    $t->travelBack();
    app(IssueService::class)->update($issue->refresh(), $t->ann, ['title' => 'New edit']);
}

test('web issue page, REST and MCP activity hide rows before the window and say so; unlimited shows all', function () {
    oldAndNewActivity($this);
    [, $token] = makeAgent($this->ann, AgentLevel::Read);

    $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertInertia(fn ($p) => $p->has('activity', 3)->where('history_limited', false));
    asToken($token)->getJson('/api/v1/issues/WEB-1/activity')->assertJsonCount(3, 'data')->assertJsonPath('meta.history_limited', false);

    ($this->free)();
    $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertInertia(fn ($p) => $p->has('activity', 1)->where('activity.0.changes.title.to', 'New edit')->where('history_limited', true));
    asToken($token)->getJson('/api/v1/issues/WEB-1/activity')->assertJsonCount(1, 'data')->assertJsonPath('meta.history_limited', true)->assertJsonPath('data.0.changes.title.to', 'New edit');
    $mcp = mcpJson($token, 'get_issue_activity', ['issue' => 'WEB-1']);
    expect($mcp['data'])->toHaveCount(1)->and($mcp['history_limited'])->toBeTrue()->and($mcp['meta']['total'])->toBe(1);
});

test('an issue with only recent activity is not limited', function () {
    ($this->free)();
    makeIssue($this->web, $this->ann);
    [, $token] = makeAgent($this->ann, AgentLevel::Read);

    asToken($token)->getJson('/api/v1/issues/WEB-1/activity')->assertJsonCount(1, 'data')->assertJsonPath('meta.history_limited', false);
});

test('get_updates with an old since or cursor skips updates before the window and says so', function () {
    $this->travel(-200)->days();
    foreach (range(1, 2) as $n) {
        makeIssue($this->web, $this->ann, ['status' => 'In Review']);
    }
    [, $token] = makeAgent($this->ann, AgentLevel::Write);
    $old = asToken($token)->postJson('/api/v1/issues/WEB-1/move', ['status' => 'Done'])->json('approval_request.id');
    app(ApprovalService::class)->approve(ApprovalRequest::findOrFail($old), $this->ann);
    $this->travel(1)->second();
    $cursor = asToken($token)->getJson('/api/v1/me/updates')->assertJsonCount(1, 'data')->json('meta.next_cursor');
    $this->travelBack();
    $new = asToken($token)->postJson('/api/v1/issues/WEB-2/move', ['status' => 'Done'])->json('approval_request.id');
    app(ApprovalService::class)->reject(ApprovalRequest::findOrFail($new), $this->ann, 'No');
    $this->travel(1)->second();

    ($this->free)();
    asToken($token)->getJson('/api/v1/me/updates?since=2025-01-01T00:00:00Z')->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.approval_request_id', $new)->assertJsonPath('meta.history_limited', true);
    $mcp = mcpJson($token, 'get_updates', ['cursor' => $cursor]);
    expect(collect($mcp['updates'])->pluck('approval_request_id')->all())->toBe([$new])->and($mcp['history_limited'])->toBeTrue();
    // A cursor inside the window is not cut.
    $recent = asToken($token)->getJson('/api/v1/me/updates?since='.urlencode(now()->subDay()->toIso8601String()))->assertJsonCount(1, 'data');
    expect($recent->json('meta.history_limited'))->toBeFalse();
});

test('an edit conflict and a change-set check never take changes before the window as no change: they are truncated', function () {
    $this->travel(-200)->days();
    $issue = makeIssue($this->web, $this->ann, ['title' => 'Old']);
    $sent = $issue->version;
    app(IssueService::class)->update($issue, $this->ann, ['priority' => 'high']);
    $this->travelBack();
    ($this->free)();
    app(CurrentWorkspace::class)->set($this->ws);

    $truncated = null;
    $changes = app(ActivityLogger::class)->changesSince($issue->refresh(), $sent, $this->ann, $truncated);
    expect($changes)->toBe([])->and($truncated)->toBeTrue();
});
