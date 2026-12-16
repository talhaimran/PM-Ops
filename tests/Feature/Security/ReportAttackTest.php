<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ProjectService;
use Carbon\CarbonImmutable;

// 10-R5..R7, 10-R15, Review Focus 2 and 3: reports over REST and MCP show only what the caller may see, inside the plan's window.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC'));
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    makeIssue($this->web, $this->ann, ['type' => 'initiative', 'title' => 'Big']);                                        // WEB-1
    makeIssue($this->web, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1', 'story_points' => 3]);                      // WEB-2
    makeIssue($this->ops, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1', 'story_points' => 4, 'title' => 'Ops secret']); // OPS-1
    makeIssue($this->ops, $this->ann, ['title' => 'Ops task secret']);                                                    // OPS-2
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC'));
    $this->burnup = 'api/v1/projects/WEB/reports/burnup?epic=WEB-1&from=2026-12-11';
});

function reportMcp(string $token, array $arguments)
{
    return asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_report', 'arguments' => (object) $arguments]])->assertOk();
}

test('an agent scoped to WEB and a WEB Viewer never count an initiative\'s OPS child, on REST or MCP', function () {
    [, $scoped] = makeAgent($this->ann, AgentLevel::Read, ['WEB']);
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    [, $bobs] = makeAgent($bob, AgentLevel::Read);
    [, $full] = makeAgent($this->ann, AgentLevel::Read);

    $scope = fn ($json) => collect(collect($json['series'])->firstWhere('key', 'scope')['points'])->pluck('y')->last();
    expect($scope(asToken($full)->getJson($this->burnup)->assertOk()->json('data')))->toBe(7);
    foreach ([$scoped, $bobs] as $token) {
        $rest = asToken($token)->getJson($this->burnup)->assertOk();
        expect($scope($rest->json('data')))->toBe(3)->and($rest->getContent())->not->toContain('OPS')->not->toContain('secret');
        $mcp = mcpJson($token, 'get_report', ['project' => 'WEB', 'report' => 'burnup', 'epic' => 'WEB-1', 'from' => '2026-12-11']);
        expect($scope($mcp))->toBe(3)->and(json_encode($mcp))->not->toContain('OPS');
    }
});

test('a project the caller can\'t see is "not found" on REST and MCP, its reports and its epics alike', function () {
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    [, $token] = makeAgent($bob, AgentLevel::Read);

    asToken($token)->getJson('api/v1/projects/OPS/reports/cumulative_flow')->assertNotFound()->assertJsonPath('errors.project.0', fn ($m) => str_starts_with($m, 'Project "OPS" was not found.'));
    expect(reportMcp($token, ['project' => 'OPS', 'report' => 'cycle_time'])->json('result.isError'))->toBeTrue();
    // OPS-1 named as the epic of a WEB burnup answers like a missing key.
    asToken($token)->getJson('api/v1/projects/WEB/reports/burnup?epic=OPS-1')->assertNotFound()->assertJsonPath('errors.project.0', fn ($m) => str_starts_with($m, 'Project "OPS" was not found.'));
    // Ann sees OPS, but its epic isn't WEB's.
    [, $anns] = makeAgent($this->ann, AgentLevel::Read);
    asToken($anns)->getJson('api/v1/projects/WEB/reports/burnup?epic=OPS-1')->assertUnprocessable()->assertJsonPath('errors.epic.0', "OPS-1 isn't in WEB. Open the burnup from its own project.");
});

test('Free: a 2025 range is clipped to the window on REST and MCP and says history_limited', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override');
    [, $token] = makeAgent($this->ann, AgentLevel::Read);

    $rest = asToken($token)->getJson('api/v1/projects/WEB/reports/cumulative_flow?from=2025-01-01&to=2026-12-11')->assertOk();
    expect($rest->json('data.from'))->toBe('2026-09-13T00:00:00+00:00')->and($rest->json('data.meta.history_limited'))->toBeTrue()
        ->and($rest->json('data.rows.0.date'))->toBe('2026-09-13');
    $mcp = mcpJson($token, 'get_report', ['project' => 'WEB', 'report' => 'cycle_time', 'from' => '2025-01-01']);
    expect($mcp['from'])->toBe('2026-09-13T00:00:00+00:00')->and($mcp['meta']['history_limited'])->toBeTrue();
});

test('M3: a `to` before the window is a 422 naming the earliest date, the same on REST and MCP; a `to` alone sets a 30-day range', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->getJson('api/v1/projects/WEB/reports/cumulative_flow?to=2025-01-31')->assertOk()->assertJsonPath('data.from', '2025-01-02T00:00:00+00:00');

    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override');
    $message = 'History before 2026-09-13 is hidden on this plan. Pick a to date on or after it.';
    foreach (['cumulative_flow', 'velocity', 'burnup?epic=WEB-1&'] as $report) {
        $query = str_contains($report, '?') ? $report.'to=2026-01-31' : $report.'?to=2026-01-31';
        asToken($token)->getJson("api/v1/projects/WEB/reports/{$query}")->assertUnprocessable()->assertJsonPath('errors.to.0', $message);
    }
    expect(reportMcp($token, ['project' => 'WEB', 'report' => 'cycle_time', 'to' => '2026-01-31'])->json('result.content.0.text'))->toContain($message);
});

test('sprints off, an unknown report, bad dates and too long a range are refused with what to send', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);

    asToken($token)->getJson('api/v1/projects/WEB/reports/velocity')->assertUnprocessable()->assertJsonPath('errors.report.0', 'WEB has sprints turned off.');
    expect(reportMcp($token, ['project' => 'WEB', 'report' => 'burndown'])->json('result.content.0.text'))->toContain('WEB has sprints turned off.');
    asToken($token)->getJson('api/v1/projects/WEB/reports/pie')->assertNotFound()->assertJsonPath('errors.report.0', 'Report "pie" was not found. Reports for WEB: burnup, cumulative_flow, cycle_time.');
    asToken($token)->getJson('api/v1/projects/WEB/reports/cycle_time?from=12/01/2026')->assertUnprocessable()->assertJsonPath('errors.from.0', 'Dates look like 2026-12-31.');
    asToken($token)->getJson('api/v1/projects/WEB/reports/cycle_time?from=2026-12-02&to=2026-12-01')->assertUnprocessable()->assertJsonPath('errors.to.0', 'to is on or after from.');
    asToken($token)->getJson('api/v1/projects/WEB/reports/cumulative_flow?from=2020-01-01')->assertUnprocessable()->assertJsonPath('errors.from.0', 'Pick a range of at most 731 days.');
    asToken($token)->getJson('api/v1/projects/WEB/reports/cycle_time?measure=money')->assertUnprocessable();
});

test('a deleted issue is never counted or listed', function () {
    app(IssueService::class)->delete(app(IssueService::class)->resolve($this->ann, 'WEB-2'), $this->ann);
    [, $token] = makeAgent($this->ann, AgentLevel::Read);

    $rest = asToken($token)->getJson('api/v1/projects/WEB/reports/burnup?epic=WEB-1&from=2026-12-11&measure=count')->assertOk();
    expect(collect($rest->json('data.series.0.points'))->pluck('y')->all())->toBe([1, 1]);
});
