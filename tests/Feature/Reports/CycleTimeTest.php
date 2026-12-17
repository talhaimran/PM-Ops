<?php

use App\Enums\Entitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

// 10-R5 cycle time: first entry into In Progress to the final completion, for issues completed in the range.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->issues = app(IssueService::class);
    $this->at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $this->edit = fn (int $n, array $data) => $this->issues->update($this->issues->resolve($this->ann, "WEB-{$n}"), $this->ann, $data);
    $this->steps = function (array $steps) {
        foreach ($steps as [$time, $n, $data]) {
            ($this->at)($time);
            ($this->edit)($n, $data);
        }
    };

    ($this->at)('2026-11-30 12:00:00');
    foreach (range(1, 6) as $n) {
        makeIssue($this->web, $this->ann);
    }
    ($this->steps)([
        ['2026-12-01 00:00:00', 6, ['status' => 'In Progress']],
        ['2026-12-01 00:00:00', 4, ['status' => 'In Progress']],
        ['2026-12-01 00:00:00', 5, ['status' => 'In Progress']],
        ['2026-12-01 12:00:00', 2, ['status' => 'In Progress']],
        ['2026-12-02 00:00:00', 1, ['status' => 'In Progress']],
        ['2026-12-02 00:00:00', 4, ['status' => 'Done', 'resolution' => 'wont_do']], // not completed
        ['2026-12-02 12:00:00', 2, ['status' => 'Done']],
        ['2026-12-03 00:00:00', 2, ['status' => 'To Do']],                           // reopened
        ['2026-12-03 00:00:00', 3, ['status' => 'Done']],                            // never in progress
        ['2026-12-04 00:00:00', 1, ['status' => 'Done']],                            // 2 days
        ['2026-12-05 00:00:00', 2, ['status' => 'In Review']],
        ['2026-12-05 00:00:00', 2, ['status' => 'Done']],                            // 3.5 days from its first In Progress
        ['2026-12-08 12:00:00', 6, ['status' => 'Done']],                            // 7.5 days
        ['2026-12-11 00:00:00', 5, ['status' => 'Done']],                            // after the range
    ]);
    ($this->at)('2026-12-12 10:00:00');
    $this->report = fn (array $params = []) => app(ReportService::class)->report($this->web->refresh(), $this->ann, 'cycle_time', ['from' => '2026-12-01', 'to' => '2026-12-10', ...$params]);
});

test('days per issue, average, median, 85th percentile and outliers; never-in-progress issues are skipped', function () {
    $r = ($this->report)();

    expect(collect($r['rows'])->map(fn ($r) => Arr::only($r, ['key', 'started_at', 'completed_at', 'days', 'outlier']))->all())->toEqual([
        ['key' => 'WEB-1', 'started_at' => '2026-12-02T00:00:00+00:00', 'completed_at' => '2026-12-04T00:00:00+00:00', 'days' => 2, 'outlier' => false],
        ['key' => 'WEB-2', 'started_at' => '2026-12-01T12:00:00+00:00', 'completed_at' => '2026-12-05T00:00:00+00:00', 'days' => 3.5, 'outlier' => false],
        ['key' => 'WEB-6', 'started_at' => '2026-12-01T00:00:00+00:00', 'completed_at' => '2026-12-08T12:00:00+00:00', 'days' => 7.5, 'outlier' => true],
    ])->and($r['meta'])->toMatchArray(['skipped' => ['WEB-3'], 'average_days' => 4.3, 'median_days' => 3.5, 'p85_days' => 6.3])
        ->and($r['series'][0]['points'])->toEqual([
            ['x' => '2026-12-04T00:00:00+00:00', 'y' => 2, 'key' => 'WEB-1'],
            ['x' => '2026-12-05T00:00:00+00:00', 'y' => 3.5, 'key' => 'WEB-2'],
            ['x' => '2026-12-08T12:00:00+00:00', 'y' => 7.5, 'key' => 'WEB-6'],
        ]);
});

test('Free: an In Progress entry before the window counts from the window\'s start and says so (M1)', function () {
    app(Entitlements::class)->set($this->web->workspace, Entitlement::HistoryDays, '11', 'override'); // window starts 2 Dec

    $r = ($this->report)(['from' => '2026-12-03']);
    expect($r['from'])->toBe('2026-12-03T00:00:00+00:00')->and($r['meta']['history_limited'])->toBeTrue()
        ->and(collect($r['rows'])->map(fn ($r) => [$r['key'], $r['started_at'], $r['days']])->all())->toEqual([
            ['WEB-1', '2026-12-02T00:00:00+00:00', 2],
            ['WEB-2', '2026-12-02T00:00:00+00:00', 3],
            ['WEB-6', '2026-12-02T00:00:00+00:00', 6.5],
        ]);
});

test('no completed issues in the range: empty, with null statistics', function () {
    $r = ($this->report)(['from' => '2026-11-01', 'to' => '2026-11-05']);
    expect($r['rows'])->toBe([])->and($r['meta'])->toMatchArray(['skipped' => [], 'average_days' => null, 'median_days' => null, 'p85_days' => null]);
});

test('measure is count for cycle time, whatever was sent', function () {
    expect(($this->report)(['measure' => 'estimate'])['measure'])->toBe('count');
});
