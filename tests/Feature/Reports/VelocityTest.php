<?php

use App\Enums\Entitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ReportService;
use App\Services\SprintService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

// 10-R5 velocity: committed = scope at start (estimates then), completed = completed issues in scope at completion (estimates then).

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->sprints = app(SprintService::class);
    $this->issues = app(IssueService::class);
    $this->at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $this->edit = fn (int $n, array $data) => $this->issues->update($this->issues->resolve($this->ann, "WEB-{$n}"), $this->ann, $data);
    $this->report = fn (array $params = []) => app(ReportService::class)->report($this->web->refresh(), $this->ann, 'velocity', $params);
});

/** A sprint started at $start and completed at $end, with $during run in between. */
function velocitySprint($t, string $name, string $start, string $end, ?Closure $before = null, ?Closure $during = null): void
{
    ($t->at)($start);
    $sprint = $t->sprints->create($t->web, ['name' => $name]);
    $before && $before();
    $t->sprints->start($sprint, [], $t->ann);
    $during && $during();
    ($t->at)($end);
    $t->sprints->complete($sprint->refresh(), $t->ann, 'backlog');
}

test('re-estimates, a reopen and a Won\'t do count at the right instants; the active sprint is left out', function () {
    velocitySprint($this, 'S1', '2026-12-01 10:00:00', '2026-12-05 18:00:00', function () {
        makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 3]); // WEB-1
        makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => 5]); // WEB-2
    }, function () {
        ($this->at)('2026-12-03 10:00:00');
        ($this->edit)(1, ['status' => 'Done']);
    });
    velocitySprint($this, 'S2', '2026-12-06 10:00:00', '2026-12-12 18:00:00', function () {
        ($this->edit)(2, ['sprint' => 'S2']);
        makeIssue($this->web, $this->ann, ['sprint' => 'S2', 'story_points' => 2]); // WEB-3
        makeIssue($this->web, $this->ann, ['sprint' => 'S2', 'story_points' => 4]); // WEB-4
    }, function () {
        ($this->at)('2026-12-07 10:00:00');
        ($this->edit)(2, ['story_points' => 8]);
        ($this->at)('2026-12-08 10:00:00');
        ($this->edit)(2, ['status' => 'Done']);
        ($this->at)('2026-12-09 10:00:00');
        ($this->edit)(3, ['status' => 'Done']);
        ($this->edit)(4, ['status' => 'Done', 'resolution' => 'wont_do']);
        ($this->at)('2026-12-10 10:00:00');
        ($this->edit)(3, ['status' => 'To Do']);
    });
    ($this->at)('2026-12-13 10:00:00');
    $this->sprints->start($this->sprints->create($this->web, ['name' => 'S3']), [], $this->ann);

    $r = ($this->report)();
    expect(collect($r['rows'])->map(fn ($r) => Arr::only($r, ['sprint', 'committed', 'completed']))->all())->toEqual([
        ['sprint' => 'S1', 'committed' => 8, 'completed' => 3],
        ['sprint' => 'S2', 'committed' => 11, 'completed' => 8],
    ])->and(collect($r['series'])->firstWhere('key', 'committed')['points'])->toEqual([['x' => 'S1', 'y' => 8], ['x' => 'S2', 'y' => 11]])
        ->and(collect($r['series'])->firstWhere('key', 'completed')['points'])->toEqual([['x' => 'S1', 'y' => 3], ['x' => 'S2', 'y' => 8]]);

    expect(collect(($this->report)(['measure' => 'count'])['rows'])->map(fn ($r) => Arr::only($r, ['committed', 'completed']))->all())
        ->toEqual([['committed' => 2, 'completed' => 1], ['committed' => 3, 'completed' => 1]]);
});

test('the last 8 completed sprints only; Free drops sprints completed before the window and says so', function () {
    foreach (range(1, 10) as $n) {
        velocitySprint($this, "S{$n}", sprintf('2026-09-%02d 10:00:00', $n), sprintf('2026-09-%02d 18:00:00', $n));
    }
    ($this->at)('2026-12-03 12:00:00');
    expect(collect(($this->report)()['rows'])->pluck('sprint')->all())->toBe(['S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'S9', 'S10'])
        ->and(($this->report)()['meta']['history_limited'])->toBeFalse();

    app(Entitlements::class)->set($this->web->workspace, Entitlement::HistoryDays, '90', 'override');
    // Window starts 2026-09-05.
    $r = ($this->report)();
    expect(collect($r['rows'])->pluck('sprint')->all())->toBe(['S5', 'S6', 'S7', 'S8', 'S9', 'S10'])->and($r['meta']['history_limited'])->toBeTrue();
});

test('no completed sprints: empty rows', function () {
    expect(($this->report)())->toMatchArray(['rows' => [], 'series' => [['key' => 'committed', 'name' => 'Committed', 'color' => null, 'points' => []], ['key' => 'completed', 'name' => 'Completed', 'color' => null, 'points' => []]]]);
});
