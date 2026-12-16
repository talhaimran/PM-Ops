<?php

use App\Enums\Entitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\ReportService;
use App\Services\SprintService;
use Illuminate\Validation\ValidationException;

// 10-R5 burndown, hand-computed from reportSprintFixture (tests/Pest.php).

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->sprint = reportSprintFixture($this->web, $this->ann);
    $this->report = fn (array $params = [], ?User $as = null) => app(ReportService::class)->report($this->web->refresh(), $as ?? $this->ann, 'burndown', $params);
    $this->ys = fn (array $r, string $key = 'remaining') => collect($r['series'])->firstWhere('key', $key)['points'];
});

test('remaining per UTC day plus the start and end instants: re-estimate, done, added, removed, Won\'t do stays', function () {
    $r = ($this->report)(['sprint' => 'S1']);

    expect(($this->ys)($r))->toEqual([
        ['x' => '2026-12-01T10:00:00+00:00', 'y' => 10],
        ['x' => '2026-12-02T00:00:00+00:00', 'y' => 10],
        ['x' => '2026-12-03T00:00:00+00:00', 'y' => 13],
        ['x' => '2026-12-04T00:00:00+00:00', 'y' => 11],
        ['x' => '2026-12-05T00:00:00+00:00', 'y' => 9],
        // WEB-4, moved out by the completion itself, is still remaining at that instant.
        ['x' => '2026-12-05T18:00:00+00:00', 'y' => 9],
    ])->and(($this->ys)($r, 'ideal'))->toEqual([
        ['x' => '2026-12-01T10:00:00+00:00', 'y' => 10],
        ['x' => '2026-12-05T23:59:59+00:00', 'y' => 0],
    ])->and($r)->toMatchArray(['report' => 'burndown', 'unit' => 'points', 'measure' => 'estimate', 'from' => '2026-12-01T10:00:00+00:00', 'to' => '2026-12-05T18:00:00+00:00'])
        ->and($r['meta'])->toMatchArray(['unestimated' => 0, 'approximate' => 0, 'history_limited' => false, 'sprint' => 'S1'])
        ->and($r['rows'][0])->toEqual(['at' => '2026-12-01T10:00:00+00:00', 'remaining' => 10, 'ideal' => 10])
        ->and(collect($r['rows'])->pluck('remaining')->all())->toEqual([10, 10, 13, 11, 9, 9]);
});

test('measure count counts issues; the default sprint is the latest completed one', function () {
    expect(collect(($this->ys)(($this->report)(['measure' => 'count'])))->pluck('y')->all())->toEqual([3, 3, 3, 3, 2, 2]);
});

test('an unestimated issue counts 0 and in meta.unestimated', function () {
    $s2 = app(SprintService::class)->create($this->web, ['name' => 'S2']);
    makeIssue($this->web, $this->ann, ['sprint' => 'S2', 'story_points' => 2]);
    makeIssue($this->web, $this->ann, ['sprint' => 'S2']);
    $this->travelTo('2026-12-07 10:00:00');
    app(SprintService::class)->start($s2, [], $this->ann);
    $this->travelTo('2026-12-08 10:00:00');

    $r = ($this->report)(['sprint' => 'S2']);
    expect(collect(($this->ys)($r))->pluck('y')->unique()->all())->toEqual([2])->and($r['meta']['unestimated'])->toBe(1);
    // Active: it ends now.
    expect($r['to'])->toBe('2026-12-08T10:00:00+00:00');
});

test('switching the unit to hours reads hour history: the past sprint shows as unestimated', function () {
    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['estimate_unit' => 'hours']);

    $r = ($this->report)(['sprint' => 'S1']);
    expect(collect(($this->ys)($r))->pluck('y')->unique()->all())->toEqual([0])
        ->and($r['unit'])->toBe('hours')->and($r['meta']['unestimated'])->toBe(4);
});

test('a soft-deleted issue is left out everywhere; restored, it counts again', function () {
    $issues = app(IssueService::class);
    $issues->delete($issues->resolve($this->ann, 'WEB-2'), $this->ann);
    expect(collect(($this->ys)(($this->report)(['sprint' => 'S1'])))->pluck('y')->all())->toEqual([5, 5, 5, 3, 1, 1]);

    $issues->restore($issues->resolveDeleted($this->ann, 'WEB-2'), $this->ann);
    expect(collect(($this->ys)(($this->report)(['sprint' => 'S1'])))->pluck('y')->all())->toEqual([10, 10, 13, 11, 9, 9]);
});

test('filters go through FilterService: priority narrows the issues', function () {
    $issues = app(IssueService::class);
    $issues->update($issues->resolve($this->ann, 'WEB-2'), $this->ann, ['priority' => 'high']);

    expect(collect(($this->ys)(($this->report)(['sprint' => 'S1', 'priority' => 'high'])))->pluck('y')->all())->toEqual([5, 5, 8, 8, 8, 8]);
});

test('Free: a sprint older than the window starts at the window and says so; one fully before it is empty', function () {
    app(Entitlements::class)->set($this->web->workspace, Entitlement::HistoryDays, '90', 'override');
    // Inside the window, an early `from` is just the sprint's start.
    $r = ($this->report)(['sprint' => 'S1', 'from' => '2026-01-01']);
    expect($r['from'])->toBe('2026-12-01T10:00:00+00:00')->and($r['meta']['history_limited'])->toBeFalse();

    $this->travelTo('2027-03-03 12:00:00');
    // Window starts 2026-12-04 00:00 (90 days including today).
    $r = ($this->report)(['sprint' => 'S1']);
    expect($r['from'])->toBe('2026-12-04T00:00:00+00:00')->and($r['meta']['history_limited'])->toBeTrue()
        ->and(collect(($this->ys)($r))->pluck('y')->all())->toEqual([11, 9, 9])
        // M4: the ideal line starts from the scope at the window's start (WEB-1 done but in scope, WEB-2 8, WEB-3 2, WEB-4 1).
        ->and(($this->ys)($r, 'ideal'))->toEqual([['x' => '2026-12-04T00:00:00+00:00', 'y' => 14], ['x' => '2026-12-05T23:59:59+00:00', 'y' => 0]]);

    $this->travelTo('2027-06-01 12:00:00');
    $r = ($this->report)(['sprint' => 'S1']);
    expect($r['series'][0]['points'])->toBe([])->and($r['rows'])->toBe([])->and($r['meta']['history_limited'])->toBeTrue();
});

test('a sprint longer than 731 days shows its latest 731 days, end included, and says history_limited', function () {
    $sprints = app(SprintService::class);
    $this->travelTo('2024-01-01 10:00:00');
    $long = $sprints->create($this->web, ['name' => 'Long']);
    makeIssue($this->web, $this->ann, ['sprint' => 'Long', 'story_points' => 2]); // WEB-5
    makeIssue($this->web, $this->ann, ['sprint' => 'Long', 'story_points' => 3]); // WEB-6
    $sprints->start($long, [], $this->ann);
    $this->travelTo('2026-12-09 12:00:00');
    $issues = app(IssueService::class);
    $issues->update($issues->resolve($this->ann, 'WEB-5'), $this->ann, ['status' => 'Done']);
    $this->travelTo('2026-12-10 10:00:00');
    $sprints->complete($long->refresh(), $this->ann, 'backlog');
    $this->travelTo('2026-12-11 10:00:00');

    $r = ($this->report)(['sprint' => 'Long']);
    expect($r['from'])->toBe('2024-12-09T10:00:00+00:00')->and($r['to'])->toBe('2026-12-10T10:00:00+00:00')
        ->and($r['meta']['history_limited'])->toBeTrue()->and(count($r['rows']))->toBe(733)
        ->and(array_slice(collect($r['rows'])->pluck('remaining')->all(), -3))->toEqual([5, 3, 3]);

    $sprint = app(ReportService::class)->report($this->web->refresh(), $this->ann, 'sprint', ['sprint' => 'Long']);
    expect(collect($sprint['rows'])->map(fn ($row) => [$row['group'], $row['key']])->all())->toEqual([['completed', 'WEB-5'], ['not_completed', 'WEB-6']])
        ->and($sprint['meta']['history_limited'])->toBeTrue();
});

test('sprints off: 422; unknown report: 404 listing the available ones; a sprint not started yet: 422', function () {
    $reports = app(ReportService::class);
    app(SprintService::class)->create($this->web, ['name' => 'S9']);
    expect(fn () => $reports->report($this->web, $this->ann, 'burndown', ['sprint' => 'S9']))->toThrow(fn (ValidationException $e) => expect($e->errors())->toBe(['sprint' => ["S9 hasn't started yet."]]));
    expect(fn () => $reports->report($this->web, $this->ann, 'pie', []))->toThrow(fn (ValidationException $e) => expect([$e->status, $e->errors()])
        ->toBe([404, ['report' => ['Report "pie" was not found. Reports for WEB: burndown, sprint, velocity, burnup, cumulative_flow, cycle_time.']]]));

    app(ProjectService::class)->updatePlanning($this->web, $this->ann, ['sprints_enabled' => false]);
    expect(fn () => $reports->report($this->web->refresh(), $this->ann, 'burndown', []))->toThrow(fn (ValidationException $e) => expect([$e->status, $e->errors()])
        ->toBe([422, ['report' => ['WEB has sprints turned off.']]]));
    expect($reports->availableFor($this->web))->toBe(['burnup', 'cumulative_flow', 'cycle_time']);
});
