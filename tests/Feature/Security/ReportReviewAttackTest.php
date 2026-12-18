<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\ReportService;
use App\Services\SprintService;
use App\Services\VersionService;
use Carbon\CarbonImmutable;

// Task 2 review: reports agree on REST, MCP and the service, never hint hidden issues, and follow the plan's window.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $this->issues = app(IssueService::class);
    $this->edit = fn (string $key, array $data) => $this->issues->update($this->issues->resolve($this->ann, $key), $this->ann, $data);
});

test('burndown and sprint report: the service, REST and MCP give the same hand-computed numbers', function () {
    reportSprintFixture($this->web, $this->ann);
    [, $token] = makeAgent($this->ann, AgentLevel::Read);

    $service = app(ReportService::class)->report($this->web->refresh(), $this->ann, 'burndown', ['sprint' => 'S1']);
    $rest = asToken($token)->getJson('api/v1/projects/WEB/reports/burndown?sprint=S1')->assertOk()->json('data');
    $mcp = mcpJson($token, 'get_report', ['project' => 'WEB', 'report' => 'burndown', 'sprint' => 'S1']);
    expect(collect($rest['rows'])->pluck('remaining')->all())->toEqual([10, 10, 13, 11, 9, 9])
        ->and($rest)->toEqual($service)->and($mcp)->toEqual($service);

    $sprint = asToken($token)->getJson('api/v1/projects/WEB/reports/sprint?sprint=S1')->assertOk()->json('data');
    expect($sprint)->toEqual(mcpJson($token, 'get_report', ['project' => 'WEB', 'report' => 'sprint', 'sprint' => 'S1']));
});

test('Done, reopened, then Won\'t do: remaining again after the reopen and never completed', function () {
    $sprints = app(SprintService::class);
    ($this->at)('2026-12-01 09:00:00');
    $s = $sprints->create($this->web, ['name' => 'S1', 'end_date' => '2026-12-05']);
    makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 5]); // WEB-1
    makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 2]); // WEB-2
    ($this->at)('2026-12-01 10:00:00');
    $sprints->start($s, ['end_date' => '2026-12-05'], $this->ann);
    ($this->at)('2026-12-02 10:00:00');
    ($this->edit)('WEB-1', ['status' => 'Done']);
    ($this->at)('2026-12-03 10:00:00');
    ($this->edit)('WEB-1', ['status' => 'To Do']);
    ($this->at)('2026-12-04 10:00:00');
    ($this->edit)('WEB-1', ['status' => 'Done', 'resolution' => 'wont_do']);
    ($this->edit)('WEB-2', ['status' => 'Done']);
    ($this->at)('2026-12-05 18:00:00');
    $sprints->complete($s->refresh(), $this->ann, 'backlog');
    ($this->at)('2026-12-06 09:00:00');

    $report = fn (string $name) => app(ReportService::class)->report($this->web->refresh(), $this->ann, $name, ['sprint' => 'S1']);
    // 1 Dec 10:00, 2 Dec 00:00, 3 Dec 00:00 (WEB-1 done), 4 Dec 00:00 (reopened), 5 Dec 00:00 (WEB-2 done, WEB-1 Won't do), 5 Dec 18:00.
    expect(collect($report('burndown')['rows'])->pluck('remaining')->all())->toEqual([7, 7, 2, 7, 5, 5])
        ->and(collect($report('sprint')['rows'])->map(fn ($r) => [$r['group'], $r['key']])->all())->toEqual([['completed', 'WEB-2'], ['not_completed', 'WEB-1']])
        ->and(collect($report('velocity')['rows'])->map(fn ($r) => [$r['committed'], $r['completed']])->all())->toEqual([[7, 2]]);
});

test('burnup approximate_before is the table\'s first scope event (about the deploy date), the same for everyone; it names no issue', function () {
    $ops = makeProject($this->ann, 'OPS');
    ($this->at)('2026-11-01 10:00:00');
    makeIssue($this->web, $this->ann, ['type' => 'initiative']);                     // WEB-1
    makeIssue($ops, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1']);            // OPS-1 joins 1 Nov
    ($this->at)('2026-11-20 10:00:00');
    makeIssue($this->web, $this->ann, ['type' => 'epic', 'parent' => 'WEB-1']);      // WEB-2 joins 20 Nov
    ($this->at)('2026-12-01 10:00:00');

    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    [, $bobs] = makeAgent($bob, AgentLevel::Read);
    [, $anns] = makeAgent($this->ann, AgentLevel::Read);
    $url = 'api/v1/projects/WEB/reports/burnup?epic=WEB-1&measure=count&from=2026-10-31';

    $forBob = asToken($bobs)->getJson($url)->assertOk();
    expect(asToken($anns)->getJson($url)->json('data.meta.approximate_before'))->toBe('2026-11-01T10:00:00+00:00')
        ->and($forBob->json('data.meta.approximate_before'))->toBe('2026-11-01T10:00:00+00:00')
        ->and($forBob->getContent())->not->toContain('OPS');
});

test('a version or a sprint of another project is not found, and the message lists only this project\'s', function () {
    $ops = makeProject($this->ann, 'OPS');
    app(VersionService::class)->create($ops, $this->ann, ['name' => 'opsrel']);
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    app(SprintService::class)->create($ops, ['name' => 'OpsSprint']);
    app(SprintService::class)->create($this->web, ['name' => 'S1']);
    $bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    [, $token] = makeAgent($bob, AgentLevel::Read);

    $v = asToken($token)->getJson('api/v1/projects/WEB/reports/burnup?version=opsrel')->assertNotFound();
    expect($v->json('errors.version.0'))->toBe('Version "opsrel" was not found in WEB. Versions: 1.0.');
    $s = asToken($token)->getJson('api/v1/projects/WEB/reports/burndown?sprint=OpsSprint')->assertNotFound();
    expect($s->json('errors.sprint.0'))->toBe('Sprint "OpsSprint" was not found in WEB. Sprints: S1.');
});

test('refusals read the same on REST and MCP', function () {
    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    $mcpText = fn (array $args) => asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_report', 'arguments' => ['project' => 'WEB', ...$args]]])
        ->assertOk()->json('result.content.0.text');

    foreach ([
        [['report' => 'pie'], 'pie', ''],
        [['report' => 'burnup'], 'burnup', ''],
        [['report' => 'cycle_time', 'from' => '12/01/2026'], 'cycle_time', '?from=12/01/2026'],
        [['report' => 'burndown'], 'burndown', ''],
    ] as [$args, $report, $query]) {
        $rest = asToken($token)->getJson("api/v1/projects/WEB/reports/{$report}{$query}")->json('errors');
        expect($mcpText($args))->toContain(collect($rest)->flatten()->first());
    }

    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);
    expect(asToken($token)->getJson('api/v1/projects/WEB/reports/velocity')->assertUnprocessable()->json('errors.report.0'))->toBe('WEB has sprints turned off.')
        ->and($mcpText(['report' => 'velocity']))->toContain('WEB has sprints turned off.')
        ->and(app(ReportService::class)->availableFor($this->web->refresh()))->toBe(['burnup', 'cumulative_flow', 'cycle_time']);
    // Kanban reports still answer with sprints off.
    asToken($token)->getJson('api/v1/projects/WEB/reports/cumulative_flow')->assertOk();
});

test('a project Viewer\'s read-level agent reads reports on REST and MCP', function () {
    $vic = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    [, $token] = makeAgent($vic, AgentLevel::Read);

    asToken($token)->getJson('api/v1/projects/WEB/reports/cumulative_flow')->assertOk();
    expect(mcpJson($token, 'get_report', ['project' => 'WEB', 'report' => 'cycle_time']))->toHaveKey('series');
});

test('Free: a velocity sprint that started before the window says history_limited (10-R7)', function () {
    $sprints = app(SprintService::class);
    ($this->at)('2026-09-01 10:00:00');
    $s = $sprints->create($this->web, ['name' => 'S1']);
    makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 3]);
    $sprints->start($s, [], $this->ann);
    ($this->at)('2026-09-20 10:00:00');
    $sprints->complete($s->refresh(), $this->ann, 'backlog');
    ($this->at)('2026-12-10 10:00:00');
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override'); // window starts 2026-09-12

    $r = app(ReportService::class)->report($this->web->refresh(), $this->ann, 'velocity', []);
    // S1 is kept (completed in the window) but its "committed" is read at 1 Sep, before the window: the report must say so.
    expect(collect($r['rows'])->pluck('sprint')->all())->toBe(['S1'])->and($r['meta']['history_limited'])->toBeTrue();
    // Committed as of the window's start (S1's issue was in scope then).
    expect($r['rows'][0])->toMatchArray(['started_at' => '2026-09-12T00:00:00+00:00', 'committed' => 3]);
});
