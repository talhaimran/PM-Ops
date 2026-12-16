<?php

use App\Enums\Entitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\ReportService;
use App\Services\SprintService;

// 10-R5 sprint report, hand-computed from reportSprintFixture (tests/Pest.php).

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    reportSprintFixture($this->web, $this->ann);
    $this->report = fn (array $params = []) => app(ReportService::class)->report($this->web->refresh(), $this->ann, 'sprint', ['sprint' => 'S1', ...$params]);
});

test('completed, not completed (Won\'t do and moved out by the completion), added after start, removed before completion', function () {
    $r = ($this->report)();

    expect(collect($r['rows'])->map(fn ($row) => [$row['group'], $row['key'], $row['estimate']])->all())->toEqual([
        ['completed', 'WEB-1', 3],
        ['not_completed', 'WEB-2', 8],
        ['not_completed', 'WEB-4', 1],
        ['added', 'WEB-4', 1],
        ['removed', 'WEB-3', 2],
    ])->and(collect($r['series'])->mapWithKeys(fn ($s) => [$s['key'] => $s['points'][0]['y']])->all())
        ->toEqual(['completed' => 3, 'not_completed' => 9, 'added' => 1, 'removed' => 2])
        ->and($r['rows'][0])->toMatchArray(['title' => 'Issue', 'at' => '2026-12-05T18:00:00+00:00'])
        ->and($r['rows'][3]['at'])->toBe('2026-12-03T15:00:00+00:00')
        ->and($r['meta'])->toMatchArray(['sprint' => 'S1', 'history_limited' => false]);
});

test('counting never flags unestimated issues; summing estimates does', function () {
    $sprints = app(SprintService::class);
    $s2 = $sprints->create($this->web, ['name' => 'S2']);
    makeIssue($this->web, $this->ann, ['sprint' => 'S2', 'story_points' => 2]);
    makeIssue($this->web, $this->ann, ['sprint' => 'S2']);
    $this->travelTo('2026-12-07 10:00:00');
    $sprints->start($s2, [], $this->ann);
    $this->travelTo('2026-12-08 10:00:00');
    $sprints->complete($s2->refresh(), $this->ann, 'backlog');

    expect(($this->report)(['sprint' => 'S2', 'measure' => 'count'])['meta']['unestimated'])->toBe(0)
        ->and(($this->report)(['sprint' => 'S2'])['meta']['unestimated'])->toBe(1);
});

test('measure count', function () {
    expect(collect(($this->report)(['measure' => 'count'])['series'])->mapWithKeys(fn ($s) => [$s['key'] => $s['points'][0]['y']])->all())
        ->toEqual(['completed' => 1, 'not_completed' => 2, 'added' => 1, 'removed' => 1]);
});

test('Free: changes before the window are left out and it says so', function () {
    app(Entitlements::class)->set($this->web->workspace, Entitlement::HistoryDays, '90', 'override');
    // Window starts 2026-12-04 00:00: WEB-4's add (3 Dec) is before it, WEB-3's removal (4 Dec 08:00) and the completion are not.
    $this->travelTo('2027-03-03 12:00:00');

    $r = ($this->report)();
    expect(collect($r['rows'])->map(fn ($row) => [$row['group'], $row['key']])->all())
        ->toEqual([['completed', 'WEB-1'], ['not_completed', 'WEB-2'], ['not_completed', 'WEB-4'], ['removed', 'WEB-3']])
        ->and($r['meta']['history_limited'])->toBeTrue();
});
